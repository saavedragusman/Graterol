<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Concurrencia real de las rutas de dinero (M5b) — BR-31, BR-32, C11
|--------------------------------------------------------------------------
|
| QUÉ DEMUESTRA: que el orden canónico de bloqueos Customer -> Sale que sostienen las Actions que
| mueven dinero de M5b funciona con procesos del sistema operativo escribiendo a la vez en PostgreSQL:
| dos ventas a crédito simultáneas del mismo cliente nunca superan el límite configurado, y un abono
| que se registra a la vez que la anulación de la misma venta nunca deja un abono confirmado aplicado
| a una venta anulada.
|
| CÓMO CORRERLA (no forma parte de `sail artisan test`; no está en los testsuites de phpunit.xml):
|
|     ./vendor/bin/sail artisan test tests/Concurrency
|
| CÓMO FUNCIONA: se reutiliza el Harness de M4 (`tests/Concurrency/Harness.php`): cada escenario se
| repite en 3 rondas, cada ronda crea sus datos con commit real (los tests normales usan
| RefreshDatabase, una sola transacción, y no pueden probar esto), lanza los procesos PHP
| (`worker.php`) que cargan Laravel, avisan READY y esperan la barrera que el padre suelta cuando todos
| están listos, y luego verifica los efectos exactos consultando la base. Sin sleeps: la única
| sincronización es la barrera de arranque del Harness.
|
| SEGURIDAD: se niega a correr salvo contra la base `testing` (ver Harness::assertSafeDatabase). Borra
| todo lo que creó (también si la prueba falla) sin TRUNCATE, DROP ni migrate:fresh. No la ejecute a la
| vez que la suite normal.
|
*/

use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Exceptions\CreditLimitExceededException;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\Harness;

beforeEach(fn () => Harness::boot());
afterEach(fn () => Harness::cleanup());

/**
 * Deja en `$ok` los procesos que terminaron bien y en `$failed` los que devolvieron un error.
 *
 * @param  list<array{ok: bool, data?: mixed, class?: string, message?: string}>  $results
 * @return array{ok: list<array<string, mixed>>, failed: list<array<string, mixed>>}
 */
function splitSalesResults(array $results): array
{
    $ok = [];
    $failed = [];

    foreach ($results as $result) {
        if ($result['ok']) {
            $ok[] = $result;
        } else {
            $failed[] = $result;
        }
    }

    return ['ok' => $ok, 'failed' => $failed];
}

it('lets exactly one of two simultaneous credit sales through when together they exceed the limit [C11][BR-32]', function (int $round) {
    // Dos cajeros distintos y dos cajas distintas: el único punto de serialización posible es la fila
    // del cliente, que es justamente el que sostiene la invariante del límite.
    $product = Harness::sellableProduct();
    $stockUser = Harness::user();
    $batch = Harness::lot($product->id, '20.000', '100.00', '5.00', $stockUser->id);
    Harness::exchangeRate('200.00', $stockUser->id);

    $cashierA = Harness::cashier();
    $cashierB = Harness::cashier();
    $sessionA = Harness::openCashSession($cashierA->id);
    $sessionB = Harness::openCashSession($cashierB->id);

    // Cada venta es de $10.00 y el límite es $15.00: las dos juntas no caben, una sola sí.
    $customer = Harness::creditCustomer('15.00');

    $results = Harness::run('credit_sale', [
        ['sessionId' => $sessionA->id, 'customerId' => $customer->id, 'productId' => $product->id, 'kg' => '1.000', 'userId' => $cashierA->id],
        ['sessionId' => $sessionB->id, 'customerId' => $customer->id, 'productId' => $product->id, 'kg' => '1.000', 'userId' => $cashierB->id],
    ]);

    $split = splitSalesResults($results);

    // Exactamente una venta entra; la otra se rechaza por el límite (BR-32) y su transacción entera
    // se revierte, incluido el stock que hubiera consumido. El rechazo trae el saldo ya confirmado por
    // la ganadora ($10,00) y el proyectado de la perdedora ($20,00): prueba de que el bloqueo del
    // cliente serializó los dos cálculos en vez de que ambos leyeran un saldo en cero.
    expect($split['ok'])->toHaveCount(1)
        ->and($split['failed'])->toHaveCount(1)
        ->and($split['failed'][0]['class'])->toBe(CreditLimitExceededException::class)
        ->and($split['failed'][0]['message'])->toBe(
            'La venta excede el límite de crédito del cliente ($ 15,00). Saldo actual: $ 10,00, nuevo total: $ 20,00.'
        );

    $saleId = (int) $split['ok'][0]['data']['saleId'];
    $query = app(CustomerReceivablesQuery::class);
    $committed = Sale::query()->where('customer_id', $customer->id)->sole();

    expect($committed->id)->toBe($saleId)
        ->and($committed->status)->toBe(SaleStatus::Confirmed)
        ->and((string) $committed->credit_amount_usd)->toBe('10.00')
        ->and(Sale::query()->where('customer_id', $customer->id)->count())->toBe(1)
        ->and(Sale::query()->where('customer_id', $customer->id)->where('status', SaleStatus::Voided->value)->count())->toBe(0)
        // El saldo es exactamente el de la única venta confirmada, no la suma de los dos intentos.
        ->and($query->balanceForCustomer($customer->id)->toInternalString())->toBe('10.00')
        ->and($query->pendingForSale($committed)->toInternalString())->toBe('10.00')
        // El intento rechazado no dejó kardex: el lote conserva 19 de sus 20 kg.
        ->and((new StockBalance)->forBatch($batch->id))->toBe('19.000')
        ->and(DB::table('inventory_movements')->where('batch_id', $batch->id)->where('type', 'sale_out')->count())->toBe(1)
        ->and(DB::table('customer_payment_allocations')->where('sale_id', $saleId)->count())->toBe(0);
})->with([1, 2, 3]);

it('never leaves a confirmed payment allocated to a voided credit sale [C11][BR-31]', function (int $round) {
    $product = Harness::sellableProduct();
    $seller = Harness::cashier();
    Harness::lot($product->id, '20.000', '100.00', '5.00', $seller->id);
    Harness::exchangeRate('200.00', $seller->id);
    $session = Harness::openCashSession($seller->id);

    // Cliente sin límite (DEC-06 A): la única venta abierta es la que se cobra y se anula a la vez.
    $customer = Harness::creditCustomer(null);

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => 'credit',
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
    ], $seller->id)->sale;

    $pagoMovil = PaymentMethod::query()->where('code', 'pago_movil')->sole();

    // Abono de Bs 2.000,00 a tasa 200,00 = $10,00, exactamente el saldo de la única venta abierta:
    // la asignación FIFO solo puede caer en ella. Arranca en la misma barrera que la anulación.
    $results = Harness::runMixed([
        ['action' => 'payment', 'params' => [
            'customerId' => $customer->id,
            'paymentMethodId' => $pagoMovil->id,
            'amount' => '2000.00',
            'reference' => 'PM-CONC-'.$round,
            'userId' => $seller->id,
        ]],
        ['action' => 'void_sale', 'params' => [
            'saleId' => $sale->id,
            'userId' => $seller->id,
            'reason' => 'Carrera de prueba de concurrencia',
        ]],
    ]);

    $payment = $results[0];
    $void = $results[1];

    /** @var Sale $persisted */
    $persisted = Sale::query()->findOrFail($sale->id);
    $payments = DB::table('customer_payments')->where('customer_id', $customer->id)->get();
    $allocations = DB::table('customer_payment_allocations')->where('sale_id', $sale->id)->get();

    // La invariante se verifica siempre, sin importar qué orden eligió el motor: ningún abono
    // confirmado puede quedar aplicado a una venta anulada.
    expect((int) DB::table('customer_payment_allocations as a')
        ->join('customer_payments as p', 'p.id', '=', 'a.customer_payment_id')
        ->join('sales as s', 's.id', '=', 'a.sale_id')
        ->where('p.status', 'confirmed')
        ->where('s.status', SaleStatus::Voided->value)
        ->count())->toBe(0);

    if ($void['ok']) {
        // Ganó la anulación: la venta queda anulada y el abono no existe (no hay saldo que cobrar).
        expect($payment['ok'])->toBeFalse()
            ->and($payment['class'])->toBe(InvalidArgumentException::class)
            ->and($payment['message'])->toBe('El cliente no tiene ventas a crédito con saldo pendiente.')
            ->and($persisted->status)->toBe(SaleStatus::Voided)
            ->and($payments)->toHaveCount(0)
            ->and($allocations)->toHaveCount(0);
    } else {
        // Ganó el abono: la venta sigue confirmada, el abono queda aplicado y la anulación se rechaza
        // por la guarda de abonos activos (DEC-04 A).
        expect($payment['ok'])->toBeTrue()
            ->and($void['class'])->toBe(RuntimeException::class)
            ->and($void['message'])->toBe('No se puede anular una venta a crédito que tiene abonos activos aplicados; anule primero los abonos.')
            ->and($persisted->status)->toBe(SaleStatus::Confirmed)
            ->and($payments)->toHaveCount(1)
            ->and($payments->first()->status)->toBe('confirmed')
            ->and((string) $payments->first()->amount_usd)->toBe('10.00')
            ->and($allocations)->toHaveCount(1)
            ->and((string) $allocations->first()->amount_usd)->toBe('10.00');
    }

    // En los dos órdenes el saldo pendiente observable del cliente queda en cero: o se cobró, o la
    // venta dejó de contar. Nunca queda deuda por una venta anulada ni un abono colgando.
    $query = app(CustomerReceivablesQuery::class);

    expect($query->balanceForCustomer($customer->id)->toInternalString())->toBe('0.00')
        ->and($query->pendingForSale($persisted)->toInternalString())->toBe('0.00')
        ->and($query->openCreditSalesForCustomer($customer->id))->toHaveCount(0);
})->with([1, 2, 3]);
