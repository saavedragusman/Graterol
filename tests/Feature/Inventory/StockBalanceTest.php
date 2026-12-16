<?php

declare(strict_types=1);

use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\Queries\StockBalance;
use App\Models\User;
use App\Support\DisplayTimezone;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

// BR-14: stock = Σ inventory_movements.quantity por lote; nunca se guarda saldo.

function stockBatch(?int $productId, array $movements, ?string $expiresAt = null): Batch
{
    $batch = Batch::factory()->create(['product_id' => $productId, 'expires_at' => $expiresAt]);
    $userId = User::factory()->create()->id;

    foreach ($movements as [$type, $quantity]) {
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => '1.0000',
            'user_id' => $userId,
            'occurred_at' => now(),
        ]);
    }

    return $batch;
}

it('sums every movement of the batch including negatives and voids [BR-14]', function () {
    $batch = stockBatch(createRawMaterial()->id, [
        ['purchase_in', '100.000'],
        ['butchery_in', '-30.250'],
        ['butchery_void', '10.000'],
        ['purchase_void', '-5.000'],
    ]);

    expect((new StockBalance)->forBatch($batch->id))->toBe('74.750');
});

it('returns 0.000 for a batch without movements [BR-14]', function () {
    $batch = stockBatch(createRawMaterial()->id, []);

    expect((new StockBalance)->forBatch($batch->id))->toBe('0.000');
});

it('sums only the batches of the requested product [BR-14]', function () {
    $chicken = createRawMaterial('Pollo');
    $other = createRawMaterial('Res');

    stockBatch($chicken->id, [['purchase_in', '10.000']]);
    stockBatch($chicken->id, [['purchase_in', '5.500'], ['butchery_in', '-1.000']]);
    stockBatch($other->id, [['purchase_in', '99.000']]);

    $balance = new StockBalance;

    expect($balance->forProduct($chicken->id))->toBe('14.500')
        ->and($balance->forProduct($other->id))->toBe('99.000')
        ->and($balance->forProduct(createRawMaterial('Sin lotes')->id))->toBe('0.000');
});

it('lists only batches with a positive balance as 3-decimal strings [BR-14]', function () {
    $product = createRawMaterial();
    $active = stockBatch($product->id, [['purchase_in', '8.000'], ['butchery_in', '-2.500']]);
    stockBatch($product->id, [['purchase_in', '4.000'], ['butchery_in', '-4.000']]);
    stockBatch($product->id, [['purchase_in', '1.000'], ['butchery_in', '-3.000']]);
    stockBatch($product->id, []);

    $list = (new StockBalance)->activeBatches();

    expect($list)->toHaveCount(1)
        ->and($list->first()->id)->toBe($active->id)
        ->and($list->first()->getAttribute('balance'))->toBe('5.500');
});

it('filters the active list by product [BR-14]', function () {
    $chicken = createRawMaterial('Pollo');
    $other = createRawMaterial('Res');
    $chickenBatch = stockBatch($chicken->id, [['purchase_in', '3.000']]);
    stockBatch($other->id, [['purchase_in', '7.000']]);

    $list = (new StockBalance)->activeBatches($chicken->id);

    expect($list->pluck('id')->all())->toBe([$chickenBatch->id]);
});

it('lists active batches with one aggregate query plus one eager load, not one per batch [BR-14]', function () {
    $product = createRawMaterial();
    stockBatch($product->id, [['purchase_in', '1.000']]);
    stockBatch($product->id, [['purchase_in', '2.000']]);

    DB::enableQueryLog();
    (new StockBalance)->activeBatches($product->id);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // 1 agregado sobre inventory_movements + 1 carga ansiosa de productos, sin importar cuántos lotes haya.
    expect($queries)->toHaveCount(2);
});

// ---------------------------------------------------------------------------
// BR-14 / C13: vencimientos contra el día calendario de Caracas.
// ---------------------------------------------------------------------------

it('takes a batch expiring today as expiring, not expired, late in the Caracas evening [BR-14][C13]', function () {
    // 21:00 del 4/12 en Caracas = 01:00 UTC del 5/12: la fecha UTC ya avanzó un día.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-04 21:00:00', DisplayTimezone::CARACAS));

    $product = createRawMaterial();
    $yesterday = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-03 00:00:00');
    $today = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-04 00:00:00');
    $tomorrow = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-05 00:00:00');

    $balance = new StockBalance;

    expect($balance->expiringWithin($balance->batchesWithTotals(), 0)->pluck('id')->all())->toBe([$today->id])
        ->and($balance->expiringWithin($balance->batchesWithTotals(), 1)->pluck('id')->sort()->values()->all())
        ->toBe([$today->id, $tomorrow->id])
        // El lote que venció ayer en Caracas queda fuera de «por vencer».
        ->and($balance->expiringWithin($balance->batchesWithTotals(), 1)->pluck('id')->all())
        ->not->toContain($yesterday->id);
});

it('keeps comparing expiries the same way earlier in the Caracas day [BR-14][C13]', function () {
    // 11:00 del 4/12 en Caracas = 15:00 UTC del 4/12: ambos husos caen en el mismo día.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-04 11:00:00', DisplayTimezone::CARACAS));

    $product = createRawMaterial();
    $yesterday = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-03 00:00:00');
    $today = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-04 00:00:00');
    $inThreeDays = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-07 00:00:00');
    $outOfRange = stockBatch($product->id, [['purchase_in', '5.000']], '2026-12-08 00:00:00');

    $balance = new StockBalance;

    // Umbral de 3 días, ambos inclusive: hoy entra, el de dentro de 3 días también y ayer no.
    expect($balance->expiringWithin($balance->batchesWithTotals(), 3)->pluck('id')->sort()->values()->all())
        ->toBe([$today->id, $inThreeDays->id])
        ->and($balance->expiringWithin($balance->batchesWithTotals(), 3)->pluck('id')->all())
        ->not->toContain($yesterday->id)
        ->not->toContain($outOfRange->id);
});

it('re-reads the balance inside a transaction after the caller locks the batch [BR-14]', function () {
    $batch = stockBatch(createRawMaterial()->id, [['purchase_in', '10.000']]);

    $balance = DB::transaction(function () use ($batch) {
        Batch::whereKey($batch->id)->lockForUpdate()->first();

        return (new StockBalance)->forBatchLocked($batch->id);
    });

    expect($balance)->toBe('10.000');
});
