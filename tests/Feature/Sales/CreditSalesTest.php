<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Exceptions\CreditLimitExceededException;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

function setupCreditSaleFixture(User $user): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => now()->subHours(2),
    ]);

    $product = Product::create([
        'name' => 'Punta trasera',
        'plu_code' => '00301',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    ProductPrice::create([
        'product_id' => $product->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '10.0000',
        'currency' => 'USD',
    ]);

    $batch = Batch::create([
        'code' => 'L-9001',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 9001,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '300.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '50.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '300.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase',
        'reference_id' => 9001,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($user->id);

    return [$product, $session];
}

function makeCreditCashier(bool $withOverride = false): User
{
    $role = Role::create(['name' => $withOverride ? 'cajero-supervisor' : 'cajero-credito']);
    $perms = [
        Permission::where('name', PermissionKey::PosSell->value)->firstOrFail()->id,
        Permission::where('name', PermissionKey::PosCloseOwn->value)->firstOrFail()->id,
        Permission::where('name', PermissionKey::SalesCreditSell->value)->firstOrFail()->id,
    ];
    if ($withOverride) {
        $perms[] = Permission::where('name', PermissionKey::SalesCreditOverride->value)->firstOrFail()->id;
    }
    $role->permissions()->sync($perms);

    $user = User::factory()->create();
    $user->roles()->attach($role);

    return $user;
}

it('authorizes customers with mandatory term days and optional USD limit, auditing credit changes [BR-29][C15]', function () {
    $admin = User::factory()->create();
    $action = new UpsertCustomerAction;

    // Sin plazo > 0, no puede autorizar crédito.
    expect(fn () => $action->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-30111222-3',
        'name' => 'Cliente Sin Plazo',
        'credit_authorized' => true,
        'credit_term_days' => 0,
    ]))->toThrow(InvalidArgumentException::class);

    // Límite opcional (null = sin límite).
    $customer = $action->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-30111222-3',
        'name' => 'Cliente Sin Límite',
        'credit_authorized' => true,
        'credit_limit_usd' => null,
        'credit_term_days' => 15,
    ], null, $admin->id);

    expect($customer->credit_authorized)->toBeTrue()
        ->and($customer->credit_limit_usd)->toBeNull()
        ->and($customer->credit_term_days)->toBe(15);

    // Actualizar límite deja registro inmutable en AuditLog (C15).
    $updated = $action->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-30111222-3',
        'name' => 'Cliente Sin Límite',
        'credit_authorized' => true,
        'credit_limit_usd' => '150.00',
        'credit_term_days' => 15,
    ], $customer, $admin->id);

    expect((string) $updated->credit_limit_usd)->toBe('150.00')
        ->and(AuditLog::where('auditable_type', 'customer')
            ->where('auditable_id', $updated->id)
            ->where('action', 'credit_updated')
            ->exists())->toBeTrue();
});

it('creates full-credit and partial-initial-payment credit sales and records initial payment in cash session [BR-29]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18111222',
        'name' => 'Carlos Crédito',
        'credit_authorized' => true,
        'credit_limit_usd' => '100.00',
        'credit_term_days' => 15,
    ]);

    // 1) Crédito total: 3 kg × $10 = $30.00 financiados, 0 pagos iniciales.
    $soldAt = CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC');
    $fullCredit = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
        'sold_at' => $soldAt->toIso8601String(),
    ], $cashier->id)->sale;

    expect($fullCredit->payment_condition)->toBe(PaymentCondition::Credit)
        ->and((string) $fullCredit->credit_amount_usd)->toBe('30.00')
        ->and((string) $fullCredit->paid_total_ves)->toBe('0.00')
        ->and($fullCredit->credit_due_at?->toDateString())->toBe('2026-12-16');

    // 2) Crédito con pago inicial: 2 kg × $10 = $20.00, abono inicial $5.00 -> crédito $15.00.
    $partialCredit = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [['payment_method_id' => $cashUsd->id, 'amount' => '5.00']],
        'sold_at' => $soldAt->toIso8601String(),
    ], $cashier->id)->sale;

    expect((string) $partialCredit->credit_amount_usd)->toBe('15.00')
        ->and((string) $partialCredit->paid_total_ves)->toBe('1000.00')
        ->and(app(CustomerReceivablesQuery::class)->balanceForCustomer($customer->id)->toInternalString())->toBe('45.00');

    // El pago inicial de $5.00 sí entra al esperado de la sesión de caja.
    $expectedRows = collect(app(CashSessionExpectedCalculator::class)->calculate($session))
        ->keyBy('payment_method_id');
    expect($expectedRows[$cashUsd->id]['payments_in'])->toBe('5.00');
});

it('rejects credit sales when offline, unauthorized customer, missing permission, or full payment [BR-29]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    $authorized = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18222333',
        'name' => 'Autorizado',
        'credit_authorized' => true,
        'credit_term_days' => 10,
    ]);

    $notAuthorized = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18333444',
        'name' => 'Sin Crédito',
        'credit_authorized' => false,
    ]);

    // Offline rechazado (BR-29).
    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $authorized->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
        'created_offline' => true,
    ], $cashier->id))->toThrow(InvalidArgumentException::class, 'conexión');

    // Cliente no autorizado.
    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $notAuthorized->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
    ], $cashier->id))->toThrow(InvalidArgumentException::class, 'autorizado');

    // Pago inicial >= total en condición crédito rechazado (debe venderse de contado).
    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $authorized->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashUsd->id, 'amount' => '10.00']],
    ], $cashier->id))->toThrow(InvalidArgumentException::class);

    // Fracción restante en Bs menor a $ 0,005 USD (redondea a $0.00 USD): rechaza.
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $authorized->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '1999.50']],
    ], $cashier->id))->toThrow(InvalidArgumentException::class, '0,01');

    // Usuario sin permiso sales.credit-sell.
    $regularCashier = User::factory()->create();
    $regularCashier->roles()->attach(Role::where('name', 'cajero')->first());
    $regularSession = app(OpenCashSessionAction::class)->execute($regularCashier->id);

    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $regularSession->id,
        'customer_id' => $authorized->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
    ], $regularCashier->id))->toThrow(RuntimeException::class, 'permiso');
});

it('allows multiple credit sales without blocking when credit_limit_usd is null and enforces limit + audited override when set [BR-32][C15]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);

    $adminRole = Role::where('is_system', true)->first();
    $supervisor = User::factory()->create(['password' => 'secret-pass']);
    $supervisor->roles()->attach($adminRole);

    // 1) Cliente sin límite configurado: acumula varias ventas sin bloqueo.
    $noLimitCustomer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-40111222-1',
        'name' => 'Distribuidora Libre',
        'credit_authorized' => true,
        'credit_limit_usd' => null,
        'credit_term_days' => 7,
    ]);

    foreach ([1, 2] as $i) {
        app(CreateSaleAction::class)->execute([
            'cash_session_id' => $session->id,
            'customer_id' => $noLimitCustomer->id,
            'payment_condition' => PaymentCondition::Credit->value,
            'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
            'payments' => [],
        ], $cashier->id);
    }

    expect(app(CustomerReceivablesQuery::class)->balanceForCustomer($noLimitCustomer->id)->toInternalString())->toBe('100.00');

    // 2) Cliente con límite de $40.00: primera de $30 pasa, segunda de $20 bloquea con CreditLimitExceededException.
    $limitedCustomer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18444555',
        'name' => 'Cliente Con Límite',
        'credit_authorized' => true,
        'credit_limit_usd' => '40.00',
        'credit_term_days' => 15,
    ]);

    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $limitedCustomer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
    ], $cashier->id);

    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $limitedCustomer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
    ], $cashier->id))->toThrow(CreditLimitExceededException::class);

    // Con clave incorrecta o usuario sin permiso sigue bloqueando.
    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $limitedCustomer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'credit_override' => [
            'approved' => true,
            'email' => $supervisor->email,
            'password' => 'wrong-pass',
        ],
    ], $cashier->id))->toThrow(RuntimeException::class);

    // Con credenciales válidas de supervisor con sales.credit-override, aprueba y audita (C15).
    $overridden = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $limitedCustomer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'credit_override' => [
            'approved' => true,
            'email' => $supervisor->email,
            'password' => 'secret-pass',
            'reason' => 'Cliente frecuente aprobado por gerencia',
        ],
    ], $cashier->id)->sale;

    expect($overridden->credit_override_by)->toBe($supervisor->id)
        ->and($overridden->credit_override_reason)->toBe('Cliente frecuente aprobado por gerencia')
        ->and(AuditLog::where('auditable_type', 'sale')
            ->where('auditable_id', $overridden->id)
            ->where('action', 'credit_limit_overridden')
            ->exists())->toBeTrue();
});

it('flags overdue debt without blocking new credit sales and adds zero interest or late fees [BR-32][BR-33]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18555666',
        'name' => 'Cliente Vencido',
        'credit_authorized' => true,
        'credit_term_days' => 5,
    ]);

    // Venta emitida hace 20 días (vencida hace 15 días).
    $oldSoldAt = CarbonImmutable::now('America/Caracas')->subDays(20)->utc();
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => $oldSoldAt->toIso8601String(),
    ], $cashier->id);

    $query = app(CustomerReceivablesQuery::class);
    $openSales = $query->openCreditSalesForCustomer($customer->id);

    expect($openSales)->toHaveCount(1)
        ->and($openSales->first()['is_overdue'])->toBeTrue()
        ->and($openSales->first()['days_overdue'])->toBe(15)
        // BR-33: sin intereses ni recargos por mora, exactamente $20.00.
        ->and($openSales->first()['pending_usd'])->toBe('20.00')
        ->and($query->balanceForCustomer($customer->id)->toInternalString())->toBe('20.00');

    // BR-32: al vencer el plazo se genera alerta pero NO bloquea nuevas ventas al cliente.
    $second = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
    ], $cashier->id)->sale;

    expect($second->id)->not->toBeNull()
        ->and($query->balanceForCustomer($customer->id)->toInternalString())->toBe('30.00');
});
