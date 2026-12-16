<?php

declare(strict_types=1);

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Butchery\Models\ButcheryTemplate;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\PurchaseLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Reports\Queries\DashboardSummaryQuery;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Pages\Dashboard;
use App\Models\User;
use App\Support\DisplayTimezone;
use BcMath\Number;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// M6 6.5 · BR-06, BR-11, BR-14, BR-21, BR-26, BR-28, C14: Dashboard ejecutivo (/admin).
// Hoy en Caracas = 4/12/2026, 16:00 (20:00 UTC).

const DASHBOARD_NOW_UTC = '2026-12-04 20:00:00';

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
    Filament::setCurrentPanel('admin');
    Carbon::setTestNow(DASHBOARD_NOW_UTC);
});

afterEach(fn () => Carbon::setTestNow());

// ---------------------------------------------------------------------------
// Fixtures del Dashboard (productos, lotes y ventas con las acciones reales).
// ---------------------------------------------------------------------------

function dashboardAdmin(): User
{
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    return $admin;
}

function dashboardUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());

    return $user;
}

function dashboardProduct(string $name, string $plu, ProductType $type, string $unit, string $taxRate, bool $exempt): Product
{
    return Product::create([
        'name' => $name,
        'plu_code' => $plu,
        'product_type' => $type,
        'unit' => $unit,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => $taxRate,
        'is_tax_exempt' => $exempt,
        'active' => true,
    ]);
}

/**
 * Lote con su entrada inicial en el kardex.
 */
function dashboardLot(
    User $user,
    Product $product,
    string $code,
    string $kg,
    string $unitCost,
    string $totalCost,
    ?string $expiresAt = null,
    string $receivedAt = '2026-11-01 12:00:00',
): Batch {
    $batch = Batch::create([
        'code' => $code,
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => random_int(100000, 900000000),
        'unit' => $product->unit->value,
        'unit_cost' => $unitCost,
        'total_cost' => $totalCost,
        'currency' => 'USD',
        'exchange_rate' => '200.00',
        'received_at' => $receivedAt,
        'expires_at' => $expiresAt,
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => $kg,
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => $unitCost,
        'total_cost' => $totalCost,
        'user_id' => $user->id,
        'reference_type' => 'purchase',
        'reference_id' => $batch->source_id,
        'reason' => 'Stock inicial',
        'occurred_at' => $receivedAt,
    ]);

    return $batch;
}

/**
 * Escenario del Dashboard: filete (derivado exento) y jamón (reventa gravada) con stock,
 * un lote vencido y otro por vencer, y una sesión de caja abierta.
 *
 * @return array{filete: Product, jamon: Product, session_id: int}
 */
function dashboardScenario(User $admin): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
    ]);

    $filete = dashboardProduct('Filete de pollo', '00105', ProductType::Derived, Unit::Kilogram->value, '0.00', true);
    ProductPrice::create([
        'product_id' => $filete->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '5.0000',
        'currency' => 'USD',
    ]);

    $jamon = dashboardProduct('Jamón cocido', '00201', ProductType::Resale, Unit::Kilogram->value, '16.00', false);
    ProductPrice::create([
        'product_id' => $jamon->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '10.0000',
        'currency' => 'USD',
    ]);

    $costilla = dashboardProduct('Costilla de cerdo', '00301', ProductType::Derived, Unit::Kilogram->value, '0.00', true);
    $muslo = dashboardProduct('Muslo de pollo', '00401', ProductType::Derived, Unit::Kilogram->value, '0.00', true);

    dashboardLot($admin, $filete, 'L-9001', '100.000', '3.0000', '300.00');
    dashboardLot($admin, $jamon, 'L-9002', '100.000', '6.0000', '600.00');
    // Vencido el 30/11 y por vencer el 6/12 (umbral de 3 días): alimentan la bandeja de alertas.
    dashboardLot($admin, $costilla, 'L-9003', '5.000', '4.0000', '20.00', '2026-11-30 12:00:00');
    dashboardLot($admin, $muslo, 'L-9004', '4.000', '4.0000', '16.00', '2026-12-06 12:00:00');

    $session = app(OpenCashSessionAction::class)->execute($admin->id);

    return ['filete' => $filete, 'jamon' => $jamon, 'session_id' => $session->id];
}

/**
 * Crea una venta en el instante UTC indicado y devuelve el reloj de la prueba a «hoy».
 *
 * @param  list<array{product_id: int, quantity: string}>  $lines
 * @param  list<array{payment_method_id: int, amount: string}>  $payments
 * @param  array<string, mixed>  $extra
 */
function dashboardSale(User $user, int $sessionId, string $soldAtUtc, array $lines, array $payments, array $extra = []): Sale
{
    Carbon::setTestNow(CarbonImmutable::parse($soldAtUtc));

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

    Carbon::setTestNow(DASHBOARD_NOW_UTC);

    return $sale;
}

/**
 * Orden de despiece cerrada con sus líneas de corte (fixture de lectura para BR-11 y BR-28).
 *
 * @param  list<array{product: Product, expected_yield: string, expected_kg: string, actual_kg: string}>  $cuts
 */
function dashboardButcheryOrder(
    User $admin,
    Product $rawMaterial,
    ButcheryTemplate $template,
    User $butcher,
    string $code,
    string $inputKg,
    string $closedAtUtc,
    array $cuts,
): ButcheryOrder {
    $input = dashboardLot(
        $admin,
        $rawMaterial,
        'L-'.$code,
        $inputKg,
        '2.0000',
        '20.00',
        null,
        '2026-11-01 12:00:00',
    );

    // El despiece consume el lote de entrada (BR-14): deja de ser un lote activo del inventario.
    InventoryMovement::create([
        'batch_id' => $input->id,
        'quantity' => '-'.$inputKg,
        'type' => MovementType::ButcheryOut->value,
        'unit_cost' => '2.0000',
        'total_cost' => '-20.00',
        'user_id' => $admin->id,
        'reference_type' => 'butchery_order',
        'reference_id' => null,
        'reason' => 'Despiece '.$code,
        'occurred_at' => $closedAtUtc,
    ]);

    $order = ButcheryOrder::create([
        'code' => $code,
        'batch_id' => $input->id,
        'template_id' => $template->id,
        'input_weight_kg' => $inputKg,
        'expected_shrinkage_percent' => '3.00',
        'butcher_id' => $butcher->id,
        'status' => 'closed',
        'actual_shrinkage_kg' => '0.600',
        'closed_at' => $closedAtUtc,
    ]);

    foreach ($cuts as $cut) {
        ButcheryOrderLine::create([
            'order_id' => $order->id,
            'cut_product_id' => $cut['product']->id,
            'expected_yield_percent' => $cut['expected_yield'],
            'expected_weight_kg' => $cut['expected_kg'],
            'actual_weight_kg' => $cut['actual_kg'],
            'reference_price_per_kg' => '5.0000',
            'allocated_cost' => '20.00',
            'deviation_percent' => (string) ((new Number($cut['actual_kg']))->div($inputKg, 12)
                ->mul(new Number('100'))
                ->sub(new Number($cut['expected_yield']))
                ->round(2)),
        ]);
    }

    return $order;
}

/**
 * Escenario de rendimiento y alertas de despiece: un carnicero sobre el umbral de BR-11 dentro de
 * los últimos 7 días, otro dentro del umbral de los últimos 30 y uno fuera de los 30 días.
 */
function dashboardButcheryScenario(User $admin, Product $cut, Product $rawMaterial): void
{
    $template = ButcheryTemplate::create([
        'raw_material_product_id' => $rawMaterial->id,
        'name' => 'Plantilla de pollo entero',
        'expected_shrinkage_percent' => '3.00',
        'is_active' => true,
        'created_by' => $admin->id,
    ]);

    $ana = User::factory()->create(['name' => 'Ana Rivas']);
    $luis = User::factory()->create(['name' => 'Luis Pérez']);
    $pedro = User::factory()->create(['name' => 'Pedro Antiguo']);

    dashboardButcheryOrder($admin, $rawMaterial, $template, $ana, 'D-0101', '10.000', '2026-12-02 15:00:00', [
        ['product' => $cut, 'expected_yield' => '97.00', 'expected_kg' => '9.700', 'actual_kg' => '9.400'],
    ]);

    dashboardButcheryOrder($admin, $rawMaterial, $template, $luis, 'D-0102', '20.000', '2026-11-20 15:00:00', [
        ['product' => $cut, 'expected_yield' => '97.00', 'expected_kg' => '19.400', 'actual_kg' => '19.000'],
    ]);

    dashboardButcheryOrder($admin, $rawMaterial, $template, $pedro, 'D-0103', '10.000', '2026-10-15 15:00:00', [
        ['product' => $cut, 'expected_yield' => '97.00', 'expected_kg' => '9.700', 'actual_kg' => '9.000'],
    ]);
}

/**
 * Recepción con diferencia de peso (BR-06): una del período de 7 días y otra anterior.
 */
function dashboardPurchase(User $admin, Product $product, string $invoice, string $receivedAtUtc, string $differenceKg): Purchase
{
    $supplier = Supplier::factory()->create();

    $purchase = Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => $invoice,
        'supplier_invoice_date' => CarbonImmutable::parse($receivedAtUtc)->toDateString(),
        'currency' => 'VES',
        'exchange_rate' => '200.00',
        'status' => 'received',
        'created_by' => $admin->id,
        'received_by' => $admin->id,
        'received_at' => $receivedAtUtc,
    ]);

    PurchaseLine::create([
        'purchase_id' => $purchase->id,
        'product_id' => $product->id,
        'invoiced_weight_kg' => '10.000',
        'line_amount' => '2000.0000',
        'received_weight_kg' => '8.200',
        'weight_difference_kg' => $differenceKg,
    ]);

    return $purchase;
}

/**
 * Escenario completo del Dashboard: ventas de hoy, de los últimos 7 días, fuera de la serie de 14
 * días, dos ventas con avisos de BR-26, despieces de BR-11 y recepciones de BR-06.
 *
 * @return array{summary: array<string, mixed>, admin: User, filete: Product, jamon: Product, alerts: array<string, Sale>}
 */
function dashboardScenarioWithData(): array
{
    $admin = dashboardAdmin();
    ['filete' => $filete, 'jamon' => $jamon, 'session_id' => $sessionId] = dashboardScenario($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // Hoy: 2 kg de filete ($ 10,00) y 1 kg de jamón gravado ($ 11,60 con IVA), con vuelto en Bs.
    dashboardSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '2.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '2000.00'],
    ]);

    dashboardSale($admin, $sessionId, '2026-12-04T16:00:00Z', [
        ['product_id' => $jamon->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashUsd->id, 'amount' => '12.00'],
    ], [
        'change_currency' => 'VES',
        'change_payment_method_id' => $cashVes->id,
    ]);

    dashboardSale($admin, $sessionId, '2026-12-03T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1000.00'],
    ]);

    // Ventas de los últimos 7 días con los avisos de BR-26.
    $adjustment = dashboardSale($admin, $sessionId, '2026-12-02T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1000.00'],
    ]);
    $adjustment->update(['needs_inventory_adjustment' => true]);

    $discrepancy = dashboardSale($admin, $sessionId, '2026-12-01T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1000.00'],
    ]);
    $discrepancy->update(['has_sync_discrepancy' => true]);

    // Venta fuera de la serie de 14 días y del margen de 7 días.
    dashboardSale($admin, $sessionId, '2026-11-15T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [
        ['payment_method_id' => $cashVes->id, 'amount' => '1000.00'],
    ]);

    $rawMaterial = dashboardProduct('Pollo entero', '00901', ProductType::RawMaterial, Unit::Kilogram->value, '0.00', true);
    $cut = dashboardProduct('Pechuga', '00902', ProductType::Derived, Unit::Kilogram->value, '0.00', true);
    dashboardButcheryScenario($admin, $cut, $rawMaterial);

    dashboardPurchase($admin, $filete, '00087', '2026-12-02 15:00:00', '-1.800');
    dashboardPurchase($admin, $filete, '00061', '2026-11-10 15:00:00', '-2.000');

    $summary = app(DashboardSummaryQuery::class)->execute();

    return [
        'summary' => $summary,
        'admin' => $admin,
        'filete' => $filete,
        'jamon' => $jamon,
        'alerts' => ['adjustment' => $adjustment->fresh(), 'discrepancy' => $discrepancy->fresh()],
    ];
}

// ---------------------------------------------------------------------------
// KPIs ejecutivos (BR-21, BR-28, BR-14).
// ---------------------------------------------------------------------------

it('muestra los cuatro KPIs ejecutivos con datos reales de hoy y del período [BR-21][BR-28][BR-14]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    expect($summary['sales_today']['tickets'])->toBe(2)
        ->and($summary['sales_today']['usd'])->toBe('21.60')
        ->and($summary['sales_today']['ves'])->toBe('4320.00')
        ->and($summary['kg_today']['kg'])->toBe('3.000')
        ->and($summary['kg_today']['pieces'])->toBe(0)
        // Margen bruto de los últimos 7 días: ingreso neto de IVA − costo asignado (BR-28).
        ->and($summary['margin_7d']['revenue_usd'])->toBe('35.00')
        ->and($summary['margin_7d']['margin_usd'])->toBe('14.00')
        ->and($summary['margin_7d']['margin_percent'])->toBe('40.00')
        ->and($summary['margin_7d']['incomplete_products'])->toBe(1)
        // Inventario valorizado normalizado a USD con sus lotes activos (BR-14).
        ->and($summary['inventory']['normalized_usd'])->toBe('912.00')
        ->and($summary['inventory']['normalized'])->toBeTrue()
        ->and($summary['inventory']['active_batches'])->toBe(4);
});

// ---------------------------------------------------------------------------
// Serie de 14 días (BR-21, C13).
// ---------------------------------------------------------------------------

it('dibuja la serie de los últimos 14 días con los días sin ventas en cero [BR-21][C13]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    expect($summary['series'])->toHaveCount(14)
        ->and($summary['series'][0]['date'])->toBe('2026-11-21')
        ->and($summary['series'][13]['date'])->toBe('2026-12-04');

    $byDate = collect($summary['series'])->keyBy('date');

    expect($byDate['2026-11-21']['usd'])->toBe('0.00')
        ->and($byDate['2026-11-21']['ves'])->toBe('0.00')
        ->and($byDate['2026-11-21']['kg'])->toBe('0.000')
        ->and($byDate['2026-11-30']['tickets'])->toBe(0)
        // La venta del 15/11 queda fuera de la serie de 14 días.
        ->and($byDate->has('2026-11-15'))->toBeFalse()
        ->and($byDate['2026-12-01']['usd'])->toBe('5.00')
        ->and($byDate['2026-12-02']['usd'])->toBe('5.00')
        ->and($byDate['2026-12-03']['usd'])->toBe('5.00')
        ->and($byDate['2026-12-04']['usd'])->toBe('21.60')
        ->and($byDate['2026-12-04']['ves'])->toBe('4320.00')
        ->and($byDate['2026-12-04']['kg'])->toBe('3.000')
        ->and($byDate['2026-12-04']['tickets'])->toBe(2);
});

it('sanea el selector de métrica del gráfico y calcula las barras en el servidor [C5][C13]', function () {
    ['summary' => $summary, 'admin' => $admin] = dashboardScenarioWithData();

    $this->actingAs($admin);

    $page = new Dashboard;
    $page->chartMetric = 'usd';
    $bars = $page->chartBars($summary);

    expect($bars)->toHaveCount(14)
        ->and($bars[0]['percent'])->toBe(0)
        ->and($bars[0]['muted'])->toBeTrue()
        ->and($bars[12]['percent'])->toBe(23)
        ->and($bars[13]['percent'])->toBe(100)
        ->and($bars[13]['display'])->toBe('$ 21,60');

    $page->setChartMetric('ves');
    expect($page->chartMetric)->toBe('ves')
        ->and($page->chartBars($summary)[13]['display'])->toBe('Bs 4.320,00');

    $page->setChartMetric('kg');
    expect($page->chartMetric)->toBe('kg')
        ->and($page->chartBars($summary)[13]['display'])->toBe('3,00 kg');

    // Un valor desconocido no rompe ni cambia la métrica activa.
    $page->setChartMetric('talonario');
    expect($page->chartMetric)->toBe('kg');
});

// ---------------------------------------------------------------------------
// Margen por corte de los últimos 7 días (BR-28).
// ---------------------------------------------------------------------------

it('resume el margen por corte de los últimos 7 días con el top de productos [BR-28]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    expect($summary['margin_totals']['revenue_usd'])->toBe('35.00')
        ->and($summary['margin_totals']['margin_usd'])->toBe('14.00')
        ->and($summary['margin_totals']['margin_percent'])->toBe('40.00')
        ->and($summary['margin_rows'])->toHaveCount(2);

    $rows = collect($summary['margin_rows'])->keyBy('product_name');

    expect($rows['Filete de pollo']['quantity'])->toBe('5.000')
        ->and($rows['Filete de pollo']['margin_usd'])->toBe('10.00')
        ->and($rows['Filete de pollo']['margin_percent'])->toBe('40.00')
        ->and($rows['Jamón cocido']['margin_usd'])->toBe('4.00');
});

// ---------------------------------------------------------------------------
// Cobrado por método de hoy, neto de vueltos (BR-21).
// ---------------------------------------------------------------------------

it('muestra el cobrado por método de hoy neto de vueltos [BR-21]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    $methods = collect($summary['payments_today']['methods'])->keyBy('code');

    expect($summary['payments_today']['total_usd'])->toBe('21.60')
        ->and($summary['payments_today']['total_ves'])->toBe('4320.00')
        ->and($methods['cash_ves']['payments_in'])->toBe('2000.00')
        ->and($methods['cash_ves']['change_out'])->toBe('80.00')
        ->and($methods['cash_ves']['net_native'])->toBe('1920.00')
        ->and($methods['cash_usd']['payments_in'])->toBe('12.00')
        ->and($methods['cash_usd']['change_out'])->toBe('0.00')
        ->and($methods['cash_usd']['net_native'])->toBe('12.00')
        ->and($methods['cash_usd']['net_ves'])->toBe('2400.00');
});

// ---------------------------------------------------------------------------
// Rendimiento por carnicero de los últimos 30 días (BR-28, BR-11).
// ---------------------------------------------------------------------------

it('agrupa el rendimiento por carnicero de los últimos 30 días ponderado por kg de entrada [BR-28][BR-11]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    $rows = collect($summary['butchers']['rows'])->keyBy('butcher_name');

    expect($summary['butchers']['threshold_percent'])->toBe('2.00')
        // Fuera de los últimos 30 días: no aparece.
        ->and($rows->has('Pedro Antiguo'))->toBeFalse()
        ->and($rows['Ana Rivas']['orders'])->toBe(1)
        ->and($rows['Ana Rivas']['input_kg'])->toBe('10.000')
        ->and($rows['Ana Rivas']['actual_yield_percent'])->toBe('94.00')
        ->and($rows['Ana Rivas']['expected_yield_percent'])->toBe('97.00')
        ->and($rows['Ana Rivas']['deviation_points'])->toBe('-3.00')
        ->and($rows['Ana Rivas']['alert_cuts'])->toBe(1)
        ->and($rows['Luis Pérez']['actual_yield_percent'])->toBe('95.00')
        ->and($rows['Luis Pérez']['deviation_points'])->toBe('-2.00')
        ->and($rows['Luis Pérez']['alert_cuts'])->toBe(0);
});

// ---------------------------------------------------------------------------
// Bandeja «Requiere atención»: las cuatro fuentes reales de BR.
// ---------------------------------------------------------------------------

it('avisa de los lotes vencidos y por vencer del inventario [BR-14]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    $expiry = collect($summary['alerts'])->where('group', 'inventory')->values();

    expect($expiry)->toHaveCount(2)
        ->and($expiry[0]['title'])->toContain('Costilla de cerdo')
        ->and($expiry[0]['title'])->toContain('venció')
        ->and($expiry[0]['detail'])->toContain('L-9003')
        ->and($expiry[1]['title'])->toContain('Muslo de pollo')
        ->and($expiry[1]['title'])->toContain('vence en 2 días')
        ->and($expiry[1]['detail'])->toContain('L-9004');
});

it('no marca como vencido un lote que vence hoy en Caracas entre las 20:00 y las 24:00 [BR-14][C13]', function () {
    $admin = dashboardAdmin();
    ['filete' => $filete] = dashboardScenario($admin);

    // 21:00 del 4/12 en Caracas = 01:00 UTC del 5/12: la fecha UTC ya avanzó un día.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-04 21:00:00', DisplayTimezone::CARACAS));

    dashboardLot($admin, $filete, 'L-HOY', '3.000', '3.0000', '9.00', '2026-12-04 12:00:00');

    $alerts = collect(app(DashboardSummaryQuery::class)->execute()['alerts'])
        ->where('group', 'inventory')
        ->values();
    $alertFor = fn (string $code): array => $alerts->first(fn (array $alert): bool => str_contains($alert['detail'], $code));

    // BR-14: el lote que vence hoy es vendible hasta el final del día de Caracas.
    expect($alertFor('L-HOY')['title'])->toContain('vence hoy')
        ->and($alertFor('L-HOY')['title'])->not->toContain('venció')
        // Preservado: el vencido el 30/11 sigue vencido y el del 6/12 sigue «en 2 días».
        ->and($alertFor('L-9003')['title'])->toContain('venció')
        ->and($alertFor('L-9004')['title'])->toContain('vence en 2 días');
});

it('avisa de los despieces con cortes sobre el umbral en los últimos 7 días [BR-11]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    $butchery = collect($summary['alerts'])->where('group', 'butchery')->values();

    expect($butchery)->toHaveCount(1)
        ->and($butchery[0]['title'])->toContain('D-0101')
        ->and($butchery[0]['detail'])->toContain('Pechuga')
        ->and($butchery[0]['detail'])->toContain('3,00')
        ->and($butchery[0]['detail'])->toContain('2,00');
});

it('avisa de las recepciones con diferencia de peso de los últimos 7 días [BR-06]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    $purchases = collect($summary['alerts'])->where('group', 'purchases')->values();

    expect($purchases)->toHaveCount(1)
        ->and($purchases[0]['title'])->toContain('00087')
        ->and($purchases[0]['detail'])->toContain('1,80');
});

it('avisa de las ventas con ajuste de stock pendiente o discrepancia offline [BR-26]', function () {
    ['summary' => $summary, 'alerts' => $sales] = dashboardScenarioWithData();

    $rows = collect($summary['alerts'])->where('group', 'sales')->values();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['title'])->toContain($sales['adjustment']->code)
        ->and($rows[0]['title'])->toContain('ajuste de stock')
        ->and($rows[1]['title'])->toContain($sales['discrepancy']->code)
        ->and($rows[1]['title'])->toContain('diferencia');
});

// ---------------------------------------------------------------------------
// Autorización (C14): los bloques ejecutivos solo con reports.view.
// ---------------------------------------------------------------------------

it('oculta los bloques ejecutivos a cajero y carnicero y no filtra sus cifras [C14]', function () {
    ['summary' => $summary] = dashboardScenarioWithData();

    expect($summary['sales_today']['usd'])->toBe('21.60');

    $this->actingAs(dashboardUser('cajero'));

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertSee('Buenas tardes')
        ->assertSee('Ver ventas')
        ->assertDontSee('Ventas de hoy')
        ->assertDontSee('Margen bruto')
        ->assertDontSee('Requiere atención')
        ->assertDontSee('Reporte de ventas')
        ->assertDontSee('$ 21,60')
        ->assertDontSee('Bs 4.320,00')
        ->assertDontSee('912,00');

    $this->actingAs(dashboardUser('carnicero'));

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertSee('Ver despieces')
        ->assertDontSee('Ventas de hoy')
        ->assertDontSee('Requiere atención')
        ->assertDontSee('$ 21,60')
        ->assertDontSee('Ver ventas');
});

it('muestra los bloques ejecutivos al administrador en Inicio [C14][BR-28]', function () {
    ['admin' => $admin] = dashboardScenarioWithData();

    $this->actingAs($admin);

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertSee('Ventas de hoy')
        ->assertSee('$ 21,60')
        ->assertSee('Bs 4.320,00')
        ->assertSee('2 tickets')
        ->assertSee('Margen bruto')
        ->assertSee('40,00 %')
        ->assertSee('3,00 kg')
        ->assertSee('Inventario valorizado')
        ->assertSee('$ 912,00')
        ->assertSee('4 lotes activos')
        ->assertSee('Margen por corte')
        ->assertSee('Cobrado por método')
        ->assertSee('Rendimiento por carnicero')
        ->assertSee('Requiere atención')
        ->assertSee('D-0101')
        // Sin píldoras de variación contra períodos anteriores (DEC-03) ni conteo de talonario (BR-25).
        ->assertDontSee('vs semana pasada')
        ->assertDontSee('Talonario');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertSee('Inicio')
        ->assertSee('Ventas de hoy')
        ->assertSee('Requiere atención');
});

it('muestra los accesos rápidos debajo de los KPIs e informes para el administrador [C14]', function () {
    ['admin' => $admin] = dashboardScenarioWithData();

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertSeeInOrder([
            'Ventas de hoy',
            'Ventas · últimos 14 días',
            'Rendimiento por carnicero',
            'Accesos rápidos',
        ]);
});

// ---------------------------------------------------------------------------
// Accesos rápidos: tarjeta del POS destacada y cuadrícula de dos columnas (C14).
// ---------------------------------------------------------------------------

it('abre los accesos rápidos con el POS destacado para quien puede vender [C14]', function () {
    ['admin' => $admin] = dashboardScenarioWithData();

    $this->actingAs($admin);

    $links = Livewire::test(Dashboard::class)->instance()->quickLinks();
    $labels = collect($links)->pluck('label')->all();

    expect($links[0]['label'])->toBe('Abrir POS')
        ->and($links[0]['url'])->toBe('/pos')
        ->and($links[0]['icon'])->toBe('heroicon-o-calculator')
        ->and($links[0]['description'])->toBe('Cobrar ventas y manejar la caja')
        ->and($links[0]['featured'] ?? false)->toBeTrue()
        ->and(array_slice($labels, 0, 2))->toBe(['Abrir POS', 'Reporte de ventas'])
        ->and($labels)->toContain('Ver ventas');

    $this->actingAs(dashboardUser('cajero'));

    expect(Livewire::test(Dashboard::class)->instance()->quickLinks()[0]['label'] ?? null)->toBe('Abrir POS');
});

it('dibuja la tarjeta del POS primero y en tono de marca para el cajero [C14]', function () {
    $this->actingAs(dashboardUser('cajero'));

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertSee('Accesos rápidos')
        ->assertSeeInOrder(['Accesos rápidos', 'Abrir POS', 'Cobrar ventas y manejar la caja', 'Ver ventas'], false)
        ->assertSee('href="/pos"', false)
        // Tarjeta destacada en tono de marca (docs/design.md §2.1), no una tarjeta normal.
        ->assertSee('bg-brand text-white ring-brand hover:bg-brand-strong', false)
        ->assertSee('text-white/85', false);
});

it('no ofrece el acceso al POS a quien no puede vender [C14]', function () {
    $this->actingAs(dashboardUser('carnicero'));

    $labels = collect(Livewire::test(Dashboard::class)->instance()->quickLinks())->pluck('label')->all();

    expect($labels)->not->toContain('Abrir POS')
        ->and($labels)->toContain('Ver despieces');

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertDontSee('Abrir POS')
        ->assertDontSee('Cobrar ventas y manejar la caja');
});

it('acomoda los accesos rápidos en dos columnas desde móvil y cuatro en escritorio [C14]', function () {
    ['admin' => $admin] = dashboardScenarioWithData();

    $this->actingAs($admin);

    Livewire::test(Dashboard::class)
        ->assertOk()
        ->assertSee('grid grid-cols-2 gap-3 xl:grid-cols-4', false)
        // El resumen ejecutivo conserva su propia retícula (una columna en móvil).
        ->assertSee('grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4', false);
});
