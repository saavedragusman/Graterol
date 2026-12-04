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
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleReturn;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomerStatement;
use App\Models\User;
use App\Support\DisplayTimezone;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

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

    // Venta a crédito el 1-nov por $50.00 (tasa 200.00). DEC-09 (enmendada) limita `sold_at` a 7
    // días de antigüedad, así que el reloj de la prueba se mueve al momento de la venta.
    $this->travelTo(CarbonImmutable::parse('2026-11-01T15:00:00Z'));

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T15:00:00Z',
    ], $admin->id)->sale;

    $this->travelBack();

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

    // DEC-09 (enmendada): cada venta se fecha dentro de los 7 días previos al reloj del servidor,
    // así que el reloj de la prueba se mueve al día de cada venta.
    $this->travelTo(CarbonImmutable::parse('2026-11-01T14:00:00Z'));
    $saleOld = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T14:00:00Z',
    ], $admin->id)->sale; // $30.00

    $this->travelTo(CarbonImmutable::parse('2026-11-05T14:00:00Z'));
    $saleNew = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '4.000']],
        'payments' => [],
        'sold_at' => '2026-11-05T14:00:00Z',
    ], $admin->id)->sale; // $40.00

    $this->travelBack();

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
    $this->travelTo(CarbonImmutable::parse('2026-11-07T14:00:00Z'));
    $saleThree = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => '2026-11-07T14:00:00Z',
    ], $admin->id)->sale;
    $this->travelBack();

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

it('rounds returned USD once over the return total so a full return of a credit sale with IVA leaves no phantom cent [BR-31][C9]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // Tasa del día 233,50 Bs/USD (la más reciente manda sobre la del fixture).
    ExchangeRate::create([
        'rate' => '233.50',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subMinute(),
    ]);

    // Dos líneas gravadas: 0,100 kg * $0,1426 * 233,50 = Bs 3,33 exactos por línea (base Bs 6,66 + IVA Bs 1,07).
    $makeTaxableProduct = function (string $suffix, int $refId) use ($admin): Product {
        $p = Product::create([
            'name' => "Corte gravado {$suffix}",
            'product_type' => ProductType::Derived,
            'unit' => Unit::Kilogram,
            'product_category' => ProductCategory::NaturalMeat,
            'tax_rate' => '16.00',
            'is_tax_exempt' => false,
            'active' => true,
        ]);
        ProductPrice::create([
            'product_id' => $p->id,
            'price_list' => PriceList::Detail->value,
            'amount' => '0.1426',
            'currency' => 'USD',
        ]);
        $batch = Batch::create([
            'code' => "L-97{$suffix}",
            'product_id' => $p->id,
            'source_type' => 'purchase_line',
            'source_id' => $refId,
            'unit' => 'kg',
            'unit_cost' => '0.1000',
            'total_cost' => '1.00',
            'currency' => 'USD',
            'received_at' => now()->subHour(),
        ]);
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '0.1000',
            'total_cost' => '1.00',
            'user_id' => $admin->id,
            'reference_type' => 'purchase',
            'reference_id' => $refId,
            'reason' => 'Stock',
            'occurred_at' => now()->subHour(),
        ]);

        return $p;
    };

    $lines = [
        ['product_id' => $makeTaxableProduct('A', 9701)->id, 'quantity' => '0.100'],
        ['product_id' => $makeTaxableProduct('B', 9702)->id, 'quantity' => '0.100'],
    ];

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => $lines,
        'payments' => [],
    ], $admin->id)->sale;

    // Bs 7,73 con IVA -> $0,03. Antes, el IVA (> 0) impedía la reconciliación y quedaba un céntimo fantasma.
    expect((string) $sale->total_ves)->toBe('7.73')
        ->and((string) $sale->tax_total_ves)->toBe('1.07')
        ->and((string) $sale->credit_amount_usd)->toBe('0.03');

    $return = app(ReturnSaleAction::class)->execute(
        $sale,
        $sale->lines->map(fn ($line): array => [
            'sale_line_id' => $line->id,
            'quantity' => '0.100',
            'restock' => true,
        ])->all(),
        $admin->id,
        'Devolución total de la venta gravada',
    );

    // DEC-10: el reintegro incluye el IVA de las líneas, así que la devolución total iguala los Bs 7,73
    // facturados (base Bs 6,66 + IVA Bs 1,07) y no solo la base.
    expect((string) $return->total_ves)->toBe('7.73')
        ->and((string) $return->total_usd)->toBe((string) $sale->credit_amount_usd)
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('0.00');
});

it('returns four sub-cent USD lines in full without throwing and leaves pendingForSale in 0.00 [BR-31][C9]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // Tasa 100,00 Bs/USD: cada línea de Bs 0,50 es exactamente medio céntimo de dólar.
    ExchangeRate::create([
        'rate' => '100.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subMinute(),
    ]);

    $makeExemptProduct = function (string $suffix, int $refId) use ($admin): Product {
        $p = Product::create([
            'name' => "Corte exento {$suffix}",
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
            'amount' => '0.0050',
            'currency' => 'USD',
        ]);
        $batch = Batch::create([
            'code' => "L-98{$suffix}",
            'product_id' => $p->id,
            'source_type' => 'purchase_line',
            'source_id' => $refId,
            'unit' => 'kg',
            'unit_cost' => '0.0050',
            'total_cost' => '0.05',
            'currency' => 'USD',
            'received_at' => now()->subHour(),
        ]);
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '0.0050',
            'total_cost' => '0.05',
            'user_id' => $admin->id,
            'reference_type' => 'purchase',
            'reference_id' => $refId,
            'reason' => 'Stock',
            'occurred_at' => now()->subHour(),
        ]);

        return $p;
    };

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [
            ['product_id' => $makeExemptProduct('A', 9801)->id, 'quantity' => '1.000'],
            ['product_id' => $makeExemptProduct('B', 9802)->id, 'quantity' => '1.000'],
            ['product_id' => $makeExemptProduct('C', 9803)->id, 'quantity' => '1.000'],
            ['product_id' => $makeExemptProduct('D', 9804)->id, 'quantity' => '1.000'],
        ],
        'payments' => [],
    ], $admin->id)->sale;

    // 4 * Bs 0,50 = Bs 2,00 -> $0,02. Antes, cada línea se redondeaba a $0,01 (Σ $0,04) y la devolución total lanzaba.
    expect((string) $sale->total_ves)->toBe('2.00')
        ->and((string) $sale->credit_amount_usd)->toBe('0.02');

    $return = app(ReturnSaleAction::class)->execute(
        $sale,
        $sale->lines->map(fn ($line): array => [
            'sale_line_id' => $line->id,
            'quantity' => '1.000',
            'restock' => true,
        ])->all(),
        $admin->id,
        'Devolución total en líneas de medio céntimo',
    );

    expect((string) $return->total_ves)->toBe('2.00')
        ->and((string) $return->total_usd)->toBe((string) $sale->credit_amount_usd)
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('0.00');
});

it('refunds base plus line IVA on a full return so the credit sale with tax closes at zero [BR-31][BR-24][C9]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [, $session, $customer] = setupReceivablesFixture($admin);

    // Tasa 200,00 Bs/USD: cada línea de 1,000 kg a $1,0000 deja base Bs 200,00.
    // Base Bs 400,00 + IVA 16 % Bs 64,00 = Bs 464,00 ($ 2,32 financiados).
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subMinute(),
    ]);

    $makeTaxableProduct = function (string $suffix, int $refId, string $price) use ($admin): Product {
        $p = Product::create([
            'name' => "Corte gravado devolución {$suffix}",
            'product_type' => ProductType::Derived,
            'unit' => Unit::Kilogram,
            'product_category' => ProductCategory::NaturalMeat,
            'tax_rate' => '16.00',
            'is_tax_exempt' => false,
            'active' => true,
        ]);
        ProductPrice::create([
            'product_id' => $p->id,
            'price_list' => PriceList::Detail->value,
            'amount' => $price,
            'currency' => 'USD',
        ]);
        $batch = Batch::create([
            'code' => "L-99{$suffix}",
            'product_id' => $p->id,
            'source_type' => 'purchase_line',
            'source_id' => $refId,
            'unit' => 'kg',
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'currency' => 'USD',
            'received_at' => now()->subHour(),
        ]);
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'user_id' => $admin->id,
            'reference_type' => 'purchase',
            'reference_id' => $refId,
            'reason' => 'Stock',
            'occurred_at' => now()->subHour(),
        ]);

        return $p;
    };

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [
            ['product_id' => $makeTaxableProduct('A', 9901, '1.0000')->id, 'quantity' => '1.000'],
            ['product_id' => $makeTaxableProduct('B', 9902, '1.0000')->id, 'quantity' => '1.000'],
        ],
        'payments' => [],
    ], $admin->id)->sale;

    expect((string) $sale->total_ves)->toBe('464.00')
        ->and((string) $sale->tax_total_ves)->toBe('64.00')
        ->and((string) $sale->credit_amount_usd)->toBe('2.32');

    $return = app(ReturnSaleAction::class)->execute(
        $sale,
        $sale->lines()->get()->map(fn ($line): array => [
            'sale_line_id' => $line->id,
            'quantity' => '1.000',
            'restock' => true,
        ])->all(),
        $admin->id,
        'Devolución total de la venta gravada a crédito',
    );

    // DEC-10: el reintegro es base + IVA de la línea, así que la devolución total iguala el total facturado
    // (Bs 464,00 = 2 × Bs 232,00) y la deuda a crédito queda exactamente en cero.
    expect((string) $return->total_ves)->toBe('464.00')
        ->and((string) $return->total_ves)->toBe((string) $sale->total_ves)
        ->and($return->lines->map(fn ($line): string => (string) $line->amount_ves)->all())->toBe(['232.00', '232.00'])
        ->and((string) $return->total_usd)->toBe((string) $sale->credit_amount_usd)
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('0.00');
});

it('refunds base plus the proportional IVA of the returned quantity on a partial return [BR-31][BR-24][C9]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [, $session, $customer] = setupReceivablesFixture($admin);

    // Tasa 200,00 Bs/USD con precio $0,5000/kg (Bs 100,00 por kg).
    // Línea A: 2,000 kg -> base Bs 200,00 (IVA Bs 32,00). Línea B: 1,000 kg -> base Bs 100,00 (IVA Bs 16,00).
    // Base Bs 300,00 + IVA 16 % Bs 48,00 = Bs 348,00 ($ 1,74 financiados).
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subMinute(),
    ]);

    $makeTaxableProduct = function (string $suffix, int $refId) use ($admin): Product {
        $p = Product::create([
            'name' => "Corte gravado parcial {$suffix}",
            'product_type' => ProductType::Derived,
            'unit' => Unit::Kilogram,
            'product_category' => ProductCategory::NaturalMeat,
            'tax_rate' => '16.00',
            'is_tax_exempt' => false,
            'active' => true,
        ]);
        ProductPrice::create([
            'product_id' => $p->id,
            'price_list' => PriceList::Detail->value,
            'amount' => '0.5000',
            'currency' => 'USD',
        ]);
        $batch = Batch::create([
            'code' => "L-99{$suffix}",
            'product_id' => $p->id,
            'source_type' => 'purchase_line',
            'source_id' => $refId,
            'unit' => 'kg',
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'currency' => 'USD',
            'received_at' => now()->subHour(),
        ]);
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => '10.000',
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => '0.5000',
            'total_cost' => '5.00',
            'user_id' => $admin->id,
            'reference_type' => 'purchase',
            'reference_id' => $refId,
            'reason' => 'Stock',
            'occurred_at' => now()->subHour(),
        ]);

        return $p;
    };

    $productA = $makeTaxableProduct('C', 9951);
    $productB = $makeTaxableProduct('D', 9952);

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [
            ['product_id' => $productA->id, 'quantity' => '2.000'],
            ['product_id' => $productB->id, 'quantity' => '1.000'],
        ],
        'payments' => [],
    ], $admin->id)->sale;

    expect((string) $sale->total_ves)->toBe('348.00')
        ->and((string) $sale->tax_total_ves)->toBe('48.00')
        ->and((string) $sale->credit_amount_usd)->toBe('1.74');

    $lineA = $sale->lines()->where('product_id', $productA->id)->firstOrFail();

    // Se devuelve la mitad de la línea A: base Bs 100,00 + IVA proporcional de la cantidad devuelta
    // (Bs 32,00 × 1,000/2,000 = Bs 16,00) = Bs 116,00. Nunca el IVA completo de la línea (Bs 132,00).
    $return = app(ReturnSaleAction::class)->execute(
        $sale,
        [['sale_line_id' => $lineA->id, 'quantity' => '1.000', 'restock' => true]],
        $admin->id,
        'Devolución parcial con IVA',
    );

    expect((string) $return->total_ves)->toBe('116.00')
        ->and((string) $return->lines->first()->amount_ves)->toBe('116.00')
        ->and((string) $return->total_usd)->toBe('0.58')
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('1.16');
});

it('builds customer statement and aging report across the 4 exact overdue buckets in Caracas timezone [BR-35][C9][C13]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    // DEC-09 (enmendada): `sold_at` sólo se acepta dentro de los 7 días previos al reloj del
    // servidor, así que el reloj de la prueba se mueve al día de cada venta y al final se evalúa al
    // corte. Por eso esta prueba necesita `travelTo`.
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // Plazo del cliente = 15 días. Evaluamos al 2026-12-20 (Caracas).
    $asOf = CarbonImmutable::parse('2026-12-20 14:00:00', 'America/Caracas');

    // Venta 1: vendida 2026-11-01 -> vence 2026-11-16 -> 34 días vencida (> 30) -> $10.00
    $sale1At = CarbonImmutable::parse('2026-11-01 12:00:00', 'America/Caracas')->utc();
    $this->travelTo($sale1At);
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
        'payments' => [],
        'sold_at' => $sale1At->toIso8601String(),
    ], $admin->id);

    // Venta 2: vendida 2026-11-15 -> vence 2026-11-30 -> 20 días vencida (16-30) -> $20.00
    $sale2At = CarbonImmutable::parse('2026-11-15 12:00:00', 'America/Caracas')->utc();
    $this->travelTo($sale2At);
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [],
        'sold_at' => $sale2At->toIso8601String(),
    ], $admin->id);

    // Venta 3: vendida 2026-11-25 -> vence 2026-12-10 -> 10 días vencida (1-15) -> $30.00
    $sale3At = CarbonImmutable::parse('2026-11-25 12:00:00', 'America/Caracas')->utc();
    $this->travelTo($sale3At);
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [],
        'sold_at' => $sale3At->toIso8601String(),
    ], $admin->id);

    // Venta 4: vendida 2026-12-10 -> vence 2026-12-25 -> al día -> $40.00
    $sale4At = CarbonImmutable::parse('2026-12-10 12:00:00', 'America/Caracas')->utc();
    $this->travelTo($sale4At);
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '4.000']],
        'payments' => [],
        'sold_at' => $sale4At->toIso8601String(),
    ], $admin->id);

    $this->travelTo($asOf);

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

it('rejects a customer payment when no BCV rate exists for the payment date instead of using a later rate [BR-30][C13]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // La única tasa registrada es del 1-nov-2026 12:00 UTC. DEC-09 (enmendada) limita `sold_at` a 7
    // días de antigüedad, así que el reloj de la prueba se mueve al día de la venta.
    $this->travelTo(CarbonImmutable::parse('2026-11-01T15:00:00Z'));
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T15:00:00Z',
    ], $admin->id)->sale;
    $this->travelBack();

    $pagoMovil = PaymentMethod::where('code', 'pago_movil')->firstOrFail();

    // Abono fechado el 30-oct-2026 (Caracas): no existe tasa con vigencia hasta el fin de ese día.
    $thrown = null;

    try {
        app(RegisterCustomerPaymentAction::class)->execute([
            'customer_id' => $customer->id,
            'payment_method_id' => $pagoMovil->id,
            'amount' => '5000.00',
            'reference' => 'PM-770011',
            'paid_at' => '2026-10-30T16:00:00Z',
        ], $admin->id);
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    // La tasa posterior (1-nov) NO se usa: el abono no se registra ni mueve el saldo.
    expect($thrown?->getMessage())->toBe('No hay una tasa BCV registrada para la fecha del abono (30/10/2026). El abono no se puede registrar.')
        ->and(CustomerPayment::query()->count())->toBe(0)
        ->and(app(CustomerReceivablesQuery::class)->balanceForCustomer($customer->id)->toInternalString())->toBe('50.00')
        ->and((string) $sale->exchange_rate)->toBe('200.00');
});

it('persists the UTC instant of a Caracas wall-clock payment from the Filament modal with a single timezone conversion [BR-30][C13]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // DEC-09 (enmendada): la venta se fecha el 1-nov y sólo se acepta dentro de los 7 días previos
    // al reloj del servidor, así que el reloj de la prueba se mueve al día de la venta.
    $this->travelTo(CarbonImmutable::parse('2026-11-01T15:00:00Z'));
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T15:00:00Z',
    ], $admin->id);
    $this->travelBack();

    $this->actingAs($admin);

    $pagoMovil = PaymentMethod::where('code', 'pago_movil')->firstOrFail();

    // La oficina escribe 10:30 de Caracas (UTC-4): el instante guardado es 14:30 UTC, una sola vez.
    Livewire::test(ViewCustomerStatement::class, ['record' => $customer->id])
        ->callAction('registerPayment', data: [
            'payment_method_id' => $pagoMovil->id,
            'amount' => '4000,00',
            'reference' => 'PM-770022',
            'paid_at' => '2026-11-10 10:30:00',
        ])
        ->assertHasNoActionErrors();

    $fromModal = CustomerPayment::query()->where('reference', 'PM-770022')->firstOrFail();

    expect($fromModal->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-10 14:30:00')
        ->and($fromModal->paid_at->setTimezone(DisplayTimezone::CARACAS)->format('Y-m-d H:i:s'))->toBe('2026-11-10 10:30:00');

    // El mismo contrato en la Action: una cadena sin offset es hora de pared de Caracas.
    $fromAction = app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $pagoMovil->id,
        'amount' => '2000.00',
        'reference' => 'PM-770033',
        'paid_at' => '2026-11-10 10:30:00',
    ], $admin->id);

    expect($fromAction->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-10 14:30:00');
});

/**
 * DEC-08 (A): el correlativo del abono se serializa con pg_advisory_xact_lock por recurso,
 * no con LOCK TABLE sobre customer_payments. La carrera real se cubre en 5b.13.
 */
it('serializes the customer payment code correlative with an advisory lock instead of LOCK TABLE [C11][DEC-08]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    // DEC-09 (enmendada): la venta se fecha el 1-nov y sólo se acepta dentro de los 7 días previos
    // al reloj del servidor, así que el reloj de la prueba se mueve al día de la venta.
    $this->travelTo(CarbonImmutable::parse('2026-11-01T15:00:00Z'));
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '10.000']],
        'payments' => [],
        'sold_at' => '2026-11-01T15:00:00Z',
    ], $admin->id);
    $this->travelBack();

    $zelle = PaymentMethod::where('code', 'zelle')->firstOrFail();

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = (string) $query->sql;
    });

    foreach ([1, 2] as $i) {
        app(RegisterCustomerPaymentAction::class)->execute([
            'customer_id' => $customer->id,
            'payment_method_id' => $zelle->id,
            'amount' => '10.00',
            'reference' => "Z-300{$i}",
            'paid_at' => '2026-11-02T14:00:00Z',
        ], $admin->id);
    }

    $codes = CustomerPayment::query()->orderBy('id')->pluck('code')->all();
    $numbers = array_map(fn (string $code): int => (int) substr($code, 3), $codes);

    expect($codes)->toHaveCount(2)
        ->and(array_unique($codes))->toHaveCount(2)
        ->and($numbers[1])->toBeGreaterThan($numbers[0])
        ->and(collect($statements)->contains(
            fn (string $sql): bool => str_contains(strtoupper($sql), 'LOCK TABLE')
        ))->toBeFalse()
        ->and(collect($statements)->contains(
            fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')
        ))->toBeTrue();
});

/**
 * C11 / W-5: el orden canónico Customer -> Sale se resuelve desde la fila persistida y la
 * verificación de abonos activos corre dentro de la transacción con ambos bloqueos tomados.
 */
it('takes the customer lock from the persisted sale row and rechecks active payments inside the transaction [C11]', function () {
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
        'reference' => 'Z-3101',
    ], $admin->id);

    // Instancia en memoria que no trae customer_id: el bloqueo del cliente debe salir de la fila persistida.
    $staleSale = Sale::query()->select(['id'])->whereKey($sale->id)->firstOrFail();
    expect($staleSale->customer_id)->toBeNull();

    expect(fn () => app(VoidSaleAction::class)->execute($staleSale, $admin->id, 'Intento con instancia incompleta'))
        ->toThrow(RuntimeException::class, 'abonos activos');

    expect($sale->fresh()?->status)->toBe(SaleStatus::Confirmed)
        ->and(AuditLog::where('auditable_type', 'sale')
            ->where('auditable_id', $sale->id)
            ->where('action', 'voided')
            ->exists())->toBeFalse();

    // Anulado el abono, la anulación procede también con la instancia incompleta y deja auditoría (C15).
    app(VoidCustomerPaymentAction::class)->execute($payment, $admin->id, 'Abono rechazado por el banco');

    $voided = app(VoidSaleAction::class)->execute($staleSale, $admin->id, 'Venta anulada tras liberar el abono');

    expect($voided->status)->toBe(SaleStatus::Voided)
        ->and(AuditLog::where('auditable_type', 'sale')
            ->where('auditable_id', $sale->id)
            ->where('action', 'voided')
            ->exists())->toBeTrue();
});

/**
 * DEC-11 (A): una devolución del 100 % de una venta a crédito con pago inicial reintegra el pago
 * inicial y cierra la deuda. El efectivo que se le debe al cliente por la parte ya pagada queda
 * registrado de forma inmutable en la auditoría de la devolución (C15), sin mover la caja: se
 * entrega fuera del sistema hasta que exista el flujo de egresos (decisión del humano, 2026-12-04).
 */
it('closes a fully returned credit sale with an initial payment and records the cash refund owed for the paid part [BR-31][C12][C15][DEC-11]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // 5,000 kg × $10,00 = Bs 10.000,00 ($50,00) con pago inicial de Bs 1.000,00 ($5,00):
    // el saldo financiado es $45,00 y lo facturado $50,00.
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '1000.00']],
    ], $admin->id)->sale;

    expect((string) $sale->total_ves)->toBe('10000.00')
        ->and((string) $sale->total_usd)->toBe('50.00')
        ->and((string) $sale->credit_amount_usd)->toBe('45.00')
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('45.00');

    // Devolución del 100 %: reintegra los $50,00 vendidos, no sólo los $45,00 financiados.
    $return = app(ReturnSaleAction::class)->execute(
        $sale,
        [['sale_line_id' => $sale->lines()->firstOrFail()->id, 'quantity' => '5.000', 'restock' => true]],
        $admin->id,
        'Devolución total de la venta a crédito con pago inicial',
    );

    expect((string) $return->total_ves)->toBe('10000.00')
        ->and((string) $return->total_usd)->toBe('50.00')
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('0.00');

    // C15: el efectivo que se le debe al cliente por la parte ya pagada queda en la auditoría
    // inmutable de la devolución: $5,00 = $50,00 devueltos − $45,00 que se debían.
    $audit = AuditLog::query()
        ->where('auditable_type', 'sale_return')
        ->where('auditable_id', $return->id)
        ->where('action', 'created')
        ->firstOrFail();

    expect($audit->after['cash_refund_owed'])->toMatchArray([
        'amount_usd' => '5.00',
        'sale_pending_usd' => '45.00',
    ])
        ->and($audit->after['cash_refund_owed']['note'])->toContain('Reintegro en efectivo')
        ->and($audit->after['cash_refund_owed']['note'])->toContain('fuera del sistema')
        ->and($audit->after['cash_refund_owed']['note'])->toContain('DEC-11');

    // El reintegro no toca la caja: el pago inicial sigue siendo el único efectivo esperado (BR-21).
    $expected = collect(app(CashSessionExpectedCalculator::class)->calculate($session))->keyBy('payment_method_id');
    expect($expected[$cashVes->id]['payments_in'])->toBe('1000.00')
        ->and($expected[$cashVes->id]['expected_amount'])->toBe('1000.00');

    // Tampoco se crea un abono ni ningún otro documento de dinero: el egreso no existe todavía.
    expect(CustomerPayment::query()->count())->toBe(0)
        ->and(SaleReturn::query()->where('sale_id', $sale->id)->count())->toBe(1);
});

/**
 * BR-31: el techo del reintegro es lo que realmente se vendió y sigue sin reintegrar. El pago
 * inicial lo eleva hasta el total facturado ($50,00 = $25,00 pendientes + $10,00 de pago inicial
 * + $15,00 ya abonados), nunca más: los abonos ya aplicados no se reintegran con la devolución.
 */
it('rejects a return above what is still refundable after later customer payments [BR-31][C12]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session, $customer] = setupReceivablesFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $zelle = PaymentMethod::where('code', 'zelle')->firstOrFail();

    // Venta de $50,00 con pago inicial de $10,00 -> saldo financiado $40,00.
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
    ], $admin->id)->sale;

    // Abono posterior de $15,00 -> pendiente $25,00; lo reintegrable es $25,00 + $10,00 = $35,00.
    app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'payment_method_id' => $zelle->id,
        'amount' => '15.00',
        'reference' => 'Z-4401',
    ], $admin->id);

    $line = $sale->lines()->firstOrFail();
    expect(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('25.00');

    // Devolver 4,000 kg ($40,00) supera lo que la venta puede reintegrar sin tocar el abono.
    $thrown = null;

    try {
        app(ReturnSaleAction::class)->execute(
            $sale,
            [['sale_line_id' => $line->id, 'quantity' => '4.000', 'restock' => true]],
            $admin->id,
            'Devolución por encima de lo reintegrable',
        );
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe(
        'El monto devuelto ($ 40,00) supera el monto reintegrable de la venta ($ 35,00): saldo pendiente más pago inicial. Los abonos ya aplicados no se reintegran con la devolución.'
    )
        ->and($thrown?->getMessage())->not->toContain((string) $sale->code)
        ->and($thrown?->getMessage())->not->toContain((string) $sale->id);

    // Rechazo sin efectos: ni devolución, ni devolución de stock, ni cambio de saldo.
    expect(SaleReturn::query()->where('sale_id', $sale->id)->count())->toBe(0)
        ->and(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString())->toBe('25.00')
        ->and($line->fresh()?->quantity)->toBe('5.000');
});
