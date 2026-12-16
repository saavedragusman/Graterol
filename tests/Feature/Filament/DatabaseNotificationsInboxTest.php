<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
 * PRESERVE (S1): la bandeja de la Oficina es la de Filament y lista el buzón completo del usuario,
 * leídas incluidas; solo distingue las no leídas con una barra lateral. Ese contrato es el motivo
 * por el que el aviso de recepción pendiente resuelto se retira del buzón y no solo se marca leído
 * (`PendingReceiptAlertLifecycleTest`). Aquí se fija que el resto del buzón sigue igual.
 */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

function officeInboxUser(PermissionKey $permissionKey): User
{
    $role = Role::create(['name' => 'office-inbox-'.uniqid()]);
    $role->permissions()->sync([Permission::where('name', $permissionKey->value)->firstOrFail()->id]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    return $user;
}

/** @return list<array{title: string, url: string, unread: bool}> */
function officeInboxNotifications(User $user): array
{
    Filament::setCurrentPanel('admin');
    test()->actingAs($user->fresh());

    $component = Livewire::test(DatabaseNotifications::class);
    $notifications = $component->instance()->getNotifications();

    $rows = [];
    foreach ($notifications as $notification) {
        /** @var DatabaseNotification $notification */
        $rows[] = [
            'title' => (string) ($notification->data['title'] ?? ''),
            'url' => (string) ($notification->data['url'] ?? ''),
            'unread' => $notification->read_at === null,
        ];
    }

    return $rows;
}

it('lists pending and read operational alerts in the Office inbox without filtering read state [S1]', function () {
    $supervisor = officeInboxUser(PermissionKey::SalesView);

    app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::SalesView],
        new OperationalAlertNotification(
            title: 'Discrepancia en venta',
            body: 'Venta V-1 sincronizada con diferencia de tasa',
            url: '/admin/sales/1',
            tone: 'warning',
            category: 'sync_discrepancy',
            dedupeKey: 'sale-discrepancy:1',
        ),
    );

    expect(officeInboxNotifications($supervisor))->toBe([[
        'title' => 'Discrepancia en venta',
        'url' => '/admin/sales/1',
        'unread' => true,
    ]]);

    app(DispatchOperationalNotificationAction::class)->markReadByDedupeKey('sale-discrepancy:1');

    // El aviso leído sigue en la bandeja (contrato de Filament), solo deja de estar sin leer.
    expect(officeInboxNotifications($supervisor))->toBe([[
        'title' => 'Discrepancia en venta',
        'url' => '/admin/sales/1',
        'unread' => false,
    ]]);
});
