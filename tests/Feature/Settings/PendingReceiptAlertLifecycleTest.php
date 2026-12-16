<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Purchasing\Actions\CreatePurchaseAction;
use App\Domain\Purchasing\Actions\DeleteDraftPurchaseAction;
use App\Domain\Purchasing\Actions\ReceivePurchaseAction;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use App\Support\WebPush\WebPushSender;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
 * S1 · BR-06 · DEC-NOTIF-03: el aviso «Nueva recepción pendiente» es una tarea del buzón.
 * Cuando la recepción se confirma o el borrador se elimina, el aviso no puede quedar
 * visible en ninguna de las dos bandejas (la Oficina de Filament y la hoja de la PWA):
 * su enlace ya responde 404 y las dos bandejas listan las filas sin filtrar `read_at`.
 */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);

    // BR-26: el envío Web Push no forma parte del caso; se sustituye el transporte.
    $this->instance(WebPushSender::class, new class implements WebPushSender
    {
        public function send(iterable $subscriptions, array $payload): array
        {
            return [];
        }
    });
});

/** Usuario activo con el permiso de recepción (destinatario del aviso). */
function pendingSheetReceiver(): User
{
    $role = Role::create(['name' => 'pending-sheet-'.uniqid()]);
    $role->permissions()->sync([
        Permission::where('name', PermissionKey::PurchasingReceive->value)->firstOrFail()->id,
    ]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    return $user;
}

/** Producto comprable y tasa vigente: precondiciones de BR-02/C13 para crear la compra. */
function pendingSheetPurchasableProduct(User $user): Product
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => now()->subHour(),
    ]);

    return Product::create([
        'name' => 'Pollo entero',
        'plu_code' => '00501',
        'product_type' => ProductType::RawMaterial,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
}

/** Títulos que la bandeja de la Oficina (Filament) le muestra al usuario autenticado. */
function pendingSheetOfficeTitles(User $user): array
{
    Filament::setCurrentPanel('admin');
    test()->actingAs($user->fresh());

    $component = Livewire::test(DatabaseNotifications::class);
    /** @var iterable<DatabaseNotification> $notifications */
    $notifications = $component->instance()->getNotifications();

    $titles = [];
    foreach ($notifications as $notification) {
        $titles[] = (string) ($notification->data['title'] ?? '');
    }

    return $titles;
}

/** Títulos que la bandeja de la PWA (JSON) le muestra al usuario autenticado. */
function pendingSheetPwaTitles(User $user): array
{
    $response = test()->actingAs($user)->getJson('/notifications')->assertOk();

    /** @var list<array{title: string}> $items */
    $items = $response->json('items');

    return array_map(static fn (array $item): string => $item['title'], $items);
}

/** Claves de deduplicación guardadas en el buzón, para verificar a qué compra apunta cada aviso. */
function pendingSheetDedupeKeys(): array
{
    return DB::table('notifications')->pluck('data')
        ->map(static fn (string $data): string => (string) (json_decode($data, true)['dedupe_key'] ?? ''))
        ->all();
}

it('removes the pending receipt alert from both inboxes after the receipt is confirmed [S1][BR-06]', function () {
    $receiver = pendingSheetReceiver();
    $product = pendingSheetPurchasableProduct($receiver);
    $supplier = Supplier::create(['name' => 'Carnicería Félix']);

    $purchase = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: '65859',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '100.000', 'line_amount' => '200.00']],
        createdBy: $receiver->id,
    );

    // Punto de partida: el aviso existe y se ve en las dos bandejas mientras la compra es un borrador.
    expect(pendingSheetOfficeTitles($receiver))->toBe(['Nueva recepción pendiente'])
        ->and(pendingSheetPwaTitles($receiver))->toBe(['Nueva recepción pendiente'])
        ->and(pendingSheetDedupeKeys())->toBe(["pending-receipt:{$purchase->id}"])

        // El aviso vivo conserva el enlace y la categoría que consume la hoja de la PWA.
        ->and($this->actingAs($receiver)->getJson('/notifications')->json('items.0'))
        ->toMatchArray([
            'category' => 'pending_receipt',
            'url' => "/purchasing/receipts/{$purchase->id}",
            'read_at' => null,
        ]);

    app(ReceivePurchaseAction::class)->execute(
        $purchase,
        [$purchase->lines->first()->id => ['received_weight_kg' => '99.500']],
        $receiver->id,
    );

    expect($purchase->fresh()?->status)->toBe('received')
        ->and(pendingSheetOfficeTitles($receiver))->toBe([])
        ->and(pendingSheetPwaTitles($receiver))->toBe([])
        ->and($receiver->fresh()->unreadNotifications()->count())->toBe(0)

        // Ningún remanente del aviso: ni leído ni oculto, la fila deja el buzón.
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('removes the pending receipt alert from both inboxes after the draft is deleted [S1][BR-06]', function () {
    $receiver = pendingSheetReceiver();
    $product = pendingSheetPurchasableProduct($receiver);
    $supplier = Supplier::create(['name' => 'Carnicería Félix']);

    $purchase = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: '65860',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '50.000', 'line_amount' => '100.00']],
        createdBy: $receiver->id,
    );

    expect(pendingSheetOfficeTitles($receiver))->toBe(['Nueva recepción pendiente'])
        ->and(pendingSheetPwaTitles($receiver))->toBe(['Nueva recepción pendiente']);

    app(DeleteDraftPurchaseAction::class)->execute($purchase);

    expect(Purchase::whereKey($purchase->id)->exists())->toBeFalse()
        ->and(pendingSheetOfficeTitles($receiver))->toBe([])
        ->and(pendingSheetPwaTitles($receiver))->toBe([])
        ->and($receiver->fresh()->unreadNotifications()->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('drops already orphaned pending receipt alerts from the inboxes on the next inbox read [S1]', function () {
    $receiver = pendingSheetReceiver();

    // Fila heredada: el aviso se creó y la compra desapareció antes de esta corrección,
    // así que nadie volverá a marcar ni a retirar esa fila desde las acciones de compras.
    $now = now();
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\OperationalAlertNotification',
        'notifiable_type' => User::class,
        'notifiable_id' => $receiver->id,
        'data' => json_encode([
            'format' => 'filament',
            'title' => 'Nueva recepción pendiente',
            'body' => 'Carnicería Félix · Factura 65859 (1 línea)',
            'url' => '/purchasing/receipts/424242',
            'tone' => 'info',
            'category' => 'pending_receipt',
            'dedupe_key' => 'pending-receipt:424242',
        ], JSON_THROW_ON_ERROR),
        'read_at' => null,
        'created_at' => $now->copy()->subHours(6),
        'updated_at' => $now->copy()->subHours(6),
    ]);

    expect(pendingSheetOfficeTitles($receiver))->toBe(['Nueva recepción pendiente']);

    // La bandeja de la PWA reconcilia la fila heredada con el estado real de la compra.
    expect(pendingSheetPwaTitles($receiver))->toBe([])
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(pendingSheetOfficeTitles($receiver))->toBe([]);
});

it('keeps the inbox listing unchanged for other categories and for read alerts [S1]', function () {
    $receiver = pendingSheetReceiver();

    // PRESERVE: la reconciliación solo toca avisos de recepción pendiente ya resueltos.
    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::PurchasingReceive],
        new OperationalAlertNotification(
            title: 'Desvío de merma',
            body: 'Orden 12 · 2 cortes superaron el umbral',
            url: '/admin/butchery-orders/12',
            tone: 'warning',
            category: 'butchery_deviation',
            dedupeKey: 'butchery-deviation:12',
        ),
    );

    app(DispatchOperationalNotificationAction::class)->markReadByDedupeKey('butchery-deviation:12');
    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::PurchasingReceive],
        new OperationalAlertNotification(
            title: 'Lote vencido',
            body: 'L-VENC-1 venció el 10/12/2026',
            url: '/admin/inventario',
            tone: 'danger',
            category: 'batch_expiry',
            dedupeKey: 'batch-expired:1',
        ),
    );

    $titles = pendingSheetPwaTitles($receiver);

    expect($titles)->toEqualCanonicalizing(['Desvío de merma', 'Lote vencido'])
        ->and(DB::table('notifications')->count())->toBe(2)
        ->and($receiver->fresh()->unreadNotifications()->count())->toBe(1);
});

it('keeps the alert when the purchase is still a draft awaiting receipt [S1][BR-06]', function () {
    $receiver = pendingSheetReceiver();
    $product = pendingSheetPurchasableProduct($receiver);
    $supplier = Supplier::create(['name' => 'Carnicería Félix']);

    $purchase = app(CreatePurchaseAction::class)->execute(
        supplierId: $supplier->id,
        invoiceNumber: '65861',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '10.000', 'line_amount' => '20.00']],
        createdBy: $receiver->id,
    );

    // PRESERVE: una compra que sigue pendiente conserva su aviso tras varias lecturas del buzón.
    pendingSheetPwaTitles($receiver);
    pendingSheetPwaTitles($receiver);

    expect(pendingSheetPwaTitles($receiver))->toBe(['Nueva recepción pendiente'])
        ->and(pendingSheetOfficeTitles($receiver))->toBe(['Nueva recepción pendiente'])
        ->and($receiver->fresh()->unreadNotifications()->count())->toBe(1)
        ->and(DB::table('notifications')->where('data->dedupe_key', "pending-receipt:{$purchase->id}")->count())->toBe(1);
});
