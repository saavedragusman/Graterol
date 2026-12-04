<?php

declare(strict_types=1);

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Settings\Actions\SavePaymentMethodAction;
use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('registers final consumer with cedula and taxpayer with RIF and business name [BR-23]', function () {
    $action = new UpsertCustomerAction;

    $consumer = $action->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => '21367322',
        'name' => 'Guzmán Saavedra',
        'address' => 'Valera',
    ]);

    expect($consumer->document_id)->toBe('V-21367322')
        ->and($consumer->type)->toBe(CustomerType::FinalConsumer);

    $taxpayer = $action->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'j-503281219',
        'name' => 'Comercial Ejemplo, C.A.',
    ]);

    expect($taxpayer->document_id)->toBe('J-50328121-9')
        ->and($taxpayer->type)->toBe(CustomerType::Taxpayer);
});

it('rejects invalid cedula or RIF formats and duplicate documents [BR-23]', function () {
    $action = new UpsertCustomerAction;

    expect(fn () => $action->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'J-12345678-9',
        'name' => 'No es cédula',
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn () => $action->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'V-12345',
        'name' => 'RIF incompleto',
    ]))->toThrow(InvalidArgumentException::class);

    $action->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-15444333',
        'name' => 'Cliente Uno',
    ]);

    expect(fn () => $action->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => '15444333',
        'name' => 'Cliente Duplicado',
    ]))->toThrow(InvalidArgumentException::class);
});

it('seeds default payment methods and audits changes via SavePaymentMethodAction [BR-19][C15]', function () {
    $this->seed(PaymentMethodSeeder::class);

    expect(PaymentMethod::count())->toBe(6)
        ->and(PaymentMethod::where('currency', 'USD')->where('applies_igtf', true)->count())->toBe(2)
        ->and(PaymentMethod::where('is_cash', true)->count())->toBe(2);

    $admin = User::factory()->create();
    $action = new SavePaymentMethodAction;

    $created = $action->execute([
        'name' => 'Biopago',
        'code' => 'biopago',
        'currency' => 'VES',
        'requires_reference' => true,
        'sort_order' => 70,
    ], null, $admin->id);

    expect($created->code)->toBe('biopago')
        ->and(AuditLog::where('auditable_type', 'payment_method')->where('auditable_id', $created->id)->exists())->toBeTrue();
});

it('seeds and updates M5 company and POS settings [BR-18][BR-20][BR-25]', function () {
    $this->seed(SettingSeeder::class);

    $settings = app(CompanySettings::class);
    expect($settings->igtfEnabled())->toBeFalse()
        ->and($settings->igtfRate())->toBe('3.00')
        ->and($settings->scaleEan13Prefix())->toBe('20')
        ->and($settings->requireManualInvoiceOnSale())->toBeFalse();

    $admin = User::factory()->create();
    app(UpdateSettingsAction::class)->execute([
        CompanySettings::RIF => 'j-31001116-8',
        CompanySettings::FISCAL_ADDRESS => 'Av. Principal Local 1, Valera',
        CompanySettings::IGTF_ENABLED => 'true',
        CompanySettings::IGTF_RATE => '3,5',
        CompanySettings::SCALE_EAN13_PREFIX => '22',
        CompanySettings::REQUIRE_MANUAL_INVOICE => 'true',
    ], $admin->id);

    $fresh = app(CompanySettings::class);
    expect($fresh->rif())->toBe('J-31001116-8')
        ->and($fresh->fiscalAddress())->toBe('Av. Principal Local 1, Valera')
        ->and($fresh->igtfEnabled())->toBeTrue()
        ->and($fresh->igtfRate())->toBe('3.50')
        ->and($fresh->scaleEan13Prefix())->toBe('22')
        ->and($fresh->requireManualInvoiceOnSale())->toBeTrue();
});

it('assigns new M5 permissions only to administrador by default [BR-03][C14]', function () {
    $this->seed(RolePermissionSeeder::class);

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    expect($admin->hasPermission(PermissionKey::SalesView->value))->toBeTrue()
        ->and($admin->hasPermission(PermissionKey::PosCloseAny->value))->toBeTrue()
        ->and($admin->hasPermission(PermissionKey::CustomersManage->value))->toBeTrue()
        ->and($cashier->hasPermission(PermissionKey::PosSell->value))->toBeTrue()
        ->and($cashier->hasPermission(PermissionKey::PosCloseOwn->value))->toBeTrue()
        ->and($cashier->hasPermission(PermissionKey::PosCloseAny->value))->toBeFalse()
        ->and($cashier->hasPermission(PermissionKey::SalesView->value))->toBeFalse();
});
