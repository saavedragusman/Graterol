<?php

declare(strict_types=1);

/*
 * Proceso hijo de las pruebas de concurrencia (M4). Arranca Laravel, avisa READY, espera la barrera
 * de inicio (candado asesor compartido que el padre suelta), ejecuta UNA Action y escribe una línea
 * JSON con el resultado. Uso: php worker.php <acción> '<json con los parámetros>'.
 */

use App\Domain\Inventory\Actions\ConfirmInventoryCountAction;
use App\Domain\Inventory\Actions\ConsumeStockFefoAction;
use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterShrinkageAction;
use App\Domain\Inventory\MovementType;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\RegisterCustomerPaymentAction;
use App\Domain\Sales\Actions\VoidSaleAction;
use App\Domain\Sales\Models\Sale;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Seguridad: jamás se opera sobre otra base que `testing`.
if (DB::connection()->getDatabaseName() !== 'testing') {
    fwrite(STDERR, 'Base activa distinta de testing: '.DB::connection()->getDatabaseName());
    exit(2);
}

/** @var array<string, mixed> $params */
$params = json_decode($argv[2] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
$action = $argv[1] ?? '';

// Abre la conexión antes de avisar, para que la espera de la barrera sea lo único pendiente.
DB::select('select 1');
fwrite(STDOUT, "READY\n");
fflush(STDOUT);

// Barrera: bloquea hasta que el padre suelta el candado exclusivo.
DB::select('select pg_advisory_lock_shared(?)', [4160999]);
DB::select('select pg_advisory_unlock_shared(?)', [4160999]);

try {
    $data = match ($action) {
        'sale' => (static function () use ($params) {
            $result = (new ConsumeStockFefoAction)->execute(
                (int) $params['productId'], (string) $params['kg'], MovementType::SaleOut, 'sale', 1, (int) $params['userId'],
            );

            return ['total' => $result->totalCost->toInternalString()];
        })(),
        'shrink' => (static function () use ($params) {
            $movement = (new RegisterShrinkageAction)->execute(
                (int) $params['batchId'], MovementType::ShrinkageDehydration, (string) $params['kg'],
                'prueba de concurrencia', (int) $params['responsibleId'], (int) $params['userId'],
            );

            return ['movementId' => $movement->id];
        })(),
        'confirm' => (static function () use ($params) {
            $count = (new ConfirmInventoryCountAction)->execute((int) $params['countId'], (int) $params['userId']);

            return ['status' => $count->status];
        })(),
        'lot' => (static function () use ($params) {
            $batch = (new CreateLotFromPurchaseLineAction)->execute(
                'concurrency_test', (int) $params['sourceId'], (int) $params['productId'], null,
                (string) $params['kg'], (string) $params['totalCost'], 'VES', '1.00', (int) $params['userId'],
            );

            return ['code' => $batch->code];
        })(),
        'open' => (static function () use ($params) {
            $count = (new OpenInventoryCountAction)->execute(array_map('intval', $params['batchIds']), (int) $params['userId']);

            return ['code' => $count->code];
        })(),
        // Rutas de dinero de M5b (C11 / BR-31 / BR-32).
        'credit_sale' => (static function () use ($params) {
            $result = app(CreateSaleAction::class)->execute([
                'cash_session_id' => (int) $params['sessionId'],
                'customer_id' => (int) $params['customerId'],
                'payment_condition' => 'credit',
                'lines' => [[
                    'product_id' => (int) $params['productId'],
                    'quantity' => (string) $params['kg'],
                ]],
                'payments' => [],
            ], (int) $params['userId']);

            return [
                'saleId' => $result->sale->id,
                'code' => $result->sale->code,
                'creditUsd' => (string) $result->sale->credit_amount_usd,
            ];
        })(),
        'payment' => (static function () use ($params) {
            $payment = app(RegisterCustomerPaymentAction::class)->execute([
                'customer_id' => (int) $params['customerId'],
                'payment_method_id' => (int) $params['paymentMethodId'],
                'amount' => (string) $params['amount'],
                'reference' => (string) $params['reference'],
            ], (int) $params['userId']);

            return [
                'paymentId' => $payment->id,
                'code' => $payment->code,
                'amountUsd' => (string) $payment->amount_usd,
                'allocations' => $payment->allocations->map(fn ($allocation): array => [
                    'saleId' => $allocation->sale_id,
                    'amountUsd' => (string) $allocation->amount_usd,
                ])->all(),
            ];
        })(),
        'void_sale' => (static function () use ($params) {
            $voided = app(VoidSaleAction::class)->execute(
                Sale::query()->findOrFail((int) $params['saleId']),
                (int) $params['userId'],
                (string) $params['reason'],
            );

            return ['status' => $voided->status->value];
        })(),
        default => throw new InvalidArgumentException("Acción desconocida: {$action}"),
    };

    fwrite(STDOUT, json_encode(['ok' => true, 'data' => $data])."\n");
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'class' => $e::class, 'message' => $e->getMessage()])."\n");
}
