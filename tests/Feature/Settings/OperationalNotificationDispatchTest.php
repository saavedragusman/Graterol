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

/** @param list<PermissionKey> $permissionKeys */
function createUserWithPermissions(array $permissionKeys, bool $active = true): User
{
    $role = Role::create(['name' => 'role-'.uniqid()]);
    $permIds = array_map(
        static fn (PermissionKey $key): int => Permission::where('name', $key->value)->firstOrFail()->id,
        $permissionKeys,
    );
    $role->permissions()->sync($permIds);

    $user = User::factory()->create(['is_active' => $active]);
    $user->roles()->attach($role);

    return $user;
}

it('persists Filament-compatible jsonb notifications only to active authorized users and deduplicates by key', function () {
    $authorized = createUserWithPermissions([PermissionKey::PurchasingReceive]);
    $inactive = createUserWithPermissions([PermissionKey::PurchasingReceive], active: false);
    $unauthorized = createUserWithPermissions([PermissionKey::PosSell]);

    $action = app(DispatchOperationalNotificationAction::class);

    $alert = new OperationalAlertNotification(
        title: 'Nueva recepción pendiente',
        body: 'Avícola Demo · Factura F-100',
        url: '/purchasing/receipts/42',
        tone: 'info',
        category: 'pending_receipt',
        dedupeKey: 'pending-receipt:42',
    );

    expect($action->execute([PermissionKey::PurchasingReceive], $alert))->toBe(1);
    // Segundo despacho con misma dedupe_key no duplica la notificación no leída.
    expect($action->execute([PermissionKey::PurchasingReceive], $alert))->toBe(0);

    // Consulta exacta de Filament 5 sobre PostgreSQL jsonb (`data->format = filament`).
    $filamentRows = $authorized->notifications()->where('data->format', 'filament')->get();
    expect($filamentRows)->toHaveCount(1);

    $data = $filamentRows->first()->data;
    expect($data['format'])->toBe('filament')
        ->and($data['title'])->toBe('Nueva recepción pendiente')
        ->and($data['url'])->toBe('/purchasing/receipts/42')
        ->and($data['category'])->toBe('pending_receipt')
        ->and($data['dedupe_key'])->toBe('pending-receipt:42')
        ->and($data['actions'][0]['url'])->toBe('/purchasing/receipts/42');

    expect($inactive->notifications()->count())->toBe(0)
        ->and($unauthorized->notifications()->count())->toBe(0);

    // Auto-lectura por dedupe_key (DEC-NOTIF-03).
    expect($action->markReadByDedupeKey('pending-receipt:42'))->toBe(1)
        ->and($authorized->unreadNotifications()->count())->toBe(0);
});

it('resolves per-recipient URLs using a closure without sending duplicates across overlapping permissions', function () {
    $butcher = createUserWithPermissions([PermissionKey::ButcheryProcess]);
    $manager = createUserWithPermissions([PermissionKey::ReportsView]);
    $both = createUserWithPermissions([PermissionKey::ButcheryProcess, PermissionKey::ReportsView]);

    $sent = app(DispatchOperationalNotificationAction::class)->execute(
        [PermissionKey::ButcheryProcess, PermissionKey::ButcheryManageTemplates, PermissionKey::ReportsView],
        static function (User $user): OperationalAlertNotification {
            $canOpenOrder = $user->hasPermission(PermissionKey::ButcheryProcess->value)
                || $user->hasPermission(PermissionKey::ButcheryManageTemplates->value);

            return new OperationalAlertNotification(
                title: 'Desvío de merma en orden DSP-0010',
                body: '1 corte superó el umbral de 2,00 pts.',
                url: $canOpenOrder ? '/admin/butchery-orders/10' : '/admin/reportes/rendimiento',
                tone: 'warning',
                category: 'butchery_deviation',
                dedupeKey: 'butchery-deviation:10',
            );
        },
    );

    expect($sent)->toBe(3)
        ->and($butcher->notifications()->first()?->data['url'])->toBe('/admin/butchery-orders/10')
        ->and($manager->notifications()->first()?->data['url'])->toBe('/admin/reportes/rendimiento')
        ->and($both->notifications()->count())->toBe(1)
        ->and($both->notifications()->first()?->data['url'])->toBe('/admin/butchery-orders/10');
});
