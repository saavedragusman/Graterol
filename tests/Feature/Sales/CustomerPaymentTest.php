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
use App\Domain\Sales\Actions\RegisterCustomerPaymentAction;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Actions\VoidCustomerPaymentAction;
use App\Domain\Sales\Actions\VoidSaleAction;
use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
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

function setupReceivablesFixture(User $admin): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
    ]);

    $product = Product::create([
        'name' => 'Lomito de res',
        'plu_code' => '00401',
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
        'code' => 'L-9501',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 9501,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '600.00',
        'currency' => 'USD',
        'received_at' => CarbonImmutable::parse('2026-10-30 12:00:00', 'UTC'),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '100.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '600.00',
        'user_id' => $admin->id,
        'reference_type' => 'purchase',
        'reference_id' => 9501,
        'reason' => 'Stock inicial',
        'occurred_at' => CarbonImmutable::parse('2026-10-30 12:00:00', 'UTC'),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($admin->id);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-31555666-7',
        'name' => 'Carnes Los Andes, C.A.',
        'credit_authorized' => true,
        'credit_limit_usd' => '500.00',
        'credit_term_days' => 15,
    ]);

    return [$product, $session, $customer];
}

it('converts VES customer payments to USD using the BCV rate of the payment date and keeps them out of POS cash closing [BR-30][BR-34]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // Venta a crédito el 1-nov por $50.00 (tasa 200.00).
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T15:00:00Z',
    ], $admin->id)->sale;

    // Tasa sube a 250.00 el 10-nov.
    ExchangeRate::create([
        'rate' => '250.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'),
    ]);

    $pagoMovil = PaymentMethod::where('code', 'pago_movil')->firstOrFail();

    // Abono en Bs el 10-nov: Bs 5.000,00 / 250,00 = $20.00 USD.
    $payment = app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $pagoMovil->id,
        'amount' => '5000.00',
        'reference' => 'PM-889900',
        'paid_at' => '2026-11-10T16:00:00Z',
    ], $admin->id);

    expect((string) $payment->exchange_rate)->toBe('250.00')
        ->and((string) $payment->amount_usd)->toBe('20.00')
        ->and((string) $payment->amount_ves)->toBe('5000.00')
        ->and($payment->allocations)->toHaveCount(1)
        ->and((string) $payment->allocations->first()->sale_id)->toBe((string) $sale->id)
        ->and(app(CustomerReceivablesQuery::class)->balanceForCustomer($customer->id)->toInternalString())->toBe('30.00');

    // BR-34 (DEC-02): el abono de oficina NO altera el esperado de la sesión de caja POS.
    $expectedRows = collect(app(CashSessionExpectedCalculator::class)->calculate($session))
        ->keyBy('payment_method_id');
    expect($expectedRows[$pagoMovil->id]['payments_in'])->toBe('0.00')
        ->and($expectedRows[$pagoMovil->id]['expected_amount'])->toBe('0.00');
});

it('applies partial payments FIFO to oldest credit sale or to a chosen sale without exceeding balance [BR-31][C9]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    $saleOld = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T14:00:00Z',
    ], $admin->id)->sale; // $30.00

    $saleNew = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '4.000']],
        'payments' => [],
        'sold_at' => '2026-11-05T14:00:00Z',
    ], $admin->id)->sale; // $40.00

    $zelle = PaymentMethod::where('code', 'zelle')->firstOrFail();

    // 1) Abono FIFO de $45.00: salda los $30.00 de la más antigua y abona $15.00 a la nueva.
    $p1 = app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $zelle->id,
        'amount' => '45.00',
        'reference' => 'Z-1001',
        'paid_at' => '2026-11-06T14:00:00Z',
    ], $admin->id);

    $allocs = $p1->allocations->keyBy('sale_id');
    expect((string) $allocs[$saleOld->id]->amount_usd)->toBe('30.00')
        ->and((string) $allocs[$saleNew->id]->amount_usd)->toBe('15.00');

    $query = app(CustomerReceivablesQuery::class);
    expect($query->pendingForSale($saleOld)->toInternalString())->toBe('0.00')
        ->and($query->pendingForSale($saleNew)->toInternalString())->toBe('25.00');

    // 2) Venta 3 por $20.00; elegimos aplicar $10.00 específicamente a la venta 3.
    $saleThree = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => '2026-11-07T14:00:00Z',
    ], $admin->id)->sale;

    app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $zelle->id,
        'amount' => '10.00',
        'reference' => 'Z-1002',
        'target_sale_id' => $saleThree->id,
        'paid_at' => '2026-11-08T14:00:00Z',
    ], $admin->id);

    expect($query->pendingForSale($saleNew)->toInternalString())->toBe('25.00')
        ->and($query->pendingForSale($saleThree)->toInternalString())->toBe('10.00')
        ->and($query->balanceForCustomer($customer->id)->toInternalString())->toBe('35.00');

    // 3) Rechaza abono que supera el saldo pendiente del cliente ($35.01 > $35.00).
    expect(fn () => app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $zelle->id,
        'amount' => '35.01',
        'reference' => 'Z-1003',
    ], $admin->id))->toThrow(InvalidArgumentException::class, 'saldo pendiente');
});

it('voids a customer payment with audit log and guards void/return on credit sales [C12][C15][DEC-04]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '4.000']],
        'payments' => [],
    ], $admin->id)->sale; // $40.00

    $zelle = PaymentMethod::where('code', 'zelle')->firstOrFail();
    $payment = app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $zelle->id,
        'amount' => '25.00',
        'reference' => 'Z-2001',
    ], $admin->id);

    // DEC-04 (A): no se puede anular venta a crédito mientras tenga abonos activos.
    expect(fn () => app(VoidSaleAction::class)->execute($sale, $admin->id, 'Intento inválido'))
        ->toThrow(RuntimeException::class, 'abonos');

    // DEC-04 (A): devolución sobre venta a crédito rebaja saldo pendiente ($40 - $25 = $15; devolver $20 supera saldo -> rechaza).
    $line = $sale->lines->firstOrFail();
    expect(fn () => app(ReturnSaleAction::class)->execute($sale, [[
        'sale_line_id' => $line->id,
        'quantity' => '2.000',
        'restock' => true,
    ]], $admin->id, 'Exceso sobre saldo'))
        ->toThrow(InvalidArgumentException::class, 'saldo pendiente');

    // Devolver 1.000 kg ($10.00 <= $15.00 pendiente) sí procede y deja saldo en $5.00.
    app(ReturnSaleAction::class)->execute($sale, [[
        'sale_line_id' => $line->id,
        'quantity' => '1.000',
        'restock' => true,
    ]], $admin->id, 'Devolución parcial');

    $query = app(CustomerReceivablesQuery::class);
    expect($query->pendingForSale($sale)->toInternalString())->toBe('5.00');

    // Anular el abono libera los $25.00 (saldo vuelve a $30.00) y deja auditoría C15 (soporta motivos > 255 caracteres).
    $longReason = str_repeat('Zelle rechazado por banco receptor. ', 10);
    $voided = app(VoidCustomerPaymentAction::class)->execute($payment, $admin->id, $longReason);
    expect($voided->status)->toBe(CustomerPaymentStatus::Voided)
        ->and($query->pendingForSale($sale)->toInternalString())->toBe('30.00')
        ->and(AuditLog::where('auditable_type', 'customer_payment')
            ->where('auditable_id', $payment->id)
            ->where('action', 'voided')
            ->exists())->toBeTrue();
});

it('handles 100% return on multi-line credit sales when per-line USD rounding exceeds document credit_amount_usd by 1 cent [C9][DEC-04]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    ExchangeRate::create([
        'rate' => '36.55',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subMinute(),
    ]);

    // 3 líneas de 0.110 kg a $10.00 * 36.55 = Bs 40.21 -> total Bs 120.63 -> $3.30, pero 0.110 kg * 3 = Bs 40.21 ($1.10 c/u).
    // Con 0.109 kg: 0.109 * 10 * 36.55 = 39.8395 -> Bs 39.84 ($1.09 c/u = $3.27) vs 3 * 39.84 = Bs 119.52 / 36.55 = $3.27.
    // Con Bs 40.10: precio = 1.0971 -> usemos 3 productos con precio 1.0971 USD (Bs 40.10) para reproducir 3.30 vs 3.29.
    $pList = [];
    foreach (['A', 'B', 'C'] as $suffix) {
        $p = Product::create([
            'name' => "Corte {$suffix}",
            'product_type' => ProductType::Derived,
            'unit' => Unit::Kilogram,
            'product_category' => ProductCategory::NaturalMeat,
            'tax_rate' => '0.00',
            'is_tax_exempt' => true,
            'active' => true,
        ]);
        ProductPrice::create([
            'product_id' => $p->id,
            'price_list' => PriceList::Detail->value,
            'amount' => '1.0971',
            'currency' => 'USD',
        ]);
        $b = Batch::create([
            'code' => "L-96{$suffix}",
            'product_id' => $p->id,
            'source_type' => 'purchase_line',
            'source_id' => 9600 + count($pList),
            'unit' => 'kg',
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'currency' => 'USD',
            'received_at' => now()->subHour(),
        ]);
        InventoryMovement::create([
            'batch_id' => $b->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'user_id' => $admin->id,
            'reference_type' => 'purchase',
            'reference_id' => 9600,
            'reason' => 'Stock',
            'occurred_at' => now()->subHour(),
        ]);
        $pList[] = $p;
    }

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => array_map(fn (Product $p): array => ['product_id' => $p->id, 'quantity' => '1.000'], $pList),
        'payments' => [],
    ], $admin->id)->sale;

    expect((string) $sale->credit_amount_usd)->toBe('3.29');

    $returnLines = $sale->lines->map(fn ($line): array => [
        'sale_line_id' => $line->id,
        'quantity' => '1.000',
        'restock' => true,
    ])->all();

    $return = app(ReturnSaleAction::class)->execute($sale, $returnLines, $admin->id, 'Devolución total');

    expect((string) $return->total_usd)->toBe('3.29')
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('0.00');
});

it('builds customer statement and aging report across the 4 exact overdue buckets in Caracas timezone [BR-35][C9][C13]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // Plazo del cliente = 15 días. Evaluamos al 2026-12-20 (Caracas).
    $asOf = CarbonImmutable::parse('2026-12-20 14:00:00', 'America/Caracas');

    // Venta 1: vendida 2026-11-01 -> vence 2026-11-16 -> 34 días vencida (> 30) -> $10.00
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'America/Caracas')->utc()->toIso8601String(),
    ], $admin->id);

    // Venta 2: vendida 2026-11-15 -> vence 2026-11-30 -> 20 días vencida (16-30) -> $20.00
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::parse('2026-11-15 12:00:00', 'America/Caracas')->utc()->toIso8601String(),
    ], $admin->id);

    // Venta 3: vendida 2026-11-25 -> vence 2026-12-10 -> 10 días vencida (1-15) -> $30.00
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::parse('2026-11-25 12:00:00', 'America/Caracas')->utc()->toIso8601String(),
    ], $admin->id);

    // Venta 4: vendida 2026-12-10 -> vence 2026-12-25 -> al día -> $40.00
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '4.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::parse('2026-12-10 12:00:00', 'America/Caracas')->utc()->toIso8601String(),
    ], $admin->id);

    $query = app(CustomerReceivablesQuery::class);
    $report = $query->agingReport($asOf);

    expect($report['rows'])->toHaveCount(1)
        ->and($report['rows'][0]['current_usd'])->toBe('40.00')
        ->and($report['rows'][0]['days_1_15_usd'])->toBe('30.00')
        ->and($report['rows'][0]['days_16_30_usd'])->toBe('20.00')
        ->and($report['rows'][0]['days_over_30_usd'])->toBe('10.00')
        ->and($report['rows'][0]['overdue_usd'])->toBe('60.00')
        ->and($report['rows'][0]['total_usd'])->toBe('100.00')
        ->and($report['totals']['total_usd'])->toBe('100.00');

    $statement = $query->statementForCustomer($customer->id, $asOf);
    expect($statement['balance_usd'])->toBe('100.00')
        ->and($statement['overdue_usd'])->toBe('60.00')
        ->and($statement['available_usd'])->toBe('400.00')
        ->and($statement['entries'])->toHaveCount(4);
});
