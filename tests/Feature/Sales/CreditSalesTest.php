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
use App\Domain\Sales\Actions\CloseCashSessionAction;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Exceptions\CreditLimitExceededException;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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
    $soldAt = CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC');
    $this->travelTo($soldAt);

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

    // La venta se emite hace 20 días (vencida hace 15 días) y DEC-09 (enmendada) acota `sold_at` a
    // 7 días de antigüedad: el reloj de la prueba se retrasa al momento de la venta y luego vuelve.
    $oldSoldAt = CarbonImmutable::now('America/Caracas')->subDays(20)->utc();
    $this->travelTo($oldSoldAt);

    [$product, $session] = setupCreditSaleFixture($cashier);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18555666',
        'name' => 'Cliente Vencido',
        'credit_authorized' => true,
        'credit_term_days' => 5,
    ]);

    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::now('UTC')->toIso8601String(),
    ], $cashier->id);
    $this->travelBack();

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

it('keeps total_usd exactly equal to the sum of payment equivalents plus credit_amount_usd with the residual in a single part [C9]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);

    // Tasa del día 3,00 Bs/USD (la más reciente manda sobre la del fixture).
    ExchangeRate::create([
        'rate' => '3.00',
        'source' => 'manual',
        'registered_by' => $cashier->id,
        'effective_at' => now()->subMinute(),
    ]);

    // Producto con precio en Bs: 1,000 kg = Bs 10,00 exactos.
    $productVes = Product::create([
        'name' => 'Corte en bolívares',
        'plu_code' => '00302',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    ProductPrice::create([
        'product_id' => $productVes->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '10.0000',
        'currency' => 'VES',
    ]);

    $batch = Batch::create([
        'code' => 'L-9002',
        'product_id' => $productVes->id,
        'source_type' => 'purchase_line',
        'source_id' => 9002,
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
        'user_id' => $cashier->id,
        'reference_type' => 'purchase',
        'reference_id' => 9002,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18777888',
        'name' => 'Cliente del Centavo',
        'credit_authorized' => true,
        'credit_term_days' => 15,
    ]);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $productVes->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '5.00']],
    ], $cashier->id)->sale;

    $paymentsUsd = $sale->payments->reduce(
        fn (Money $carry, $payment): Money => $carry->add(Money::fromString((string) $payment->equivalent_usd)),
        Money::zero(),
    );
    $creditUsd = Money::fromString((string) $sale->credit_amount_usd);

    expect((string) $sale->total_ves)->toBe('10.00')
        ->and((string) $sale->total_usd)->toBe('3.33')
        ->and($paymentsUsd->toInternalString())->toBe('1.67')
        // El residuo del redondeo queda en una sola parte: el saldo a crédito.
        ->and($creditUsd->toInternalString())->toBe('1.66')
        ->and($paymentsUsd->add($creditUsd)->toInternalString())->toBe((string) $sale->total_usd)
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('1.66');
});

/**
 * C9: un crédito menor a la unidad monetaria más pequeña no es representable. Con tasa 3,00, total
 * Bs 10,00 y pago inicial de Bs 9,98, el cliente pagaría $ 3,33 del total de $ 3,33 y la deuda
 * quedaría en $ 0,00: se rechaza como comportamiento documentado, no como compensación de un error.
 */
it('rejects a credit remainder smaller than the smallest monetary unit as documented behaviour [C9]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    ExchangeRate::create(['rate' => '3.00', 'source' => 'manual', 'registered_by' => $cashier->id, 'effective_at' => now()->subMinute()]);
    // El producto del fixture se cotiza en Bs: 1,000 kg = Bs 10,00 exactos.
    ProductPrice::query()->where('product_id', $product->id)->update(['amount' => '10.0000', 'currency' => 'VES']);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18999050',
        'name' => 'Cliente del Céntimo Imposible',
        'credit_authorized' => true,
        'credit_term_days' => 15,
    ]);

    $thrown = null;

    try {
        app(CreateSaleAction::class)->execute([
            'cash_session_id' => $session->id,
            'customer_id' => $customer->id,
            'payment_condition' => PaymentCondition::Credit->value,
            'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '9.98']],
        ], $cashier->id);
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }

    // Una deuda de $ 0,00 no existe: esa venta se registra de contado y no se crea nada.
    expect($thrown?->getMessage())->toBe('El saldo restante a crédito convertido a USD es menor a $ 0,01; registre la venta de contado.')
        ->and(Sale::query()->count())->toBe(0);
});

/**
 * DEC-09 (A): la venta no puede fecharse en el futuro. Se toleran 5 minutos de desfase de reloj
 * para no rechazar un POS cuyo reloj va ligeramente adelantado.
 */
it('rejects a sold_at in the future beyond the clock tolerance and accepts one inside it [C5][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $cashSale = fn (string $soldAt): array => [
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999001',
            'name' => 'Cliente Hora Manipulada',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => $soldAt,
    ];

    // Una hora en el futuro: se rechaza sin crear la venta ni mover el kardex.
    $thrown = null;

    try {
        app(CreateSaleAction::class)->execute($cashSale(now()->addHour()->toIso8601String()), $cashier->id);
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe('La fecha de la venta no puede ser futura. Verifique la fecha y la hora del equipo y vuelva a intentarlo.')
        ->and(Sale::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->where('type', MovementType::SaleOut->value)->count())->toBe(0);

    // Dos minutos en el futuro: dentro de la tolerancia de reloj, la venta se registra.
    $insideTolerance = app(CreateSaleAction::class)->execute(
        $cashSale(now()->addMinutes(2)->toIso8601String()),
        $cashier->id,
    )->sale;

    expect($insideTolerance->id)->not->toBeNull()
        ->and((string) $insideTolerance->total_ves)->toBe('2000.00');
});

/**
 * DEC-09 (enmendada el 2026-12-04): la cota inferior de `sold_at` deja de ser el último cierre de
 * caja —dependía del turno de otro cajero y rompía la sincronización de una venta hecha sin
 * conexión— y pasa a ser una antigüedad máxima de 7 días, que cubre el mismo riesgo de reloj
 * desfasado sin depender del cierre de otra caja.
 */
it('rejects a sold_at older than 7 days and accepts one 6 days old [C5][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $cashSale = fn (string $soldAt): array => [
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999002',
            'name' => 'Cliente Fecha Anterior',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => $soldAt,
    ];

    // 8 días atrás: fuera de la ventana, se rechaza sin crear la venta ni mover el kardex.
    expect(fn () => app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDays(8)->toIso8601String()),
        $cashier->id,
    ))->toThrow(InvalidArgumentException::class, 'La fecha de la venta no puede tener más de 7 días de antigüedad');

    expect(Sale::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->where('type', MovementType::SaleOut->value)->count())->toBe(0);

    // 6 días atrás: dentro de la ventana, la venta se registra con normalidad.
    $sale = app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDays(6)->toIso8601String()),
        $cashier->id,
    )->sale;

    expect($sale->id)->not->toBeNull()
        ->and((string) $sale->total_ves)->toBe('2000.00');
});

/**
 * BR-26: una venta hecha sin conexión el sábado y sincronizada el lunes es legítima, aunque su
 * fecha sea anterior al último cierre de caja; por eso DEC-09 (enmendada) no depende de ese cierre
 * y sólo exige que la fecha caiga dentro de los 7 días.
 */
it('accepts an offline sync sale dated before the last cash session close when it is within 7 days [BR-26][C5][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Caso de sincronización offline (sábado -> lunes): el sábado se cierra la caja y el lunes se
    // abre una nueva sesión para registrar la venta que quedó pendiente sin conexión.
    $closed = app(CloseCashSessionAction::class)->execute($session, $cashier->id, []);
    $monday = app(OpenCashSessionAction::class)->execute($cashier->id);

    // Venta del sábado: anterior al último cierre de caja, pero dentro de la ventana de 7 días.
    $soldAt = $closed->closed_at->subDays(2);

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $monday->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999004',
            'name' => 'Cliente Sincronizacion Offline',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'created_offline' => true,
        'sold_at' => $soldAt->toIso8601String(),
    ], $cashier->id)->sale;

    expect($sale->sold_at->utc()->lessThan($closed->closed_at))->toBeTrue()
        ->and($sale->sold_at->utc()->toIso8601String())->toBe($soldAt->toIso8601String())
        ->and((string) $sale->total_ves)->toBe('2000.00');
});

it('keeps deriving credit_due_at from a valid sold_at inside the allowed window [C5][BR-32]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-18999003',
        'name' => 'Cliente Fecha Válida',
        'credit_authorized' => true,
        'credit_term_days' => 15,
    ]);

    // Venta de ayer a las 03:00 UTC (23:00 del día anterior en Caracas) con plazo de 15 días.
    $soldAt = CarbonImmutable::now()->subDay()->startOfDay()->addHours(3);
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
        'sold_at' => $soldAt->toIso8601String(),
    ], $cashier->id)->sale;

    $expectedDue = $soldAt->setTimezone(DisplayTimezone::CARACAS)->addDays(15)->toDateString();

    expect($sale->sold_at->utc()->toIso8601String())->toBe($soldAt->toIso8601String())
        ->and($sale->credit_due_at?->toDateString())->toBe($expectedDue);
});

/**
 * DEC-08 (A): el correlativo se serializa con pg_advisory_xact_lock por recurso, no con LOCK TABLE.
 * Una prueba de concurrencia real corresponde a 5b.13 (tests/Concurrency); aquí se verifica el
 * contrato observable: códigos únicos y consecutivos, y ninguna sentencia LOCK TABLE en la ruta.
 */
it('serializes the sale code correlative with an advisory lock instead of LOCK TABLE [C11][DEC-08]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = (string) $query->sql;
    });

    foreach ([1, 2, 3] as $i) {
        app(CreateSaleAction::class)->execute([
            'cash_session_id' => $session->id,
            'customer' => [
                'type' => CustomerType::FinalConsumer->value,
                'document_id' => "V-1899910{$i}",
                'name' => "Cliente Correlativo {$i}",
            ],
            'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        ], $cashier->id);
    }

    $codes = Sale::query()->orderBy('id')->pluck('code')->all();
    $numbers = array_map(fn (string $code): int => (int) substr($code, 2), $codes);

    // El código se deriva de max(id) + 1, así que la secuencia de PostgreSQL puede adelantarse entre
    // pruebas: el invariante verificable es que ningún correlativo se repite y que solo avanza.
    expect($codes)->toHaveCount(3)
        ->and(array_unique($codes))->toHaveCount(3)
        ->and($numbers[1])->toBeGreaterThan($numbers[0])
        ->and($numbers[2])->toBeGreaterThan($numbers[1])
        ->and(collect($statements)->contains(
            fn (string $sql): bool => str_contains(strtoupper($sql), 'LOCK TABLE')
        ))->toBeFalse()
        ->and(collect($statements)->contains(
            fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')
        ))->toBeTrue();
});

/**
 * DEC-12 (A): la ventana de sanidad de `sold_at` no es una constante en el código; es
 * configuración por instalación (C6) con los valores de DEC-09 como valor por defecto: 7 días de
 * antigüedad máxima y 5 minutos de tolerancia de reloj.
 */
it('reads the sold_at window from configuration with 7 days and 5 minutes as defaults [C5][C6][DEC-09]', function () {
    $company = app(CompanySettings::class);

    expect($company->soldAtMaxAgeDays())->toBe(7)
        ->and($company->soldAtClockToleranceMinutes())->toBe(5);
});

/**
 * DEC-12: con la antigüedad máxima configurada en 2 días, una venta de hace 3 días se rechaza y una
 * de hace 1 día se registra. El mensaje nombra el límite configurado, no una constante.
 */
it('rejects a sold_at older than the configured maximum age and accepts one inside it [C5][C6][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    app(UpdateSettingsAction::class)->execute([CompanySettings::SOLD_AT_MAX_AGE_DAYS => '2'], null);

    $cashSale = fn (string $soldAt): array => [
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999005',
            'name' => 'Cliente Antiguedad Configurada',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => $soldAt,
    ];

    // 3 días atrás: fuera de la ventana configurada de 2 días; no se crea la venta ni se mueve el kardex.
    expect(fn () => app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDays(3)->toIso8601String()),
        $cashier->id,
    ))->toThrow(InvalidArgumentException::class, 'La fecha de la venta no puede tener más de 2 días de antigüedad');

    expect(Sale::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->where('type', MovementType::SaleOut->value)->count())->toBe(0);

    // 1 día atrás: dentro de la ventana configurada, la venta se registra con normalidad.
    $sale = app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDay()->toIso8601String()),
        $cashier->id,
    )->sale;

    expect($sale->id)->not->toBeNull()
        ->and((string) $sale->total_ves)->toBe('2000.00');
});

/**
 * DEC-12: con la tolerancia de reloj configurada en 0 minutos no se admite ningún adelanto, ni
 * siquiera de un minuto, y la venta no se crea.
 */
it('rejects a sold_at one minute in the future when the clock tolerance is configured to zero [C5][C6][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    app(UpdateSettingsAction::class)->execute([CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES => '0'], null);

    $cashSale = fn (string $soldAt): array => [
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999006',
            'name' => 'Cliente Tolerancia Cero',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => $soldAt,
    ];

    expect(fn () => app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->addMinute()->toIso8601String()),
        $cashier->id,
    ))->toThrow(InvalidArgumentException::class, 'La fecha de la venta no puede ser futura. Verifique la fecha y la hora del equipo y vuelva a intentarlo.');

    expect(Sale::query()->count())->toBe(0);

    // Un minuto en el pasado sigue siendo válido: la tolerancia sólo acota el futuro.
    $sale = app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subMinute()->toIso8601String()),
        $cashier->id,
    )->sale;

    expect($sale->id)->not->toBeNull();
});

/**
 * DEC-12: una fila escrita fuera de UpdateSettingsAction (edición directa en la base) no debe
 * romper la venta; el sistema cae al valor por defecto de cada umbral, como el resto de la
 * configuración de empresa (CompanySettings::boundedInt).
 */
it('falls back to the default sold_at window when the stored configuration is invalid [C5][C6][DEC-09]', function () {
    $cashier = makeCreditCashier();
    [$product, $session] = setupCreditSaleFixture($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    Setting::where('key', CompanySettings::SOLD_AT_MAX_AGE_DAYS)->update(['value' => 'siete']);
    Setting::where('key', CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES)->update(['value' => '-5']);
    app()->forgetInstance(CompanySettings::class);

    $cashSale = fn (string $soldAt): array => [
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-18999007',
            'name' => 'Cliente Configuracion Invalida',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'sold_at' => $soldAt,
    ];

    // 3 días atrás: dentro del valor por defecto de 7 días, la venta se registra sin error.
    $sale = app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDays(3)->toIso8601String()),
        $cashier->id,
    )->sale;

    expect($sale->id)->not->toBeNull();

    // 8 días atrás: fuera del valor por defecto, se rechaza con el mensaje de 7 días, no con un error 500.
    expect(fn () => app(CreateSaleAction::class)->execute(
        $cashSale(CarbonImmutable::now('UTC')->subDays(8)->toIso8601String()),
        $cashier->id,
    ))->toThrow(InvalidArgumentException::class, 'La fecha de la venta no puede tener más de 7 días de antigüedad');
});
