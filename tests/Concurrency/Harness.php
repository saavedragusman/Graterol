<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterCountedWeightAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Apoyo de las pruebas de concurrencia de M4 (inventario) y M5b (rutas de dinero): seguridad de base de
 * datos, datos confirmados (sin RefreshDatabase), procesos hijos con barrera de arranque y limpieza al
 * terminar.
 *
 * Los datos se crean con commit real porque los procesos hijos usan otras conexiones y solo ven lo confirmado.
 */
final class Harness
{
    /** Llave del candado asesor que sirve de barrera de arranque (distinta de las de numeración). */
    private const START_BARRIER = 4160999;

    /** Tiempo máximo (segundos) de cada tanda de procesos hijos. */
    private const TIMEOUT = 120;

    /** @var list<int> */
    private static array $userIds = [];

    /** @var list<int> */
    private static array $productIds = [];

    /** @var list<int> */
    private static array $customerIds = [];

    /** @var list<int> */
    private static array $exchangeRateIds = [];

    /**
     * Se niega a correr salvo contra la base `testing` y con las tablas ya migradas.
     * Nunca debe tocar la base de desarrollo.
     */
    public static function assertSafeDatabase(): void
    {
        $name = DB::connection()->getDatabaseName();

        if (DB::connection()->getDriverName() !== 'pgsql' || $name !== 'testing') {
            throw new RuntimeException("Las pruebas de concurrencia solo corren contra la base PostgreSQL «testing» (base activa: «{$name}»). Se aborta sin tocar nada.");
        }

        if (! DB::getSchemaBuilder()->hasTable('inventory_movements')) {
            throw new RuntimeException('La base «testing» no está migrada: corra primero `sail artisan test` (RefreshDatabase la migra).');
        }
    }

    public static function boot(): void
    {
        self::assertSafeDatabase();
        self::$userIds = [];
        self::$productIds = [];
        self::$customerIds = [];
        self::$exchangeRateIds = [];
    }

    public static function user(): User
    {
        $user = User::factory()->create();
        self::$userIds[] = $user->id;

        return $user;
    }

    public static function product(): Product
    {
        $product = createRawMaterial('Concurrencia '.bin2hex(random_bytes(4)));
        self::$productIds[] = $product->id;

        return $product;
    }

    /**
     * Datos base de ventas (permisos/roles iniciales y métodos de pago). Los seeders de la aplicación son
     * idempotentes y no pisan lo editado, así que se pueden correr sobre la base `testing` ya poblada.
     */
    public static function seedSalesBase(): void
    {
        self::assertSafeDatabase();

        (new RolePermissionSeeder)->run();
        (new PaymentMethodSeeder)->run();
    }

    /**
     * Cajero con permiso de venta a crédito: usa el rol de sistema, que reúne todos los permisos.
     */
    public static function cashier(): User
    {
        self::seedSalesBase();

        $user = self::user();
        $user->roles()->syncWithoutDetaching([Role::query()->where('is_system', true)->firstOrFail()->id]);

        return $user;
    }

    /**
     * Producto con precio de detalle, para que una venta pueda calcular su línea.
     */
    public static function sellableProduct(string $unitPriceUsd = '10.0000'): Product
    {
        $product = self::product();

        ProductPrice::create([
            'product_id' => $product->id,
            'price_list' => PriceList::Detail->value,
            'amount' => $unitPriceUsd,
            'currency' => 'USD',
        ]);

        return $product;
    }

    /**
     * Tasa BCV vigente creada por la prueba (BR-02). Se borra en la limpieza para no alterar la tasa
     * vigente de rondas posteriores.
     */
    public static function exchangeRate(string $rate = '200.00', ?int $userId = null): ExchangeRate
    {
        $model = ExchangeRate::create([
            'rate' => $rate,
            'source' => 'manual',
            'registered_by' => $userId,
            'effective_at' => now()->subHours(2),
        ]);

        self::$exchangeRateIds[] = $model->id;

        return $model;
    }

    /**
     * Cliente autorizado a crédito: plazo obligatorio y límite en USD opcional (BR-29 / DEC-06 A).
     */
    public static function creditCustomer(?string $limitUsd = null, int $termDays = 15): Customer
    {
        $customer = (new UpsertCustomerAction)->execute([
            'type' => CustomerType::FinalConsumer,
            'document_id' => 'V-'.random_int(10000000, 99999999),
            'name' => 'Cliente concurrencia '.bin2hex(random_bytes(3)),
            'credit_authorized' => true,
            'credit_limit_usd' => $limitUsd,
            'credit_term_days' => $termDays,
        ]);

        self::$customerIds[] = $customer->id;

        return $customer;
    }

    /**
     * Sesión de caja abierta del cajero (BR-21).
     */
    public static function openCashSession(int $userId): CashSession
    {
        return (new OpenCashSessionAction)->execute($userId);
    }

    /**
     * Lote con su entrada inicial confirmada. Su código no sigue `L-####`, para no alterar la numeración.
     */
    public static function lot(int $productId, string $kg, string $totalCost, string $unitCost, int $userId): Batch
    {
        $batch = Batch::create([
            'code' => 'conc-'.bin2hex(random_bytes(6)),
            'product_id' => $productId,
            'source_type' => 'concurrency_test',
            'unit' => 'kg',
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'currency' => 'VES',
            'exchange_rate' => '1.00',
            'received_at' => now(),
        ]);

        InventoryMovement::create([
            'batch_id' => $batch->id,
            'type' => MovementType::PurchaseIn->value,
            'quantity' => $kg,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'user_id' => $userId,
            'occurred_at' => now(),
        ]);

        return $batch;
    }

    /**
     * Sesión de conteo en borrador con el lote ya pesado.
     */
    public static function weighedCount(Batch $batch, string $countedKg, int $userId, int $responsibleId): InventoryCount
    {
        $count = (new OpenInventoryCountAction)->execute([$batch->id], $userId);
        (new RegisterCountedWeightAction)->execute($count->lines()->sole()->id, $countedKg, $responsibleId, $userId);

        return $count;
    }

    /**
     * Suma exacta (texto) de `total_cost` de los movimientos de un lote con los tipos dados.
     *
     * @param  list<string>  $types
     */
    public static function costSum(int $batchId, array $types): string
    {
        $marks = implode(',', array_fill(0, count($types), '?'));

        return (string) DB::selectOne(
            "select coalesce(sum(total_cost), 0)::text as s from inventory_movements where batch_id = ? and type in ({$marks})",
            [$batchId, ...$types]
        )->s;
    }

    /**
     * Cuántos movimientos de esos tipos tienen un costo que no es negativo o cero (las salidas nunca suman).
     *
     * @param  list<string>  $types
     */
    public static function positiveCostRows(int $batchId, array $types): int
    {
        $marks = implode(',', array_fill(0, count($types), '?'));

        return (int) DB::selectOne(
            "select count(*) as c from inventory_movements where batch_id = ? and type in ({$marks}) and total_cost > 0",
            [$batchId, ...$types]
        )->c;
    }

    /**
     * Lanza un proceso PHP por trabajo, los deja arrancar y cargar la aplicación, y los suelta a la vez
     * (el padre sostiene un candado asesor exclusivo que cada hijo pide en modo compartido).
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array{ok: bool, data?: mixed, class?: string, message?: string}>
     */
    public static function run(string $action, array $jobs): array
    {
        return self::runMixed(array_map(fn (array $params) => ['action' => $action, 'params' => $params], $jobs));
    }

    /**
     * Igual que `run`, pero cada trabajo trae su propia acción: sirve para mezclar escritores distintos
     * en la misma barrera.
     *
     * @param  list<array{action: string, params: array<string, mixed>}>  $jobs
     * @return list<array{ok: bool, data?: mixed, class?: string, message?: string}>
     */
    public static function runMixed(array $jobs): array
    {
        self::assertSafeDatabase();

        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'DB_URL' => '']);
        $processes = [];
        $pipes = [];
        $out = [];
        $err = [];

        DB::select('select pg_advisory_lock(?)', [self::START_BARRIER]);
        $released = false;

        try {
            foreach ($jobs as $i => $job) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__.'/worker.php', $job['action'], (string) json_encode($job['params'])],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes[$i],
                    dirname(__DIR__, 2),
                    $env,
                );

                if (! is_resource($process)) {
                    throw new RuntimeException('No se pudo lanzar el proceso hijo.');
                }

                stream_set_blocking($pipes[$i][1], false);
                stream_set_blocking($pipes[$i][2], false);
                $processes[$i] = $process;
                $out[$i] = '';
                $err[$i] = '';
            }

            $deadline = microtime(true) + self::TIMEOUT;
            $open = [];

            foreach ($pipes as $i => $pair) {
                $open["o{$i}"] = $pair[1];
                $open["e{$i}"] = $pair[2];
            }

            while ($open !== []) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Tiempo agotado esperando a los procesos hijos. stderr: '.implode(' | ', array_filter($err)));
                }

                $read = array_values($open);
                $write = null;
                $except = null;

                if (stream_select($read, $write, $except, 0, 200000) === false) {
                    throw new RuntimeException('Falló stream_select sobre los procesos hijos.');
                }

                foreach ($read as $stream) {
                    $key = array_search($stream, $open, true);
                    $chunk = (string) fread($stream, 65536);
                    $i = (int) substr((string) $key, 1);

                    if (str_starts_with((string) $key, 'o')) {
                        $out[$i] .= $chunk;
                    } else {
                        $err[$i] .= $chunk;
                    }

                    if ($chunk === '' && feof($stream)) {
                        unset($open[$key]);
                    }
                }

                if (! $released && count(array_filter($out, fn (string $text) => str_contains($text, "READY\n"))) === count($jobs)) {
                    DB::select('select pg_advisory_unlock(?)', [self::START_BARRIER]);
                    $released = true;
                }

                // Un hijo que murió antes de avisar que estaba listo: no se espera más.
                if (! $released) {
                    foreach ($processes as $i => $process) {
                        if (! proc_get_status($process)['running'] && ! str_contains($out[$i], "READY\n")) {
                            throw new RuntimeException("El proceso hijo {$i} murió antes de estar listo. stderr: {$err[$i]} stdout: {$out[$i]}");
                        }
                    }
                }
            }
        } finally {
            if (! $released) {
                DB::select('select pg_advisory_unlock(?)', [self::START_BARRIER]);
            }

            foreach ($processes as $process) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
            }
        }

        $results = [];

        foreach ($processes as $i => $process) {
            $exit = proc_close($process);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $out[$i])), fn (string $line) => $line !== '' && $line !== 'READY'));
            $decoded = $lines === [] ? null : json_decode((string) end($lines), true);

            if ($exit !== 0 || ! is_array($decoded)) {
                throw new RuntimeException("El proceso hijo {$i} falló (código {$exit}). stderr: {$err[$i]} stdout: {$out[$i]}");
            }

            $results[] = $decoded;
        }

        return $results;
    }

    /**
     * Separa aciertos y rechazos y exige que todo rechazo sea una RuntimeException con un mensaje documentado
     * (nunca un interbloqueo, una violación de unicidad ni otro error de base de datos).
     *
     * @param  list<array{ok: bool, data?: mixed, class?: string, message?: string}>  $results
     * @param  list<string>  $documentedPrefixes
     * @return array{ok: list<array<string, mixed>>, rejected: list<string>}
     */
    public static function split(array $results, array $documentedPrefixes): array
    {
        $ok = [];
        $rejected = [];

        foreach ($results as $result) {
            if ($result['ok']) {
                $ok[] = $result;

                continue;
            }

            $message = (string) ($result['message'] ?? '');
            $documented = ($result['class'] ?? '') === RuntimeException::class
                && collect($documentedPrefixes)->contains(fn (string $prefix) => str_starts_with($message, $prefix));

            if (! $documented) {
                throw new RuntimeException('Error no documentado en un proceso hijo: '.($result['class'] ?? '?').': '.$message);
            }

            $rejected[] = $message;
        }

        return ['ok' => $ok, 'rejected' => $rejected];
    }

    /**
     * Borra todo lo que crearon la prueba y sus procesos hijos, en orden inverso de dependencias.
     * El kardex es de solo inserción (C10): su trigger se desactiva solo dentro de esta transacción,
     * que lo vuelve a activar antes del commit (si algo falla, se revierte todo). Sin TRUNCATE ni DROP.
     */
    public static function cleanup(): void
    {
        self::assertSafeDatabase();

        if (self::$userIds === [] && self::$productIds === [] && self::$customerIds === []) {
            return;
        }

        $users = self::$userIds;
        $products = self::$productIds;
        $customers = self::$customerIds;
        $rates = self::$exchangeRateIds;

        DB::transaction(function () use ($users, $products, $customers, $rates) {
            $batches = Batch::query()->whereIn('product_id', $products)->pluck('id')->all();
            $counts = InventoryCount::query()->whereIn('created_by', $users)->pluck('id')->all();

            // Ventas y abonos de las rutas de dinero (M5b): se ubican por cliente y por usuario, porque
            // los crean los procesos hijos y el padre no conoce sus identificadores.
            $sales = Sale::query()->where(function ($query) use ($customers, $users) {
                $query->whereIn('customer_id', $customers)->orWhereIn('user_id', $users);
            })->pluck('id')->all();
            $payments = CustomerPayment::query()->where(function ($query) use ($customers, $users) {
                $query->whereIn('customer_id', $customers)->orWhereIn('user_id', $users);
            })->pluck('id')->all();
            $sessions = CashSession::query()->whereIn('user_id', $users)->pluck('id')->all();

            DB::table('inventory_count_lines')->where(function ($query) use ($counts, $batches) {
                $query->whereIn('count_id', $counts)->orWhereIn('batch_id', $batches);
            })->delete();
            DB::table('inventory_counts')->whereIn('id', $counts)->delete();
            DB::table('audit_logs')->where(function ($query) use ($batches, $users, $sales, $customers) {
                $query->where(fn ($q) => $q->where('auditable_type', 'batch')->whereIn('auditable_id', $batches))
                    ->orWhere(fn ($q) => $q->where('auditable_type', 'sale')->whereIn('auditable_id', $sales))
                    ->orWhere(fn ($q) => $q->where('auditable_type', 'customer')->whereIn('auditable_id', $customers))
                    ->orWhereIn('user_id', $users);
            })->delete();

            DB::statement('ALTER TABLE inventory_movements DISABLE TRIGGER trg_inventory_movements_immutable');
            DB::table('inventory_movements')->where(function ($query) use ($batches, $users) {
                $query->whereIn('batch_id', $batches)->orWhereIn('user_id', $users);
            })->delete();
            DB::statement('ALTER TABLE inventory_movements ENABLE TRIGGER trg_inventory_movements_immutable');

            DB::table('customer_payment_allocations')->where(function ($query) use ($sales, $payments) {
                $query->whereIn('sale_id', $sales)->orWhereIn('customer_payment_id', $payments);
            })->delete();
            DB::table('customer_payments')->whereIn('id', $payments)->delete();
            DB::table('fiscal_documents')->whereIn('sale_id', $sales)->delete();
            DB::table('sale_payments')->whereIn('sale_id', $sales)->delete();
            DB::table('sale_lines')->whereIn('sale_id', $sales)->delete();
            DB::table('sales')->whereIn('id', $sales)->delete();
            DB::table('cash_session_counts')->whereIn('cash_session_id', $sessions)->delete();
            DB::table('cash_sessions')->whereIn('id', $sessions)->delete();

            DB::table('batches')->whereIn('id', $batches)->delete();
            DB::table('products')->whereIn('id', $products)->delete();
            DB::table('exchange_rates')->whereIn('id', $rates)->delete();
            DB::table('customers')->whereIn('id', $customers)->delete();
            DB::table('users')->whereIn('id', $users)->delete();
        });

        self::$userIds = [];
        self::$productIds = [];
        self::$customerIds = [];
        self::$exchangeRateIds = [];
    }
}
