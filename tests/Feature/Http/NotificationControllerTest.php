<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

function createNotificationTestUser(PermissionKey $permissionKey): User
{
    $role = Role::create(['name' => 'ctrl-role-'.uniqid()]);
    $permId = Permission::where('name', $permissionKey->value)->firstOrFail()->id;
    $role->permissions()->sync([$permId]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    return $user;
}

it('requires authentication and returns only the authenticated user notifications', function () {
    $this->getJson('/notifications')->assertUnauthorized();

    $alice = createNotificationTestUser(PermissionKey::PurchasingReceive);
    $bob = createNotificationTestUser(PermissionKey::SalesView);

    // Aviso de una tarea que sigue pendiente: el buzón reconcilia los de recepción resuelta
    // (S1) y aquí solo se prueba el contrato JSON del buzón.
    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::PurchasingReceive],
        new OperationalAlertNotification(
            title: 'Aviso para Alice',
            body: 'Factura F-10',
            url: '/admin/butchery-orders/10',
            tone: 'info',
            category: 'butchery_deviation',
            dedupeKey: 'butchery-deviation:10',
        ),
    );

    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::SalesView],
        new OperationalAlertNotification(
            title: 'Discrepancia para Bob',
            body: 'Venta V-1',
            url: '/admin/sales/1',
            tone: 'warning',
            category: 'sync_discrepancy',
            dedupeKey: 'sale-discrepancy:1',
        ),
    );

    $response = $this->actingAs($alice)->getJson('/notifications')->assertOk();
    $response->assertJsonPath('unread_count', 1)
        ->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.title', 'Aviso para Alice')
        ->assertJsonPath('items.0.url', '/admin/butchery-orders/10')
        ->assertJsonPath('items.0.category', 'butchery_deviation');
});

it('marks individual notification read, blocks foreign notification ids with 404, and marks all read', function () {
    $alice = createNotificationTestUser(PermissionKey::PurchasingReceive);
    $bob = createNotificationTestUser(PermissionKey::SalesView);

    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::PurchasingReceive],
        new OperationalAlertNotification(
            title: 'Aviso 1',
            body: 'Detalle 1',
            url: '/purchasing/receipts/1',
            tone: 'info',
            category: 'pending_receipt',
        ),
    );
    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::PurchasingReceive],
        new OperationalAlertNotification(
            title: 'Aviso 2',
            body: 'Detalle 2',
            url: '/purchasing/receipts/2',
            tone: 'info',
            category: 'pending_receipt',
        ),
    );
    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::SalesView],
        new OperationalAlertNotification(
            title: 'Aviso Bob',
            body: 'Solo Bob',
            url: '/admin/sales/9',
            tone: 'warning',
            category: 'sync_discrepancy',
        ),
    );

    $aliceNotifs = $alice->notifications()->latest()->get();
    $bobNotif = $bob->notifications()->firstOrFail();

    // No permite marcar notificaciones ajenas (retorna 404 sin filtrar existencia ni usar abort 403).
    $this->actingAs($alice)->postJson("/notifications/{$bobNotif->id}/read")->assertNotFound();

    $this->actingAs($alice)
        ->postJson("/notifications/{$aliceNotifs[0]->id}/read")
        ->assertOk()
        ->assertJsonPath('unread_count', 1);

    $this->actingAs($alice)
        ->postJson('/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    expect($bob->fresh()->unreadNotifications()->count())->toBe(1);
});

it('returns 404 for a non-uuid notification id instead of a database error', function () {
    $alice = createNotificationTestUser(PermissionKey::PurchasingReceive);

    $this->actingAs($alice)->postJson('/notifications/1/read')->assertNotFound();
});

it('enables databaseNotifications on Filament admin panel and renders the sound toggle', function () {
    expect(filament()->getPanel('admin')->hasDatabaseNotifications())->toBeTrue();

    $user = createNotificationTestUser(PermissionKey::PosSell);

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertSee('filament-notification-sound-toggle');
});
