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
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Queries\SalesReportQuery;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Actions\VoidSaleAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleReturn;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Pages\Reports\SalesReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
    Filament::setCurrentPanel('admin');
});

// ---------------------------------------------------------------------------
// Fixtures del reporte de ventas (mismos seeders y acciones que los tests de M5).
// ---------------------------------------------------------------------------

function salesReportAdmin(): User
{
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    return $admin;
}

function salesReportUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());

    return $user;
}

/**
 * Producto exento por kg, producto gravado al 16 % por kg y producto exento por pieza,
 * con stock suficiente y una sesión de caja abierta.
 *
 * @return array{0: Product, 1: Product, 2: Product, 3: int}
 */
function salesReportFixture(User $user): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
    ]);

    $exempt = Product::create([
        'name' => 'Muslo de pollo',
        'plu_code' => '00105',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $exempt->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '4.0000',
        'currency' => 'USD',
    ]);

    $taxable = Product::create([
        'name' => 'Jamón cocido',
        'plu_code' => '00201',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '16.00',
        'is_tax_exempt' => false,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $taxable->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '10.0000',
        'currency' => 'USD',
    ]);

    $piece = Product::create([
        'name' => 'Queso llanero',
        'plu_code' => '00301',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Piece,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $piece->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '2.0000',
        'currency' => 'USD',
    ]);

    $stock = [
        [$exempt, 'L-7001', 'kg', '2.5000', '250.00', '100.000'],
        [$taxable, 'L-7002', 'kg', '6.0000', '600.00', '100.000'],
        [$piece, 'L-7003', 'piece', '1.0000', '50.00', '50.000'],
    ];

    foreach ($stock as $index => [$product, $code, $unit, $unitCost, $totalCost, $quantity]) {
        /** @var Product $product */
        $batch = Batch::create([
            'code' => $code,
            'product_id' => $product->id,
            'source_type' => 'purchase_line',
            'source_id' => 7001 + $index,
            'unit' => $unit,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'currency' => 'USD',
            'received_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
        ]);

        InventoryMovement::create([
            'batch_id' => $batch->id,
            'quantity' => $quantity,
            'type' => MovementType::PurchaseIn->value,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'user_id' => $user->id,
            'reference_type' => 'purchase',
            'reference_id' => 7001 + $index,
            'reason' => 'Stock inicial',
            'occurred_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
        ]);
    }

    $session = app(OpenCashSessionAction::class)->execute($user->id);

    return [$exempt, $taxable, $piece, $session->id];
}

/**
 * Crea una venta en el instante UTC indicado (el reloj se mueve para respetar la
 * ventana de sanidad de `sold_at`, DEC-12).
 *
 * @param  list<array{product_id: int, quantity: string}>  $lines
 * @param  list<array{payment_method_id: int, amount: string, reference?: string}>  $payments
 * @param  array<string, mixed>  $extra
 */
function salesReportCreateSale(
    User $user,
    int $sessionId,
    string $soldAtUtc,
    array $lines,
    array $payments = [],
    array $extra = [],
): Sale {
    test()->travelTo(CarbonImmutable::parse($soldAtUtc));

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $sessionId,
        'customer' => [
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => 'V-12345678',
            'name' => 'Cliente de mostrador',
        ],
        'lines' => $lines,
        'payments' => $payments,
        'sold_at' => $soldAtUtc,
        ...$extra,
    ], $user->id)->sale;

    test()->travelBack();

    return $sale;
}

/**
 * Registra una devolución en el instante UTC indicado.
 *
 * @param  list<array{sale_line_id: int, quantity: string, restock?: bool}>  $lines
 */
function salesReportReturn(User $user, Sale $sale, string $returnedAtUtc, array $lines, string $reason = 'Devolución de prueba'): SaleReturn
{
    test()->travelTo(CarbonImmutable::parse($returnedAtUtc));
    $return = app(ReturnSaleAction::class)->execute($sale, $lines, $user->id, $reason);
    test()->travelBack();

    return $return;
}

// ---------------------------------------------------------------------------
// BR-19 / BR-21 / BR-24 / DEC-05: confirmadas vs anuladas y desglose tributario.
// ---------------------------------------------------------------------------

it('suma solo las ventas confirmadas del período y cuenta las anuladas aparte [BR-19][BR-21][BR-24][DEC-05]', function () {
    $admin = salesReportAdmin();
    [$exempt, $taxable, $piece, $sessionId] = salesReportFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $pagoMovil = PaymentMethod::where('code', 'pago_movil')->firstOrFail();

    // Venta A: 2 kg exentos ($8 = Bs 1.600) + 1 kg gravado ($10 = Bs 2.000 + IVA 16 % Bs 320).
    $saleA = salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '2.000'],
        ['product_id' => $taxable->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '3920.00'],
    ]);

    // Venta B: 1 kg gravado (Bs 2.320) + 2 piezas exentas (Bs 800) = Bs 3.120.
    $saleB = salesReportCreateSale($admin, $sessionId, '2026-12-04T16:00:00Z', [
        ['product_id' => $taxable->id, 'quantity' => '1.000'],
        ['product_id' => $piece->id, 'quantity' => '2.000'],
    ], [
        ['payment_method_id' => $pagoMovil->id, 'amount' => '3120.00', 'reference' => 'PM-0001'],
    ]);

    // Venta C: se anula (BR-19/C12) y no entra en los totales.
    $saleC = salesReportCreateSale($admin, $sessionId, '2026-12-04T17:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '800.00'],
    ]);
    app(VoidSaleAction::class)->execute($saleC->fresh(), $admin->id, 'Error de cobro');

    $report = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-12-01', '2026-12-31'));

    expect($report['sales']['tickets'])->toBe(2)
        ->and($report['sales']['gross_ves'])->toBe('7040.00')
        ->and($report['sales']['gross_usd'])->toBe('35.20')
        ->and($report['sales']['kg'])->toBe('4.000')
        ->and($report['sales']['pieces'])->toBe(2)
        ->and($report['sales']['voided_count'])->toBe(1)
        ->and($report['tax']['exempt_ves'])->toBe('2400.00')
        ->and($report['tax']['exempt_usd'])->toBe('12.00')
        ->and($report['tax']['taxable_ves'])->toBe('4000.00')
        ->and($report['tax']['taxable_usd'])->toBe('20.00')
        ->and($report['tax']['tax_ves'])->toBe('640.00')
        ->and($report['tax']['tax_usd'])->toBe('3.20')
        ->and($report['tax']['igtf_ves'])->toBe('0.00')
        ->and($report['returns']['period']['total_ves'])->toBe('0.00')
        ->and($report['returns']['period']['count'])->toBe(0)
        ->and($report['net']['ves'])->toBe('7040.00')
        ->and($report['net']['usd'])->toBe('35.20');

    // BR-24: la alícuota del 16 % queda desglosada (base e IVA, en Bs y en USD).
    expect($report['tax']['rates'])->toBe([
        [
            'rate' => '16.00',
            'base_ves' => '4000.00',
            'base_usd' => '20.00',
            'tax_ves' => '640.00',
            'tax_usd' => '3.20',
        ],
    ]);

    // Tabla del período: solo las dos ventas confirmadas.
    expect($report['sales_rows'])->toHaveCount(2);
    $codes = array_column($report['sales_rows'], 'code');
    sort($codes);
    expect($codes)->toBe([$saleA->code, $saleB->code]);
});

// ---------------------------------------------------------------------------
// BR-21 / DEC-08: devoluciones por su propia fecha, sin mover un mes cerrado.
// ---------------------------------------------------------------------------

it('cuenta las devoluciones por su propia fecha y separa las de períodos anteriores sin mover el mes cerrado [BR-21][DEC-08]', function () {
    $admin = salesReportAdmin();
    [$exempt, , , $sessionId] = salesReportFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Venta de noviembre: Bs 800,00 ($ 4,00).
    $novemberSale = salesReportCreateSale($admin, $sessionId, '2026-11-20T15:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '800.00'],
    ]);

    // Venta de diciembre: Bs 1.600,00 ($ 8,00).
    $decemberSale = salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '2.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1600.00'],
    ]);

    // Ambas devoluciones se registran en diciembre: la de la venta del período y la del período anterior.
    salesReportReturn($admin, $novemberSale->fresh(), '2026-12-10T15:00:00Z', [
        ['sale_line_id' => $novemberSale->lines()->firstOrFail()->id, 'quantity' => '0.500', 'restock' => true],
    ]);
    salesReportReturn($admin, $decemberSale->fresh(), '2026-12-10T16:00:00Z', [
        ['sale_line_id' => $decemberSale->lines()->firstOrFail()->id, 'quantity' => '1.000', 'restock' => true],
    ]);

    $december = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-12-01', '2026-12-31'));

    expect($december['sales']['gross_ves'])->toBe('1600.00')
        ->and($december['returns']['period']['count'])->toBe(1)
        ->and($december['returns']['period']['total_ves'])->toBe('800.00')
        ->and($december['returns']['period']['total_usd'])->toBe('4.00')
        ->and($december['returns']['previous']['count'])->toBe(1)
        ->and($december['returns']['previous']['total_ves'])->toBe('400.00')
        ->and($december['returns']['previous']['total_usd'])->toBe('2.00')
        // Σ de las dos líneas = devoluciones registradas en el período (cuadra con el cierre de caja).
        ->and($december['returns']['total']['total_ves'])->toBe('1200.00')
        ->and($december['returns']['total']['total_usd'])->toBe('6.00')
        // Ventas netas = brutas del período − devoluciones de ventas del período (DEC-05/DEC-08).
        ->and($december['net']['ves'])->toBe('800.00')
        ->and($december['net']['usd'])->toBe('4.00');

    // El mes cerrado de noviembre no cambia retroactivamente por la devolución de diciembre.
    $november = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));

    expect($november['sales']['gross_ves'])->toBe('800.00')
        ->and($november['sales']['gross_usd'])->toBe('4.00')
        ->and($november['returns']['period']['count'])->toBe(0)
        ->and($november['returns']['previous']['count'])->toBe(0)
        ->and($november['net']['ves'])->toBe('800.00')
        ->and($november['net']['usd'])->toBe('4.00');
});

// ---------------------------------------------------------------------------
// BR-19 / BR-21 / DEC-05: cobrado neto por método, igual al cierre de caja.
// ---------------------------------------------------------------------------

it('muestra el cobrado neto por método con pago mixto y vuelto en otra moneda, igual al cierre de caja [BR-19][BR-21][DEC-05]', function () {
    $admin = salesReportAdmin();
    [$exempt, $taxable, , $sessionId] = salesReportFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // Venta de Bs 3.920,00 pagada con Bs 2.000,00 + $ 10,00 (Bs 2.000,00) = Bs 4.000,00;
    // el vuelto de Bs 80,00 se entrega en efectivo USD ($ 0,40) a la tasa de la venta (BR-19).
    $sale = salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '2.000'],
        ['product_id' => $taxable->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '2000.00'],
        ['payment_method_id' => $cashUsd->id, 'amount' => '10.00'],
    ], [
        'change_currency' => 'USD',
        'change_payment_method_id' => $cashUsd->id,
    ]);

    expect((string) $sale->change_amount)->toBe('0.40')
        ->and((string) $sale->change_equivalent_ves)->toBe('80.00')
        ->and((string) $sale->change_equivalent_usd)->toBe('0.40');

    $report = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));
    $methods = collect($report['payments']['methods'])->keyBy('payment_method_id');

    expect($methods[$cashVes->id]['payments_in'])->toBe('2000.00')
        ->and($methods[$cashVes->id]['change_out'])->toBe('0.00')
        ->and($methods[$cashVes->id]['net_native'])->toBe('2000.00')
        ->and($methods[$cashVes->id]['net_ves'])->toBe('2000.00')
        ->and($methods[$cashVes->id]['net_usd'])->toBe('10.00')
        ->and($methods[$cashUsd->id]['payments_in'])->toBe('10.00')
        ->and($methods[$cashUsd->id]['change_out'])->toBe('0.40')
        ->and($methods[$cashUsd->id]['net_native'])->toBe('9.60')
        ->and($methods[$cashUsd->id]['net_ves'])->toBe('1920.00')
        ->and($methods[$cashUsd->id]['net_usd'])->toBe('9.60');

    // BR-21: el neto por método coincide con lo esperado por el cierre de caja.
    $expected = collect(app(CashSessionExpectedCalculator::class)->calculate(
        $sale->cashSession()->firstOrFail(),
    ))->keyBy('payment_method_id');

    expect($expected[$cashVes->id]['payments_in'])->toBe($methods[$cashVes->id]['payments_in'])
        ->and($expected[$cashVes->id]['change_out'])->toBe($methods[$cashVes->id]['change_out'])
        ->and($expected[$cashVes->id]['expected_amount'])->toBe($methods[$cashVes->id]['net_native'])
        ->and($expected[$cashUsd->id]['payments_in'])->toBe($methods[$cashUsd->id]['payments_in'])
        ->and($expected[$cashUsd->id]['change_out'])->toBe($methods[$cashUsd->id]['change_out'])
        ->and($expected[$cashUsd->id]['expected_amount'])->toBe($methods[$cashUsd->id]['net_native']);
});

// ---------------------------------------------------------------------------
// C13 / C5: serie diaria por día local de Caracas y porcentajes en el servidor.
// ---------------------------------------------------------------------------

it('agrupa la serie diaria por día local de Caracas y rellena los días sin ventas con cero [C13]', function () {
    $admin = salesReportAdmin();
    [$exempt, , , $sessionId] = salesReportFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $line = [['product_id' => $exempt->id, 'quantity' => '1.000']];
    $payment = [['payment_method_id' => $cashVes->id, 'amount' => '800.00']];

    // 4-dic 11:00 local.
    salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', $line, $payment);
    // 4-dic 23:59 local = 5-dic 03:59 UTC: sigue siendo el día 4 en Caracas.
    salesReportCreateSale($admin, $sessionId, '2026-12-05T03:59:00Z', $line, $payment);
    // 5-dic 00:01 local = 5-dic 04:01 UTC.
    salesReportCreateSale($admin, $sessionId, '2026-12-05T04:01:00Z', $line, $payment);

    $report = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-12-03', '2026-12-05'));
    $daily = collect($report['daily'])->keyBy('date');

    expect($report['daily'])->toHaveCount(3)
        ->and($daily['2026-12-03']['total_usd'])->toBe('0.00')
        ->and($daily['2026-12-03']['total_ves'])->toBe('0.00')
        ->and($daily['2026-12-03']['kg'])->toBe('0.000')
        ->and($daily['2026-12-04']['ticket_count'])->toBe(2)
        ->and($daily['2026-12-04']['total_ves'])->toBe('1600.00')
        ->and($daily['2026-12-04']['total_usd'])->toBe('8.00')
        ->and($daily['2026-12-04']['kg'])->toBe('2.000')
        ->and($daily['2026-12-05']['ticket_count'])->toBe(1)
        ->and($daily['2026-12-05']['total_ves'])->toBe('800.00')
        ->and($daily['2026-12-05']['total_usd'])->toBe('4.00')
        ->and($daily['2026-12-05']['kg'])->toBe('1.000');

    // C5: los porcentajes de las barras se calculan en el servidor; la vista solo dibuja.
    $page = new SalesReport;
    $page->period = 'custom';
    $page->customFrom = '2026-12-03';
    $page->customTo = '2026-12-05';

    $bars = $page->chartBars();

    expect(array_column($bars, 'percent'))->toBe([0, 100, 50])
        ->and($bars[0]['muted'])->toBeTrue()
        ->and($bars[1]['display'])->toBe('$ 8,00')
        ->and($bars[2]['display'])->toBe('$ 4,00');
});

// ---------------------------------------------------------------------------
// BR-24 / BR-20: alícuotas, IVA e IGTF del período.
// ---------------------------------------------------------------------------

it('desglosa las alícuotas, el IVA y el IGTF del período [BR-24]', function () {
    $admin = salesReportAdmin();

    app(UpdateSettingsAction::class)->execute([
        CompanySettings::IGTF_ENABLED => 'true',
        CompanySettings::IGTF_RATE => '3.00',
    ], $admin->id);

    [, $taxable, , $sessionId] = salesReportFixture($admin);

    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // 1 kg gravado: base Bs 2.000,00 + IVA 16 % Bs 320,00. Se paga $ 12,00 (Bs 2.400,00) y el
    // IGTF del 3 % grava la porción cubierta por el método sujeto: Bs 2.320,00 → Bs 69,60.
    $sale = salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $taxable->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashUsd->id, 'amount' => '12.00'],
    ]);

    expect((string) $sale->igtf_amount_ves)->toBe('69.60')
        ->and((string) $sale->total_ves)->toBe('2389.60');

    $report = app(SalesReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['tax']['taxable_ves'])->toBe('2000.00')
        ->and($report['tax']['tax_ves'])->toBe('320.00')
        ->and($report['tax']['igtf_ves'])->toBe('69.60')
        ->and($report['tax']['igtf_usd'])->toBe('0.35')
        ->and($report['tax']['rates'])->toBe([
            [
                'rate' => '16.00',
                'base_ves' => '2000.00',
                'base_usd' => '10.00',
                'tax_ves' => '320.00',
                'tax_usd' => '1.60',
            ],
        ])
        ->and($report['sales']['gross_ves'])->toBe('2389.60')
        ->and($report['sales']['gross_usd'])->toBe('11.95');
});

// ---------------------------------------------------------------------------
// C14: autorización por permiso y exportación CSV (DEC-04).
// ---------------------------------------------------------------------------

it('autoriza el reporte de ventas solo con el permiso de reportes [C14]', function () {
    $admin = salesReportAdmin();

    $this->actingAs($admin);
    Livewire::test(SalesReport::class)
        ->assertOk()
        ->assertSee('Reporte de ventas');

    expect(SalesReport::getUrl())->toContain('/admin/reportes/ventas');

    $this->actingAs(salesReportUser('cajero'));
    Livewire::test(SalesReport::class)->assertForbidden();

    $this->actingAs(salesReportUser('carnicero'));
    Livewire::test(SalesReport::class)->assertForbidden();
});

it('exporta las ventas del período a CSV con el prefijo del reporte [DEC-04]', function () {
    $admin = salesReportAdmin();
    [$exempt, , , $sessionId] = salesReportFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $sale = salesReportCreateSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $exempt->id, 'quantity' => '2.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1600.00'],
    ]);

    // La pantalla renderiza el reporte con datos (KPIs, gráfico, tablas y tabla de ventas).
    $this->actingAs($admin);

    Livewire::test(SalesReport::class)
        ->set('period', 'custom')
        ->set('customFrom', '2026-12-04')
        ->set('customTo', '2026-12-04')
        ->assertSee($sale->code)
        ->assertSee('Cobrado por método')
        ->assertSee('Ventas del período');

    $page = new SalesReport;
    $page->period = 'custom';
    $page->customFrom = '2026-12-04';
    $page->customTo = '2026-12-04';

    $response = $page->downloadCsv();
    $callback = $response->getCallback();

    expect($response->headers->get('content-disposition'))->toContain('ventas-2026-12-04-2026-12-04.csv');

    ob_start();
    $callback();
    $csv = (string) ob_get_clean();

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain($sale->code)
        ->and($csv)->toContain('8,00');
});
