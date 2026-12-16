<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CloseButcheryOrderAction;
use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Purchasing\Actions\CreatePurchaseAction;
use App\Domain\Purchasing\Actions\DeleteDraftPurchaseAction;
use App\Domain\Purchasing\Actions\ReceivePurchaseAction;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\SyncOfflineSalesAction;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Jobs\CheckBatchExpiryNotificationsJob;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Support\DisplayTimezone;
use App\Support\WebPush\WebPushSender;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

/** @param list<PermissionKey> $permissionKeys */
function makeNotifUser(array $permissionKeys): User
{
    $role = Role::create(['name' => 'notif-role-'.uniqid()]);
    $permIds = array_map(
        static fn (PermissionKey $key): int => Permission::where('name', $key->value)->firstOrFail()->id,
        $permissionKeys,
    );
    $role->permissions()->sync($permIds);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    return $user;
}

/**
 * Simula un backend de notificaciones caído: cualquier despacho lanza.
 * DEC-NOTIF-02: la notificación es best-effort, jamás cambia el resultado
 * observable de la operación principal.
 */
function failOperationalNotifications(): void
{
    app()->instance(DispatchOperationalNotificationAction::class, new class extends DispatchOperationalNotificationAction
    {
        public function execute(array $permissions, OperationalAlertNotification|Closure $notification, bool $dedupeOnlyUnread = true): int
        {
            throw new RuntimeException('notification backend caido');
        }
    });
}

it('notifies purchasing.receive on draft purchase creation and auto-marks read on receive or delete [BR-06][DEC-NOTIF-03]', function () {
    $this->instance(WebPushSender::class, new class implements WebPushSender
    {
        public function send(iterable $subscriptions, array $payload): array
        {
            return [];
        }
    });

    $receiver = makeNotifUser([PermissionKey::PurchasingReceive]);
    $cashier = makeNotifUser([PermissionKey::PosSell]);

    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $receiver->id,
        'effective_at' => now()->subHour(),
    ]);

    $supplier = Supplier::create(['name' => 'Avícola Demo']);
    $product = Product::create([
        'name' => 'Pollo entero',
        'plu_code' => '00101',
        'product_type' => ProductType::RawMaterial,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $p1 = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-1001',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '100.000', 'line_amount' => '200.00']],
        createdBy: $receiver->id,
    );

    expect($receiver->unreadNotifications()->count())->toBe(1)
        ->and($receiver->notifications()->first()?->data['url'])->toBe("/purchasing/receipts/{$p1->id}")
        ->and($cashier->notifications()->count())->toBe(0);

    // Al recibir la compra, la notificación pendiente se marca automáticamente como leída.
    $lineId = $p1->lines->first()->id;
    app(ReceivePurchaseAction::class)->execute(
        $p1,
        [$lineId => ['received_weight_kg' => '99.500']],
        $receiver->id,
    );
    expect($receiver->fresh()->unreadNotifications()->count())->toBe(0);

    // Al crear un segundo borrador y eliminarlo, también se marca como leída.
    $p2 = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-1002',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '50.000', 'line_amount' => '100.00']],
        createdBy: $receiver->id,
    );
    expect($receiver->fresh()->unreadNotifications()->count())->toBe(1);

    app(DeleteDraftPurchaseAction::class)->execute($p2);
    expect($receiver->fresh()->unreadNotifications()->count())->toBe(0);
});

it('sends 1 aggregated alert with per-permission URLs when closing a butchery order over deviation threshold [BR-11][DEC-NOTIF-01]', function () {
    $butcher = makeNotifUser([PermissionKey::ButcheryProcess]);
    $manager = makeNotifUser([PermissionKey::ReportsView]);

    $raw = Product::create([
        'name' => 'Res en canal',
        'plu_code' => '00110',
        'product_type' => ProductType::RawMaterial,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    $cut1 = Product::create([
        'name' => 'Solomo',
        'plu_code' => '00111',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    $cut2 = Product::create([
        'name' => 'Costilla',
        'plu_code' => '00112',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create(['product_id' => $cut1->id, 'price_list' => PriceList::Detail->value, 'amount' => '8.0000', 'currency' => 'USD']);
    ProductPrice::create(['product_id' => $cut2->id, 'price_list' => PriceList::Detail->value, 'amount' => '5.0000', 'currency' => 'USD']);

    $batch = Batch::create([
        'code' => 'L-DESP-1',
        'product_id' => $raw->id,
        'source_type' => 'purchase_line',
        'source_id' => 1,
        'unit' => 'kg',
        'unit_cost' => '4.0000',
        'total_cost' => '400.00',
        'currency' => 'USD',
        'exchange_rate' => '200.00',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '100.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '4.0000',
        'total_cost' => '400.00',
        'user_id' => $butcher->id,
        'reference_type' => 'purchase',
        'reference_id' => 1,
        'reason' => 'Stock',
        'occurred_at' => now(),
    ]);

    $template = app(CreateButcheryTemplateAction::class)->execute(
        rawMaterialProductId: $raw->id,
        name: 'Canal estándar',
        expectedShrinkagePercent: '10.00',
        lines: [
            ['cut_product_id' => $cut1->id, 'expected_yield_percent' => '50.00'],
            ['cut_product_id' => $cut2->id, 'expected_yield_percent' => '40.00'],
        ],
        createdByUserId: $butcher->id,
    );

    expect($template->id)->toBeInt();

    $order = app(OpenButcheryOrderAction::class)->execute(
        batchId: $batch->id,
        inputWeightKg: '100.000',
        butcherId: $butcher->id,
    );

    // Ambos cortes por encima del umbral de 2,00 pts (45% vs 50% -> -5 pts; 35% vs 40% -> -5 pts).
    foreach ($order->lines as $line) {
        $weight = $line->cut_product_id === $cut1->id ? '45.000' : '35.000';
        app(RegisterButcheryOutputWeightAction::class)->execute($line->id, $weight);
    }

    app(CloseButcheryOrderAction::class)->execute($order->id, $butcher->id);

    expect($butcher->notifications()->count())->toBe(1)
        ->and($manager->notifications()->count())->toBe(1)
        ->and($butcher->notifications()->first()?->data['url'])->toBe("/admin/butchery-orders/{$order->id}")
        ->and($manager->notifications()->first()?->data['url'])->toBe('/admin/reportes/rendimiento')
        ->and($manager->notifications()->first()?->data['body'])->toContain('2 cortes superaron');
});

it('notifies sales.view on offline sync discrepancy and skips duplicate retries [BR-26][DEC-NOTIF-02]', function () {
    $supervisor = makeNotifUser([PermissionKey::SalesView]);
    $cashier = makeNotifUser([PermissionKey::PosSell, PermissionKey::PosCloseOwn]);

    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $supervisor->id,
        'effective_at' => now()->subHour(),
    ]);

    $product = Product::create([
        'name' => 'Lomito',
        'plu_code' => '00201',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create(['product_id' => $product->id, 'price_list' => PriceList::Detail->value, 'amount' => '10.0000', 'currency' => 'USD']);

    $batch = Batch::create([
        'code' => 'L-POS-1',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 2,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'user_id' => $supervisor->id,
        'reference_type' => 'purchase',
        'reference_id' => 2,
        'reason' => 'Stock',
        'occurred_at' => now(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($cashier->id);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $payload = [
        'client_uuid' => '99999999-9999-4999-8999-999999999999',
        'cash_session_id' => $session->id,
        'customer' => ['type' => 'final_consumer', 'document_id' => 'V-19000111', 'name' => 'Cliente Sync'],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        // Precio real: Bs 2.000,00; provisional enviado: Bs 1.900,00 -> has_sync_discrepancy = true.
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => now()->toIso8601String(),
        'provisional' => ['exchange_rate' => '190.00', 'total_ves' => '1900.00', 'total_usd' => '10.00'],
    ];

    $syncAction = app(SyncOfflineSalesAction::class);
    $first = $syncAction->execute([$payload], $cashier->id);

    expect($first[0]['status'])->toBe('synced')
        ->and($first[0]['has_sync_discrepancy'])->toBeTrue()
        ->and($supervisor->notifications()->count())->toBe(1)
        ->and($supervisor->notifications()->first()?->data['url'])->toBe('/admin/sales/'.$first[0]['sale_id'])
        ->and($cashier->notifications()->count())->toBe(0);

    // Reintento idempotente con mismo client_uuid no vuelve a notificar.
    $second = $syncAction->execute([$payload], $cashier->id);
    expect($second[0]['status'])->toBe('duplicate')
        ->and($supervisor->fresh()->notifications()->count())->toBe(1);
});

it('notifies inventory.view once per expired and expiring batch and schedules the daily job [BR-14][DEC-NOTIF-04][DEC-NOTIF-05]', function () {
    $invUser = makeNotifUser([PermissionKey::InventoryView]);

    $product = Product::create([
        'name' => 'Chorizo artesanal',
        'plu_code' => '00301',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $todayUtc = CarbonImmutable::now('UTC')->startOfDay();

    $expired = Batch::create([
        'code' => 'L-VENC-1',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 10,
        'unit' => 'kg',
        'unit_cost' => '3.0000',
        'total_cost' => '30.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(10),
        'expires_at' => $todayUtc->subDay(),
    ]);
    $expiring = Batch::create([
        'code' => 'L-PROX-1',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 11,
        'unit' => 'kg',
        'unit_cost' => '3.0000',
        'total_cost' => '30.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(2),
        'expires_at' => $todayUtc->addDays(2),
    ]);
    $zeroBalance = Batch::create([
        'code' => 'L-CERO-1',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 12,
        'unit' => 'kg',
        'unit_cost' => '3.0000',
        'total_cost' => '0.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(10),
        'expires_at' => $todayUtc->subDays(2),
    ]);

    foreach ([$expired, $expiring] as $b) {
        InventoryMovement::create([
            'batch_id' => $b->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '3.0000',
            'total_cost' => '30.00',
            'user_id' => $invUser->id,
            'reference_type' => 'purchase',
            'reference_id' => $b->source_id,
            'reason' => 'Stock',
            'occurred_at' => now(),
        ]);
    }
    expect($zeroBalance->id)->toBeInt();

    CheckBatchExpiryNotificationsJob::dispatchSync();

    // DEC-NOTIF-05: el lote ya vencido notifica con dedupe permanente; el que está
    // dentro del umbral (3 días por defecto) notifica una sola vez al entrar en él;
    // el de saldo cero nunca notifica.
    expect($invUser->notifications()->count())->toBe(2);
    $keys = $invUser->notifications()->pluck('data')->map(fn ($d) => $d['dedupe_key'])->all();
    expect($keys)->toContain("batch-expired:{$expired->id}")
        ->toContain("batch-expiring:{$expiring->id}")
        ->not->toContain("batch-expiring:{$zeroBalance->id}");

    // Segunda ejecución diaria (incluso si fueron marcadas como leídas) no duplica alertas.
    $invUser->unreadNotifications()->update(['read_at' => now()]);
    CheckBatchExpiryNotificationsJob::dispatchSync();
    expect($invUser->fresh()->notifications()->count())->toBe(2);

    $events = collect(app(Schedule::class)->events());
    expect($events->contains(fn ($e) => $e->description === 'inventory-batch-expiry-notifications'))->toBeTrue();
});

it('keeps the sale synced and created when the notification dispatch fails [DEC-NOTIF-02]', function () {
    $supervisor = makeNotifUser([PermissionKey::SalesView]);
    $cashier = makeNotifUser([PermissionKey::PosSell, PermissionKey::PosCloseOwn]);

    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $supervisor->id,
        'effective_at' => now()->subHour(),
    ]);

    $product = Product::create([
        'name' => 'Lomito',
        'plu_code' => '00201',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create(['product_id' => $product->id, 'price_list' => PriceList::Detail->value, 'amount' => '10.0000', 'currency' => 'USD']);

    $batch = Batch::create([
        'code' => 'L-POS-1',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 2,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'user_id' => $supervisor->id,
        'reference_type' => 'purchase',
        'reference_id' => 2,
        'reason' => 'Stock',
        'occurred_at' => now(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($cashier->id);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $payload = [
        'client_uuid' => '99999999-9999-4999-8999-999999999998',
        'cash_session_id' => $session->id,
        'customer' => ['type' => 'final_consumer', 'document_id' => 'V-19000111', 'name' => 'Cliente Sync'],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        // Precio real: Bs 2.000,00; provisional enviado: Bs 1.900,00 -> has_sync_discrepancy = true.
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => now()->toIso8601String(),
        'provisional' => ['exchange_rate' => '190.00', 'total_ves' => '1900.00', 'total_usd' => '10.00'],
    ];

    failOperationalNotifications();

    $first = app(SyncOfflineSalesAction::class)->execute([$payload], $cashier->id);

    expect($first[0]['status'])->toBe('synced')
        ->and($first[0]['has_sync_discrepancy'])->toBeTrue()
        ->and(Sale::whereKey($first[0]['sale_id'])->exists())->toBeTrue();
});

it('creates the purchase even when the notification dispatch fails [BR-06]', function () {
    $this->instance(WebPushSender::class, new class implements WebPushSender
    {
        public function send(iterable $subscriptions, array $payload): array
        {
            return [];
        }
    });

    $receiver = makeNotifUser([PermissionKey::PurchasingReceive]);

    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $receiver->id,
        'effective_at' => now()->subHour(),
    ]);

    $supplier = Supplier::create(['name' => 'Avícola Demo']);
    $product = Product::create([
        'name' => 'Pollo entero',
        'plu_code' => '00101',
        'product_type' => ProductType::RawMaterial,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    failOperationalNotifications();

    $p = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-9001',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '100.000', 'line_amount' => '200.00']],
        createdBy: $receiver->id,
    );

    expect(Purchase::whereKey($p->id)->exists())->toBeTrue()
        ->and($p->lines)->toHaveCount(1)
        ->and($receiver->notifications()->count())->toBe(0);
});

it('keeps the daily expiry check inside the Caracas calendar day at its scheduled hour [DEC-NOTIF-05]', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => $e->description === 'inventory-batch-expiry-notifications');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('5 7 * * *')
        ->and($event->timezone)->toBe(DisplayTimezone::CARACAS);

    // Invariante: 07:05 Caracas = 11:05 UTC cae en el mismo día calendario en ambos husos,
    // y es lo único que hace correcto el `now('UTC')` interno del job. Si alguien mueve la
    // hora del evento o le quita la zona, este test cae antes de que el cálculo se rompa.
    $scheduledRun = CarbonImmutable::parse('2026-12-15 07:05:00', DisplayTimezone::CARACAS);

    expect($scheduledRun->setTimezone('UTC')->toDateString())->toBe($scheduledRun->toDateString());
});

it('does not report a batch expiring today as expired when running at the scheduled hour [BR-14][DEC-NOTIF-05]', function () {
    $invUser = makeNotifUser([PermissionKey::InventoryView]);

    $product = Product::create([
        'name' => 'Chorizo artesanal',
        'plu_code' => '00301',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    // Corrida real del cron: 07:05 America/Caracas = 11:05 UTC, mismo día calendario en ambos husos.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 07:05:00', DisplayTimezone::CARACAS));

    $makeBatch = static function (string $code, string $expiresAt, int $sourceId) use ($product, $invUser): Batch {
        $batch = Batch::create([
            'code' => $code,
            'product_id' => $product->id,
            'source_type' => 'purchase_line',
            'source_id' => $sourceId,
            'unit' => 'kg',
            'unit_cost' => '3.0000',
            'total_cost' => '30.00',
            'currency' => 'USD',
            'received_at' => now()->subDays(5),
            'expires_at' => $expiresAt,
        ]);

        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '3.0000',
            'total_cost' => '30.00',
            'user_id' => $invUser->id,
            'reference_type' => 'purchase',
            'reference_id' => $sourceId,
            'reason' => 'Stock',
            'occurred_at' => now(),
        ]);

        return $batch;
    };

    // Vence hoy en Caracas: sigue siendo vendible (FEFO lo descarta recién al día siguiente).
    $expiresToday = $makeBatch('L-HOY-1', '2026-12-15 00:00:00', 30);
    $expiredYesterday = $makeBatch('L-AYER-1', '2026-12-14 00:00:00', 31);

    CheckBatchExpiryNotificationsJob::dispatchSync();

    $keys = $invUser->notifications()->pluck('data')->map(fn ($d) => $d['dedupe_key'])->all();

    expect($keys)->toContain("batch-expired:{$expiredYesterday->id}")
        ->not->toContain("batch-expired:{$expiresToday->id}");
});

it('uses absolute expiry dates and notifies an expiring batch once at the threshold [BR-14][DEC-NOTIF-05][DEC-NOTIF-06]', function () {
    $invUser = makeNotifUser([PermissionKey::InventoryView]);

    $product = Product::create([
        'name' => 'Chorizo artesanal',
        'plu_code' => '00301',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-15 07:05:00', DisplayTimezone::CARACAS));

    $makeBatch = static function (string $code, string $expiresAt, int $sourceId) use ($product, $invUser): Batch {
        $batch = Batch::create([
            'code' => $code,
            'product_id' => $product->id,
            'source_type' => 'purchase_line',
            'source_id' => $sourceId,
            'unit' => 'kg',
            'unit_cost' => '3.0000',
            'total_cost' => '30.00',
            'currency' => 'USD',
            'received_at' => now()->subDays(5),
            'expires_at' => $expiresAt,
        ]);

        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '3.0000',
            'total_cost' => '30.00',
            'user_id' => $invUser->id,
            'reference_type' => 'purchase',
            'reference_id' => $sourceId,
            'reason' => 'Stock',
            'occurred_at' => now(),
        ]);

        return $batch;
    };

    $expired = $makeBatch('L-VENC-9', '2026-12-10 00:00:00', 40);
    $expiring = $makeBatch('L-PROX-9', '2026-12-17 00:00:00', 41); // dentro del umbral (3 días)
    $tooFar = $makeBatch('L-LEJOS-9', '2026-12-25 00:00:00', 42);   // fuera del umbral

    $noBalance = Batch::create([
        'code' => 'L-CERO-9',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 43,
        'unit' => 'kg',
        'unit_cost' => '3.0000',
        'total_cost' => '0.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(5),
        'expires_at' => '2026-12-16 00:00:00',
    ]);

    CheckBatchExpiryNotificationsJob::dispatchSync();

    $rows = $invUser->notifications()->get();
    expect($rows)->toHaveCount(2);

    $byKey = $rows->keyBy(fn ($n) => $n->data['dedupe_key']);
    expect($byKey->keys()->all())
        ->toContain("batch-expired:{$expired->id}", "batch-expiring:{$expiring->id}")
        ->not->toContain("batch-expiring:{$tooFar->id}")
        ->not->toContain("batch-expiring:{$noBalance->id}");

    expect($byKey["batch-expired:{$expired->id}"]->data['body'])->toContain('venció el 10/12/2026')
        ->and($byKey["batch-expiring:{$expiring->id}"]->data['body'])->toContain('vence el 17/12/2026');

    // Ni la lectura ni la corrida siguiente repiten el aviso: un aviso por lote en toda su vida.
    $invUser->unreadNotifications()->update(['read_at' => now()]);
    CheckBatchExpiryNotificationsJob::dispatchSync();
    expect($invUser->fresh()->notifications()->count())->toBe(2);
});
