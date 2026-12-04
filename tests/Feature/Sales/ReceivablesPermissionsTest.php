<?php

declare(strict_types=1);

use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

it('assigns M5b receivables and credit permissions only to administrador by default [BR-29][C14]', function () {
    $this->seed(RolePermissionSeeder::class);

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    foreach ([
        PermissionKey::SalesCreditSell,
        PermissionKey::SalesCreditOverride,
        PermissionKey::ReceivablesView,
        PermissionKey::ReceivablesCollect,
    ] as $permission) {
        expect($admin->hasPermission($permission->value))->toBeTrue()
            ->and($cashier->hasPermission($permission->value))->toBeFalse()
            ->and($butcher->hasPermission($permission->value))->toBeFalse();
    }

    expect(Gate::forUser($admin)->allows('sellOnCredit', Sale::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('overrideCreditLimit', Sale::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('viewAny', CustomerPayment::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('create', CustomerPayment::class))->toBeTrue()
        ->and(Gate::forUser($cashier)->allows('sellOnCredit', Sale::class))->toBeFalse()
        ->and(Gate::forUser($cashier)->allows('overrideCreditLimit', Sale::class))->toBeFalse()
        ->and(Gate::forUser($cashier)->allows('viewAny', CustomerPayment::class))->toBeFalse()
        ->and(Gate::forUser($cashier)->allows('create', CustomerPayment::class))->toBeFalse();
});
