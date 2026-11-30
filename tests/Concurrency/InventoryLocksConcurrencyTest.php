<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Concurrencia real del inventario (M4) — BR-14, BR-15, BR-16, C9, C10, C11
|--------------------------------------------------------------------------
|
| QUÉ DEMUESTRA: que los bloqueos de fila (`lockForUpdate`) y los candados asesores de las Actions de
| inventario funcionan con varios procesos del sistema operativo escribiendo a la vez en PostgreSQL:
| no se vende de más, el saldo nunca queda negativo, Σ de las salidas = valor del lote al centavo,
| no hay interbloqueos y los códigos `L-####` y `C-####` no se repiten ni dejan huecos.
|
| CÓMO CORRERLA (no forma parte de `sail artisan test`; no está en los testsuites de phpunit.xml):
|
|     ./vendor/bin/sail pest tests/Concurrency
|
| CÓMO FUNCIONA: cada escenario se repite en 3 rondas. Cada ronda crea sus datos con commit real (los
| tests normales usan RefreshDatabase, una sola transacción, y no pueden probar esto), lanza N procesos
| PHP (`worker.php`) que cargan Laravel, avisan READY y esperan una barrera (candado asesor que el padre
| suelta cuando todos están listos), ejecutan una Action y devuelven JSON. Luego se verifican los efectos
| exactos consultando la base y todo lo creado se borra al terminar (también si la prueba falla).
|
| SEGURIDAD: se niega a correr salvo contra la base `testing` (ver Harness::assertSafeDatabase). Para
| borrar el kardex (solo inserción, C10) desactiva su trigger únicamente dentro de la transacción de
| limpieza. No usa TRUNCATE, DROP ni migrate:fresh. No la ejecute a la vez que la suite normal.
|
*/

use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryCountLine;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\Harness;

beforeEach(fn () => Harness::boot());
afterEach(fn () => Harness::cleanup());

/** Mensajes documentados de rechazo de una salida por FEFO. */
const SALE_REJECTIONS = ['Stock insuficiente', 'El producto no tiene lotes con stock disponible'];

function nextNumber(string $table, string $prefix): int
{
    $pattern = '^'.$prefix.'-[0-9]+$';

    return (int) DB::selectOne(
        "select coalesce(max(cast(substring(code from 3) as numeric)), 0) as n from {$table} where code ~ ?",
        [$pattern]
    )->n;
}

it('does not oversell a lot: 10 simultaneous sales of 20 kg over 100 kg [BR-14][C11]', function (int $round) {
    $user = Harness::user();
    $product = Harness::product();
    $batch = Harness::lot($product->id, '100.000', '190.01', '1.9001', $user->id);

    $results = Harness::run('sale', array_fill(0, 10, ['productId' => $product->id, 'kg' => '20.000', 'userId' => $user->id]));
    $split = Harness::split($results, SALE_REJECTIONS);

    expect($split['ok'])->toHaveCount(5)
        ->and($split['rejected'])->toHaveCount(5)
        ->and((new StockBalance)->forBatch($batch->id))->toBe('0.000')
        ->and(DB::table('inventory_movements')->where('batch_id', $batch->id)->where('type', 'sale_out')->count())->toBe(5)
        ->and(Harness::costSum($batch->id, ['sale_out']))->toBe('-190.01')
        ->and(Harness::positiveCostRows($batch->id, ['sale_out']))->toBe(0)
        ->and((new StockBalance)->valueForBatch($batch->id)->toInternalString())->toBe('0.00');
})->with([1, 2, 3]);

it('never takes a shrinkage below zero and audits every accepted one [BR-15][C15][C11]', function (int $round) {
    $user = Harness::user();
    $responsible = Harness::user();
    $product = Harness::product();
    $batch = Harness::lot($product->id, '50.000', '95.03', '1.9006', $user->id);

    // 12 mermas de 9 kg sobre 50 kg: caben 5 (45 kg) y las otras 7 deben rechazarse.
    $results = Harness::run('shrink', array_fill(0, 12, ['batchId' => $batch->id, 'kg' => '9.000', 'userId' => $user->id, 'responsibleId' => $responsible->id]));
    $split = Harness::split($results, ['La merma (', 'El lote no tiene saldo']);

    $balance = (new StockBalance)->forBatch($batch->id);
    $audits = AuditLog::query()->where('auditable_type', 'batch')->where('auditable_id', $batch->id)->where('action', 'inventory.shrinkage_registered')->count();

    expect(count($split['ok']) + count($split['rejected']))->toBe(12)
        ->and($split['ok'])->toHaveCount(5)
        ->and($balance)->toBe('5.000')
        ->and(DB::table('inventory_movements')->where('batch_id', $batch->id)->where('type', MovementType::ShrinkageDehydration->value)->count())->toBe(5)
        ->and($audits)->toBe(5)
        ->and(Harness::positiveCostRows($batch->id, [MovementType::ShrinkageDehydration->value]))->toBe(0)
        // El valor restante nunca es negativo y es exactamente el total menos lo dado de baja.
        ->and(bccomp((new StockBalance)->valueForBatch($batch->id)->toInternalString(), '0.00', 2))->toBe(1)
        ->and((new StockBalance)->valueForBatch($batch->id)->toInternalString())
        ->toBe(bcadd('95.03', Harness::costSum($batch->id, [MovementType::ShrinkageDehydration->value]), 2));
})->with([1, 2, 3]);

it('keeps the lot consistent when a count confirmation races with sales [BR-16][BR-14][C11]', function (int $round) {
    $user = Harness::user();
    $responsible = Harness::user();
    $product = Harness::product();
    $batch = Harness::lot($product->id, '100.000', '190.01', '1.9001', $user->id);
    // Se pesan 40 kg: la confirmación quiere sacar 60 kg (diferencia -60,000).
    $count = Harness::weighedCount($batch, '40.000', $user->id, $responsible->id);

    // La confirmación y 5 ventas de 20 kg arrancan en la misma barrera.
    $results = Harness::runMixed([
        ['action' => 'confirm', 'params' => ['countId' => $count->id, 'userId' => $user->id]],
        ...array_fill(0, 5, ['action' => 'sale', 'params' => ['productId' => $product->id, 'kg' => '20.000', 'userId' => $user->id]]),
    ]);

    $confirm = Harness::split([$results[0]], ['El ajuste del lote', 'El conteo'])['ok'];
    $sales = Harness::split(array_slice($results, 1), SALE_REJECTIONS);

    $balance = (new StockBalance)->forBatch($batch->id);
    $exitTypes = ['sale_out', MovementType::CountAdjustment->value];
    $sum = Harness::costSum($batch->id, $exitTypes);
    $adjustments = DB::table('inventory_movements')->where('batch_id', $batch->id)->where('type', MovementType::CountAdjustment->value)->count();
    $audits = AuditLog::query()->where('auditable_type', 'batch')->where('auditable_id', $batch->id)->where('action', 'inventory.count_adjusted')->count();
    $confirmed = $confirm !== [];
    $expectedBalance = bcsub('100.000', bcadd(bcmul((string) count($sales['ok']), '20', 3), $confirmed ? '60.000' : '0.000', 3), 3);

    expect(bccomp($balance, '0.000', 3))->toBeGreaterThanOrEqual(0)
        ->and($balance)->toBe($expectedBalance)
        ->and(Harness::positiveCostRows($batch->id, $exitTypes))->toBe(0)
        // Σ de las salidas nunca supera el valor del lote; si lo vacían, es exactamente el valor.
        ->and(bccomp($sum, '-190.01', 2))->toBeGreaterThanOrEqual(0)
        ->and($balance === '0.000' ? $sum : '-190.01')->toBe('-190.01')
        ->and($adjustments)->toBe($confirmed ? 1 : 0)
        ->and($audits)->toBe($confirmed ? 1 : 0)
        ->and(InventoryCount::find($count->id)->status)->toBe($confirmed ? 'confirmed' : 'draft');
})->with([1, 2, 3]);

it('generates unique sequential lot codes for 10 simultaneous creations [BR-14][DEC-10]', function (int $round) {
    $user = Harness::user();
    $product = Harness::product();
    $base = nextNumber('batches', 'L');
    $jobs = [];

    for ($i = 0; $i < 10; $i++) {
        $jobs[] = ['sourceId' => random_int(100000000, 900000000) + $i, 'productId' => $product->id, 'kg' => '10.000', 'totalCost' => '19.01', 'userId' => $user->id];
    }

    // Un fallo cualquiera (incluida una violación de unicidad) no está documentado y rompe la prueba.
    $split = Harness::split(Harness::run('lot', $jobs), []);
    $codes = collect($split['ok'])->pluck('data.code')->sort()->values()->all();
    $expected = array_map(fn (int $n) => sprintf('L-%04d', $base + $n), range(1, 10));

    expect($split['ok'])->toHaveCount(10)
        ->and($codes)->toBe($expected)
        ->and(DB::table('batches')->where('product_id', $product->id)->distinct()->count('code'))->toBe(10)
        ->and(nextNumber('batches', 'L'))->toBe($base + 10);
})->with([1, 2, 3]);

it('generates unique sequential count codes for 10 simultaneous openings [BR-16]', function (int $round) {
    $user = Harness::user();
    $product = Harness::product();
    $batch = Harness::lot($product->id, '10.000', '19.01', '1.9010', $user->id);
    $base = nextNumber('inventory_counts', 'C');

    $split = Harness::split(Harness::run('open', array_fill(0, 10, ['batchIds' => [$batch->id], 'userId' => $user->id])), []);
    $codes = collect($split['ok'])->pluck('data.code')->sort()->values()->all();
    $expected = array_map(fn (int $n) => sprintf('C-%04d', $base + $n), range(1, 10));
    $ids = InventoryCount::query()->where('created_by', $user->id)->pluck('id')->all();

    expect($split['ok'])->toHaveCount(10)
        ->and($codes)->toBe($expected)
        ->and(InventoryCount::query()->where('created_by', $user->id)->distinct()->count('code'))->toBe(10)
        ->and(InventoryCountLine::query()->whereIn('count_id', $ids)->count())->toBe(10);
})->with([1, 2, 3]);
