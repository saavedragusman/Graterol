<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CloseButcheryOrderAction;
use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Butchery\Models\ButcheryTemplate;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Queries\CatalogReferenceMarginQuery;
use App\Domain\Reports\Queries\CutMarginReportQuery;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleReturn;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Pages\Reports\CutMarginReport;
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
// Fixtures del reporte de margen por corte (mismos seeders y acciones que M3 y M5).
// ---------------------------------------------------------------------------

function cutMarginAdmin(): User
{
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    return $admin;
}

function cutMarginUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());

    return $user;
}

/**
 * Tasa BCV vigente de la prueba (Bs 200,00 por dólar).
 */
function cutMarginRate(User $user, string $rate = '200.00'): void
{
    ExchangeRate::create([
        'rate' => $rate,
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
    ]);
}

/**
 * Producto exento por kg con su precio detal.
 */
function cutMarginDerivedProduct(string $name, string $detailPrice, string $plu = '90001'): Product
{
    $product = createCut($name);
    $product->forceFill(['plu_code' => $plu])->save();

    ProductPrice::create([
        'product_id' => $product->id,
        'price_list' => PriceList::Detail->value,
        'amount' => $detailPrice,
        'currency' => 'USD',
    ]);

    return $product;
}

/**
 * Producto de reventa gravado al 16 % (para comprobar que el margen usa el ingreso neto de IVA).
 */
function cutMarginResaleProduct(string $name, string $detailPrice, string $plu = '90101'): Product
{
    $product = Product::create([
        'name' => $name,
        'plu_code' => $plu,
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '16.00',
        'is_tax_exempt' => false,
        'active' => true,
    ]);

    ProductPrice::create([
        'product_id' => $product->id,
        'price_list' => PriceList::Detail->value,
        'amount' => $detailPrice,
        'currency' => 'USD',
    ]);

    return $product;
}

/**
 * Lote con su entrada en el kardex (BR-14: el saldo sale de Σ movimientos).
 */
function cutMarginBatch(
    User $user,
    Product $product,
    string $code,
    string $unitCost,
    string $totalCost,
    string $quantity,
    string $currency = 'USD',
    ?string $exchangeRate = '200.00',
): Batch {
    $sourceId = random_int(100000, 900000000);

    $batch = Batch::create([
        'code' => $code,
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => $sourceId,
        'unit' => 'kg',
        'unit_cost' => $unitCost,
        'total_cost' => $totalCost,
        'currency' => $currency,
        'exchange_rate' => $exchangeRate,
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
        'reference_id' => $sourceId,
        'reason' => 'Stock inicial',
        'occurred_at' => CarbonImmutable::parse('2026-11-01 12:00:00', 'UTC'),
    ]);

    return $batch;
}

/**
 * Caso dorado de BR-13 con las acciones reales de despiece: 20 kg de pollo a US$ 56,00 repartidos
 * por valor relativo de mercado, de modo que el filete de pechuga queda en US$ 24,57 por 4,800 kg.
 *
 * @return array{cuts: array<string, Product>, order: ButcheryOrder}
 */
function cutMarginGoldenCase(User $user, string $currency = 'USD', string $exchangeRate = '200.00'): array
{
    $chicken = createRawMaterial();

    $yields = [
        'Filete de pechuga' => '24.00',
        'Muslo' => '32.00',
        'Alas' => '10.00',
        'Carapacho' => '22.00',
        'Hígado y molleja' => '6.00',
        'Piel y grasa' => '3.00',
    ];
    $detailPrices = [
        'Filete de pechuga' => '6.50',
        'Muslo' => '3.80',
        'Alas' => '3.50',
        'Carapacho' => '1.20',
        'Hígado y molleja' => '2.50',
        'Piel y grasa' => '0.50',
    ];

    $cuts = [];
    $lines = [];
    $plu = 91001;

    foreach ($yields as $name => $yieldPercent) {
        $cut = createCut($name);
        $cut->forceFill(['plu_code' => (string) $plu++])->save();
        $cuts[$name] = $cut;

        ProductPrice::create([
            'product_id' => $cut->id,
            'price_list' => PriceList::Detail->value,
            'amount' => $detailPrices[$name],
            'currency' => 'USD',
        ]);

        $lines[] = ['cut_product_id' => $cut->id, 'expected_yield_percent' => $yieldPercent];
    }

    $template = (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '3.00',
        lines: $lines,
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: random_int(100000, 900000000),
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '20.000',
        totalCost: '56.00',
        currency: $currency,
        exchangeRate: $exchangeRate,
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '20.000',
        butcherId: $user->id,
    );

    $actualByName = [
        'Filete de pechuga' => '4.800',
        'Muslo' => '6.400',
        'Alas' => '2.000',
        'Carapacho' => '4.400',
        'Hígado y molleja' => '1.200',
        'Piel y grasa' => '0.600',
    ];

    foreach ($actualByName as $name => $weight) {
        $line = ButcheryOrderLine::where('order_id', $order->id)
            ->where('cut_product_id', $cuts[$name]->id)
            ->firstOrFail();

        (new RegisterButcheryOutputWeightAction)->execute($line->id, $weight);
    }

    $closed = (new CloseButcheryOrderAction)->execute($order->id, $user->id);

    return ['cuts' => $cuts, 'order' => $closed];
}

/**
 * Venta confirmada en el instante UTC indicado (el reloj se mueve para respetar la ventana de
 * sanidad de `sold_at`).
 *
 * @param  list<array{product_id: int, quantity: string}>  $lines
 * @param  list<array{payment_method_id: int, amount: string, reference?: string}>  $payments
 * @param  array<string, mixed>  $extra
 */
function cutMarginSale(
    User $user,
    int $sessionId,
    string $soldAtUtc,
    array $lines,
    ?array $payments = null,
    array $extra = [],
): Sale {
    $payments ??= [['payment_method_id' => PaymentMethod::where('code', 'cash_ves')->firstOrFail()->id, 'amount' => '100000.00']];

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
 * Devolución registrada en el instante UTC indicado.
 *
 * @param  list<array{sale_line_id: int, quantity: string, restock?: bool}>  $lines
 */
function cutMarginReturn(User $user, Sale $sale, string $returnedAtUtc, array $lines): SaleReturn
{
    test()->travelTo(CarbonImmutable::parse($returnedAtUtc));
    $return = app(ReturnSaleAction::class)->execute($sale->fresh(), $lines, $user->id, 'Devolución de prueba');
    test()->travelBack();

    return $return;
}

/**
 * Orden de despiece creada directamente, con su línea de corte, para controlar de dónde debe salir
 * el «último costo asignado» (BR-12): estado, fecha de cierre y costo a medida.
 */
function cutMarginOrderLine(
    User $user,
    Product $rawMaterial,
    Product $cut,
    string $status,
    ?string $closedAtUtc,
    string $allocatedCost,
    string $actualWeightKg,
    string $currency = 'USD',
    string $exchangeRate = '200.00',
): ButcheryOrderLine {
    // Solo puede haber una plantilla activa por materia prima (DEC-02): se reutiliza la de la prueba.
    $template = ButcheryTemplate::query()
        ->where('raw_material_product_id', $rawMaterial->id)
        ->where('is_active', true)
        ->first();

    $template ??= (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $rawMaterial->id,
        name: 'Plantilla '.$cut->name,
        expectedShrinkagePercent: '20.00',
        lines: [['cut_product_id' => $cut->id, 'expected_yield_percent' => '80.00']],
        createdByUserId: $user->id,
    );

    $inputBatch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: random_int(100000, 900000000),
        productId: $rawMaterial->id,
        pieces: null,
        receivedWeightKg: '10.000',
        totalCost: '50.00',
        currency: $currency,
        exchangeRate: $exchangeRate,
        userId: $user->id,
    );

    $order = ButcheryOrder::create([
        'code' => 'OD-'.strtoupper(bin2hex(random_bytes(3))),
        'batch_id' => $inputBatch->id,
        'template_id' => $template->id,
        'input_weight_kg' => '10.000',
        'expected_shrinkage_percent' => '20.00',
        'butcher_id' => $user->id,
        'status' => $status,
        'actual_shrinkage_kg' => $status === 'closed' ? '2.000' : null,
        'closed_at' => $closedAtUtc === null ? null : CarbonImmutable::parse($closedAtUtc, 'UTC'),
    ]);

    $outputBatch = Batch::create([
        'code' => 'L-'.strtoupper(bin2hex(random_bytes(3))),
        'product_id' => $cut->id,
        'source_type' => 'butchery_order_line',
        'unit' => 'kg',
        'unit_cost' => '1.0000',
        'total_cost' => $allocatedCost,
        'currency' => $currency,
        'exchange_rate' => $exchangeRate,
        'received_at' => CarbonImmutable::parse($closedAtUtc ?? '2026-11-01 12:00:00', 'UTC'),
    ]);

    return ButcheryOrderLine::create([
        'order_id' => $order->id,
        'cut_product_id' => $cut->id,
        'expected_yield_percent' => '80.00',
        'expected_weight_kg' => '8.000',
        'actual_weight_kg' => $actualWeightKg,
        'reference_price_per_kg' => '6.5000',
        'allocated_cost' => $allocatedCost,
        'deviation_percent' => '0.00',
        'output_batch_id' => $outputBatch->id,
    ]);
}

// ---------------------------------------------------------------------------
// BR-28 / BR-12 / BR-13: margen realizado con el costo asignado del caso dorado.
// ---------------------------------------------------------------------------

it('calcula el margen del caso dorado de BR-13 con el costo asignado de BR-12 [BR-28][BR-12][BR-13]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $ctx = cutMarginGoldenCase($admin);
    $filete = $ctx['cuts']['Filete de pechuga'];

    // 4,800 kg de filete al precio detal de US$ 6,50/kg = US$ 31,20 (exento: ingreso neto de IVA).
    cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '4.800'],
    ], [['payment_method_id' => PaymentMethod::where('code', 'cash_ves')->firstOrFail()->id, 'amount' => '6240.00']]);

    $report = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['rows'])->toHaveCount(1);

    $row = $report['rows'][0];

    expect($row['product_name'])->toBe('Filete de pechuga')
        ->and($row['product_type'])->toBe(ProductType::Derived->value)
        ->and($row['quantity'])->toBe('4.800')
        // BR-28: margen = precio de venta (neto de IVA) − costo asignado de BR-12.
        ->and($row['revenue_usd'])->toBe('31.20')
        ->and($row['revenue_ves'])->toBe('6240.00')
        ->and($row['cost_usd'])->toBe('24.57')
        ->and($row['margin_usd'])->toBe('6.63')
        ->and($row['margin_percent'])->toBe('21.25')
        // BR-01: precio y costo por kg son unitarios, con 4 decimales.
        ->and($row['avg_price_usd'])->toBe('6.5000')
        ->and($row['avg_cost_usd'])->toBe('5.1188')
        ->and($row['margin_bar'])->toBe(21)
        ->and($row['has_incomplete_cost'])->toBeFalse()
        ->and($report['totals']['products'])->toBe(1)
        ->and($report['totals']['margin_usd'])->toBe('6.63')
        ->and($report['totals']['margin_percent'])->toBe('21.25');
});

// ---------------------------------------------------------------------------
// BR-28 / BR-04: ingreso neto de IVA y filtro por tipo de producto.
// ---------------------------------------------------------------------------

it('usa el ingreso neto de IVA y filtra por tipo de producto [BR-28][BR-04]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $ctx = cutMarginGoldenCase($admin);
    $filete = $ctx['cuts']['Filete de pechuga'];

    $jamon = cutMarginResaleProduct('Jamón cocido', '10.0000');
    cutMarginBatch($admin, $jamon, 'L-8101', '6.0000', '600.00', '100.000');

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // 1 kg de filete exento: US$ 6,50 (Bs 1.300,00). Costo: 24,57 × 1 / 4,8 = 5,12.
    cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '1300.00']]);

    // 1 kg de jamón gravado: base US$ 10,00 + IVA 16 % (Bs 320,00) = total Bs 2.320,00.
    $jamonSale = cutMarginSale($admin, $sessionId, '2026-12-04T16:00:00Z', [
        ['product_id' => $jamon->id, 'quantity' => '1.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '2320.00']]);

    $jamonLine = $jamonSale->lines()->firstOrFail();
    expect((string) $jamonLine->line_subtotal_usd)->toBe('10.00')
        ->and((string) $jamonSale->tax_total_usd)->toBe('1.60');

    $range = DateRange::forLocalDates('2026-12-04', '2026-12-04');

    // Por defecto la pestaña realizada muestra solo derivados (cortes).
    $derived = app(CutMarginReportQuery::class)->execute($range);

    expect($derived['product_type'])->toBe(ProductType::Derived->value)
        ->and(array_column($derived['rows'], 'product_name'))->toBe(['Filete de pechuga'])
        ->and($derived['rows'][0]['revenue_usd'])->toBe('6.50')
        ->and($derived['rows'][0]['cost_usd'])->toBe('5.12');

    // «Todos» incluye reventa, con el ingreso sin IVA (el IVA no es margen).
    $all = app(CutMarginReportQuery::class)->execute($range, null);

    expect(array_column($all['rows'], 'product_name'))->toBe(['Jamón cocido', 'Filete de pechuga'])
        ->and($all['rows'][0]['revenue_usd'])->toBe('10.00')
        ->and($all['rows'][0]['revenue_ves'])->toBe('2000.00')
        ->and($all['rows'][0]['cost_usd'])->toBe('6.00')
        ->and($all['rows'][0]['margin_usd'])->toBe('4.00')
        ->and($all['rows'][0]['margin_percent'])->toBe('40.00')
        ->and($all['totals']['products'])->toBe(2);
});

// ---------------------------------------------------------------------------
// BR-28 / DEC-08: la devolución se atribuye a su venta, aunque sea de otro mes.
// ---------------------------------------------------------------------------

it('atribuye a su venta una devolución parcial registrada en otro mes sin mover el margen del período [BR-28][DEC-08]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $ctx = cutMarginGoldenCase($admin);
    $filete = $ctx['cuts']['Filete de pechuga'];

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Venta de noviembre: 2,000 kg × US$ 6,50 = US$ 13,00. Costo: 24,57 × 2 / 4,8 = 10,24.
    $sale = cutMarginSale($admin, $sessionId, '2026-11-20T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '2.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '2600.00']]);

    expect((string) $sale->lines()->firstOrFail()->cost_total)->toBe('10.24');

    // La devolución se registra en diciembre, sobre la venta de noviembre (DEC-08).
    cutMarginReturn($admin, $sale, '2026-12-10T15:00:00Z', [
        ['sale_line_id' => $sale->lines()->firstOrFail()->id, 'quantity' => '0.500', 'restock' => true],
    ]);

    $november = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));

    expect($november['rows'])->toHaveCount(1)
        ->and($november['rows'][0]['quantity'])->toBe('1.500')
        // Ingreso devuelto: 13,00 × 0,5 / 2 = 3,25 (neto de IVA, de la base de la venta).
        ->and($november['rows'][0]['revenue_usd'])->toBe('9.75')
        ->and($november['rows'][0]['revenue_ves'])->toBe('1950.00')
        // Costo devuelto: 10,24 × 0,5 / 2 = 2,56.
        ->and($november['rows'][0]['cost_usd'])->toBe('7.68')
        ->and($november['rows'][0]['margin_usd'])->toBe('2.07')
        ->and($november['rows'][0]['margin_percent'])->toBe('21.23');

    // El período de la devolución no gana ingresos ni margen por una venta de otro mes.
    $december = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-12-01', '2026-12-31'));

    expect($december['rows'])->toBe([])
        ->and($december['totals']['margin_usd'])->toBe('0.00');
});

it('deja el margen en cero exacto cuando se devuelve el 100 % de la línea [BR-28][DEC-08]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $ctx = cutMarginGoldenCase($admin);
    $filete = $ctx['cuts']['Filete de pechuga'];

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // 1,000 kg × US$ 6,50 = US$ 6,50. Costo: 24,57 × 1 / 4,8 = 5,12.
    $sale = cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '1.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '1300.00']]);

    $lineId = $sale->lines()->firstOrFail()->id;

    // Dos devoluciones parciales: el redondeo telescópico deja el residuo en la última (C9).
    cutMarginReturn($admin, $sale, '2026-12-10T15:00:00Z', [
        ['sale_line_id' => $lineId, 'quantity' => '0.300', 'restock' => true],
    ]);
    cutMarginReturn($admin, $sale, '2026-12-11T15:00:00Z', [
        ['sale_line_id' => $lineId, 'quantity' => '0.700', 'restock' => true],
    ]);

    $report = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['rows'])->toHaveCount(1)
        ->and($report['rows'][0]['quantity'])->toBe('0.000')
        ->and($report['rows'][0]['revenue_usd'])->toBe('0.00')
        ->and($report['rows'][0]['revenue_ves'])->toBe('0.00')
        ->and($report['rows'][0]['cost_usd'])->toBe('0.00')
        ->and($report['rows'][0]['margin_usd'])->toBe('0.00')
        // Sin ingreso no hay porcentaje: null, no cero inventado.
        ->and($report['rows'][0]['margin_percent'])->toBeNull()
        ->and($report['rows'][0]['avg_price_usd'])->toBeNull()
        ->and($report['rows'][0]['avg_cost_usd'])->toBeNull()
        ->and($report['rows'][0]['margin_bar'])->toBe(0);
});

// ---------------------------------------------------------------------------
// C9 / C13: lote comprado en VES convertido a USD con la tasa del lote.
// ---------------------------------------------------------------------------

it('convierte a USD el costo de un lote comprado en VES con la tasa de su lote [BR-28][C9][C13]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $costilla = cutMarginDerivedProduct('Costilla de cerdo', '3.0000', '92001');

    // Lote comprado en Bs: 10 kg por Bs 4.000,00 (Bs 400,00/kg) a la tasa de Bs 200,00 por dólar.
    cutMarginBatch($admin, $costilla, 'L-8201', '400.0000', '4000.00', '10.000', 'VES', '200.00');

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // 2 kg × US$ 3,00 = US$ 6,00 (Bs 1.200,00). Costo del kardex: Bs 800,00 = US$ 4,00.
    $sale = cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $costilla->id, 'quantity' => '2.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '1200.00']]);

    // El monto crudo de la línea está en Bs: usarlo como dólares mezclaría monedas (C9/C13).
    expect((string) $sale->lines()->firstOrFail()->cost_total)->toBe('800.00');

    $report = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['rows'][0]['revenue_usd'])->toBe('6.00')
        ->and($report['rows'][0]['cost_usd'])->toBe('4.00')
        ->and($report['rows'][0]['margin_usd'])->toBe('2.00')
        ->and($report['rows'][0]['margin_percent'])->toBe('33.33')
        ->and($report['rows'][0]['avg_cost_usd'])->toBe('2.0000')
        ->and($report['rows'][0]['has_incomplete_cost'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// BR-17 / DEC-04: costo incompleto en una venta offline sin lote.
// ---------------------------------------------------------------------------

it('marca el costo incompleto de una venta offline sin lote [BR-28][BR-17]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $alas = cutMarginDerivedProduct('Alas', '3.5000', '93001');

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Venta offline de un producto sin lote: se cobra, con ajuste de inventario pendiente y costo 0.
    $sale = cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $alas->id, 'quantity' => '2.000'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '1400.00']], [
        'created_offline' => true,
    ]);

    expect($sale->needs_inventory_adjustment)->toBeTrue()
        ->and((string) $sale->lines()->firstOrFail()->cost_total)->toBe('0.00');

    $report = app(CutMarginReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['rows'][0]['product_name'])->toBe('Alas')
        ->and($report['rows'][0]['has_incomplete_cost'])->toBeTrue()
        ->and($report['rows'][0]['revenue_usd'])->toBe('7.00')
        ->and($report['rows'][0]['cost_usd'])->toBe('0.00')
        ->and($report['rows'][0]['margin_usd'])->toBe('7.00')
        ->and($report['totals']['incomplete_products'])->toBe(1);
});

// ---------------------------------------------------------------------------
// BR-28 / BR-04 / BR-02 / BR-12: pestaña «Referencia de catálogo».
// ---------------------------------------------------------------------------

it('normaliza el precio detal en VES a la tasa vigente y toma el último despiece cerrado [BR-28][BR-04][BR-02][BR-12]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);

    $chicken = createRawMaterial();
    $filete = createCut('Filete de pechuga');
    $filete->forceFill(['plu_code' => '94001'])->save();

    // Precio detal vigente fijado en Bs: Bs 1.600,00/kg = US$ 8,00/kg a la tasa vigente (Bs 200,00).
    ProductPrice::create([
        'product_id' => $filete->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '1600.0000',
        'currency' => 'VES',
    ]);

    // Despiece anterior (irrelevante) y el último cerrado, que es el que debe aportar el costo.
    cutMarginOrderLine($admin, $chicken, $filete, 'closed', '2026-11-01T15:00:00Z', '12.00', '4.000');
    cutMarginOrderLine($admin, $chicken, $filete, 'closed', '2026-11-20T15:00:00Z', '24.57', '4.800');

    // Una orden abierta con un costo imposible: nunca se toma (BR-12 exige despiece cerrado).
    cutMarginOrderLine($admin, $chicken, $filete, 'open', null, '1.00', '1.000');

    $report = app(CatalogReferenceMarginQuery::class)->execute();

    expect($report['rows'])->toHaveCount(1);

    $row = $report['rows'][0];

    expect($row['product_name'])->toBe('Filete de pechuga')
        ->and($row['price_amount'])->toBe('1600.0000')
        ->and($row['price_currency'])->toBe('VES')
        ->and($row['price_usd'])->toBe('8.0000')
        // 24,57 / 4,800 kg = 5,1188 por kg, del despiece cerrado más reciente.
        ->and($row['cost_usd'])->toBe('5.1188')
        ->and($row['margin_usd'])->toBe('2.8812')
        ->and($row['margin_percent'])->toBe('36.02')
        ->and($row['closed_at_local'])->toBe('20/11/2026')
        ->and($row['missing_price'])->toBeFalse()
        ->and($row['missing_cost'])->toBeFalse()
        ->and($report['totals']['products'])->toBe(1)
        ->and($report['totals']['covered'])->toBe(1)
        ->and($report['totals']['coverage_percent'])->toBe('100.00')
        ->and($report['totals']['margin_percent'])->toBe('36.02');
});

it('muestra «—» cuando falta el precio detal o el despiece cerrado, sin asumir cero [BR-28]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);

    $chicken = createRawMaterial();

    // Con precio detal pero sin despiece cerrado.
    $sinDespiece = cutMarginDerivedProduct('Muslo', '3.8000', '95001');

    // Con despiece cerrado pero sin precio detal.
    $sinPrecio = createCut('Alas');
    $sinPrecio->forceFill(['plu_code' => '95002'])->save();
    cutMarginOrderLine($admin, $chicken, $sinPrecio, 'closed', '2026-11-20T15:00:00Z', '5.51', '2.000');

    $report = app(CatalogReferenceMarginQuery::class)->execute();

    $byName = collect($report['rows'])->keyBy('product_name');

    expect($report['rows'])->toHaveCount(2)
        ->and($byName['Muslo']['price_usd'])->toBe('3.8000')
        ->and($byName['Muslo']['cost_usd'])->toBeNull()
        ->and($byName['Muslo']['margin_usd'])->toBeNull()
        ->and($byName['Muslo']['margin_percent'])->toBeNull()
        ->and($byName['Muslo']['missing_cost'])->toBeTrue()
        ->and($byName['Alas']['price_usd'])->toBeNull()
        ->and($byName['Alas']['cost_usd'])->toBe('2.7550')
        ->and($byName['Alas']['margin_usd'])->toBeNull()
        ->and($byName['Alas']['missing_price'])->toBeTrue()
        // Sin precio ni costo no se asume nada: la fila no entra en los totales.
        ->and($report['totals']['products'])->toBe(2)
        ->and($report['totals']['covered'])->toBe(0)
        ->and($report['totals']['coverage_percent'])->toBe('0.00')
        ->and($report['totals']['margin_percent'])->toBeNull();

    $this->actingAs($admin);

    Livewire::test(CutMarginReport::class)
        ->set('tab', 'catalog')
        ->assertSee('Referencia de catálogo')
        ->assertSee('Sin despiece cerrado')
        ->assertSee('Sin precio detal');
});

// ---------------------------------------------------------------------------
// C14 / DEC-04: autorización por permiso y exportación CSV de la pestaña activa.
// ---------------------------------------------------------------------------

it('autoriza el reporte de margen por corte solo con el permiso de reportes [BR-28][C14]', function () {
    $admin = cutMarginAdmin();

    $this->actingAs($admin);

    Livewire::test(CutMarginReport::class)
        ->assertOk()
        ->assertSee('Margen por corte')
        ->assertSee('Margen realizado');

    expect(CutMarginReport::getUrl())->toContain('/admin/reportes/margen-por-corte');

    $this->actingAs(cutMarginUser('cajero'));
    Livewire::test(CutMarginReport::class)->assertForbidden();

    $this->actingAs(cutMarginUser('carnicero'));
    Livewire::test(CutMarginReport::class)->assertForbidden();
});

it('exporta la pestaña activa a CSV con el prefijo del reporte [BR-28][DEC-04]', function () {
    $admin = cutMarginAdmin();
    cutMarginRate($admin);
    $sessionId = app(OpenCashSessionAction::class)->execute($admin->id)->id;

    $ctx = cutMarginGoldenCase($admin);
    $filete = $ctx['cuts']['Filete de pechuga'];

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    cutMarginSale($admin, $sessionId, '2026-12-04T15:00:00Z', [
        ['product_id' => $filete->id, 'quantity' => '4.800'],
    ], [['payment_method_id' => $cashVes->id, 'amount' => '6240.00']]);

    $this->actingAs($admin);

    Livewire::test(CutMarginReport::class)
        ->set('period', 'custom')
        ->set('customFrom', '2026-12-04')
        ->set('customTo', '2026-12-04')
        ->assertSee('Filete de pechuga')
        ->assertSee('Margen del período');

    $page = new CutMarginReport;
    $page->period = 'custom';
    $page->customFrom = '2026-12-04';
    $page->customTo = '2026-12-04';

    $response = $page->downloadCsv();
    $callback = $response->getCallback();

    expect($response->headers->get('content-disposition'))
        ->toContain('margen-por-corte-2026-12-04-2026-12-04.csv');

    ob_start();
    $callback();
    $csv = (string) ob_get_clean();

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('Cantidad vendida')
        ->and($csv)->toContain('Filete de pechuga')
        ->and($csv)->toContain('31,20')
        ->and($csv)->toContain('6,63');

    // Con la pestaña de referencia activa se exporta la de catálogo, no la realizada.
    $catalogPage = new CutMarginReport;
    $catalogPage->tab = 'catalog';

    $catalogResponse = $catalogPage->downloadCsv();
    $catalogCallback = $catalogResponse->getCallback();

    ob_start();
    $catalogCallback();
    $catalogCsv = (string) ob_get_clean();

    expect($catalogCsv)->toContain('Último costo USD')
        ->and($catalogCsv)->toContain('Precio detal');
});
