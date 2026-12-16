<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\MovementType;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Queries\ValuedInventoryReportQuery;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\Models\Setting;
use App\Filament\Pages\Reports\ValuedInventoryReport;
use App\Models\User;
use App\Support\DisplayTimezone;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;

require_once __DIR__.'/../Filament/Support/inventoryScreenHelpers.php';

uses(RefreshDatabase::class);

// M6 6.4 · BR-14, BR-15, BR-17, DEC-06: reporte de inventario valorizado. Hoy = 23/11/2026.

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    Filament::setCurrentPanel('admin');
    Carbon::setTestNow('2026-11-23 15:00:00');
});

afterEach(fn () => Carbon::setTestNow());

// ---------------------------------------------------------------------------
// Fixtures: lotes ficticios con su entrada inicial en el kardex.
// ---------------------------------------------------------------------------

function valuedInventoryAdmin(): User
{
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    return $admin;
}

function valuedInventoryUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());

    return $user;
}

/**
 * Lote con su entrada inicial (`purchase_in`): el valor del lote es `batches.total_cost` más los
 * ajustes de sus movimientos posteriores (misma regla que `InventoryOverview::valueByCurrency`).
 */
function valuedLot(
    Product $product,
    string $code,
    string $kg,
    string $totalCost,
    string $unitCost,
    ?string $expiresAt = null,
    string $currency = 'USD',
    ?string $exchangeRate = '1.00',
): Batch {
    $batch = Batch::factory()->create([
        'code' => $code,
        'product_id' => $product->id,
        'total_cost' => $totalCost,
        'unit_cost' => $unitCost,
        'currency' => $currency,
        'exchange_rate' => $exchangeRate,
        'expires_at' => $expiresAt,
        'received_at' => '2026-11-01 12:00:00',
    ]);

    invScreenMove($batch, MovementType::PurchaseIn, $kg, $totalCost, $unitCost, '2026-11-01 12:00:00');

    return $batch;
}

/**
 * Escenario de valorización:
 *   Pollo entero (materia prima): L-0001 en USD 60,000 kg / 60,00 y L-0002 en Bs a tasa 200
 *     20,000 kg / 600,00 Bs (3,00 USD).
 *   Costilla (derivado): L-0003 10,000 kg / 40,00 por vencer el 25/11, L-0004 5,000 kg / 20,00
 *     vencido el 20/11 y L-0005 en Bs a tasa 200 10,000 kg / 401,00 Bs (2,005 USD).
 *   Mortadela (reventa): L-0006 5,000 kg / 250,00 Bs SIN tasa (no se normaliza).
 *   Muslo (derivado): L-0007 con saldo negativo -1,000 kg (BR-17, fuera del valor).
 *   Jamón (reventa por pieza): L-0008 4,000 piezas / 8,00.
 *
 * @return array<string, Batch>
 */
function valuedInventoryScenario(): array
{
    $pollo = invScreenProduct('Pollo entero', ProductType::RawMaterial);
    $costilla = invScreenProduct('Costilla', ProductType::Derived);
    $mortadela = invScreenProduct('Mortadela', ProductType::Resale);
    $muslo = invScreenProduct('Muslo', ProductType::Derived);

    $jamon = Product::create([
        'name' => 'Jamón',
        'product_type' => ProductType::Resale->value,
        'unit' => 'piece',
        'product_category' => 'charcuteria',
        'tax_rate' => 16,
        'is_tax_exempt' => false,
        'active' => true,
    ]);

    $l0001 = valuedLot($pollo, 'L-0001', '100.000', '100.00', '1.0000');
    invScreenMove($l0001, MovementType::SaleOut, '-40.000', '-40.00', '1.0000', '2026-11-05 15:00:00');

    $l0002 = valuedLot($pollo, 'L-0002', '20.000', '600.00', '30.0000', null, 'VES', '200.00');

    $l0003 = valuedLot($costilla, 'L-0003', '10.000', '40.00', '4.0000', '2026-11-25 00:00:00');
    $l0004 = valuedLot($costilla, 'L-0004', '5.000', '20.00', '4.0000', '2026-11-20 00:00:00');
    $l0005 = valuedLot($costilla, 'L-0005', '10.000', '401.00', '40.1000', null, 'VES', '200.00');

    $l0006 = valuedLot($mortadela, 'L-0006', '5.000', '250.00', '50.0000', null, 'VES', null);

    $l0007 = valuedLot($muslo, 'L-0007', '2.000', '10.00', '5.0000');
    invScreenMove($l0007, MovementType::SaleOut, '-3.000', '-15.00', '5.0000', '2026-11-10 15:00:00');

    $l0008 = valuedLot($jamon, 'L-0008', '4.000', '8.00', '2.0000');

    return compact('l0001', 'l0002', 'l0003', 'l0004', 'l0005', 'l0006', 'l0007', 'l0008');
}

/**
 * Escenario de mermas de noviembre: un lote en USD y otro en Bs a tasa 200, con una merma de
 * octubre (31/10 23:00 en Caracas = 01/11 03:00 UTC) que no debe contar.
 *
 * @return array<string, Batch>
 */
function valuedInventoryShrinkageScenario(): array
{
    $pollo = invScreenProduct('Pollo entero', ProductType::RawMaterial);

    $usd = valuedLot($pollo, 'L-0101', '100.000', '100.00', '1.0000');
    invScreenMove($usd, MovementType::ShrinkageDehydration, '-1.500', '-1.50', '1.0000', '2026-11-10 15:00:00', 'Secado');
    invScreenMove($usd, MovementType::ShrinkageSlicing, '-2.000', '-2.00', '1.0000', '2026-11-11 15:00:00', 'Rebanado');
    invScreenMove($usd, MovementType::ShrinkageExpiry, '-0.500', '-0.50', '1.0000', '2026-11-12 15:00:00', 'Vencido');
    invScreenMove($usd, MovementType::ShrinkageConfiscation, '-0.250', '-0.25', '1.0000', '2026-11-12 16:00:00', 'Decomiso');
    invScreenMove($usd, MovementType::CountAdjustment, '-1.000', '-1.00', '1.0000', '2026-11-13 15:00:00', 'Conteo');
    invScreenMove($usd, MovementType::CountAdjustment, '4.000', '0.00', '1.0000', '2026-11-13 16:00:00', 'Sobrante');
    // 31/10 23:00 en Caracas = 01/11 03:00 UTC: es octubre para la oficina, no cuenta en noviembre.
    invScreenMove($usd, MovementType::ShrinkageSlicing, '-7.000', '-7.00', '1.0000', '2026-11-01 03:00:00', 'Rebanado');

    $ves = valuedLot($pollo, 'L-0102', '20.000', '600.00', '30.0000', null, 'VES', '200.00');
    invScreenMove($ves, MovementType::ShrinkageDehydration, '-2.000', '-60.00', '30.0000', '2026-11-14 15:00:00', 'Secado');

    return compact('usd', 'ves');
}

/**
 * Filas de producto indexadas por nombre.
 *
 * @param  array{rows: list<array<string, mixed>>}  $report
 * @return Collection<string, array<string, mixed>>
 */
function valuedRowsByName(array $report): Collection
{
    return collect($report['rows'])->keyBy('name');
}

/**
 * Desglose por moneda de una fila de producto, indexado por moneda.
 *
 * @param  array<string, mixed>  $row
 * @return Collection<string, array<string, mixed>>
 */
function valuedCurrencyBreakdown(array $row): Collection
{
    return collect($row['currency_breakdown'])->keyBy('currency');
}

// ---------------------------------------------------------------------------
// BR-14 / DEC-06 / C9: valorización al costo de los lotes vivos, sin mezclar monedas.
// ---------------------------------------------------------------------------

it('valora los lotes vivos en su propia moneda sin mezclar dólares y bolívares [BR-14][DEC-06][C9]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $rows = valuedRowsByName($report);

    // El desglose por moneda tal como está guardado: USD 128,00 y Bs 1.251,00, nunca sumados.
    expect($report['totals']['value_by_currency']['USD'])->toBe('128.00')
        ->and($report['totals']['value_by_currency']['VES'])->toBe('1251.00');

    $pollo = $rows['Pollo entero'];
    $polloCurrencies = valuedCurrencyBreakdown($pollo);

    expect($pollo['active_batches'])->toBe(2)
        ->and($pollo['stock'])->toBe('80.000')
        ->and($polloCurrencies['USD']['stock'])->toBe('60.000')
        ->and($polloCurrencies['USD']['value'])->toBe('60.00')
        ->and($polloCurrencies['USD']['avg_cost'])->toBe('1.0000')
        ->and($polloCurrencies['VES']['stock'])->toBe('20.000')
        ->and($polloCurrencies['VES']['value'])->toBe('600.00')
        ->and($polloCurrencies['VES']['avg_cost'])->toBe('30.0000');

    // Un lote vacío (L-0006 no aplica aquí) y el lote con saldo negativo quedan fuera del valor.
    expect(collect($report['rows'])->pluck('name'))->not->toContain('Muslo');
});

it('normaliza a USD cada lote con la tasa con la que se compró [BR-14][C13][DEC-06]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $rows = valuedRowsByName($report);

    // 600,00 Bs a tasa 200 = 3,00 USD; el lote en USD ya está en dólares.
    expect(valuedCurrencyBreakdown($rows['Pollo entero'])['VES']['value_usd'])->toBe('3.00')
        ->and(valuedCurrencyBreakdown($rows['Pollo entero'])['USD']['value_usd'])->toBe('60.00')
        ->and($rows['Pollo entero']['normalized_usd'])->toBe('63.00');

    // 401,00 Bs a tasa 200 = 2,005 USD, redondeado half-up una sola vez al centavo.
    expect(valuedCurrencyBreakdown($rows['Costilla'])['VES']['value_usd'])->toBe('2.01');

    // 60,00 + 2,005 + 60,00 + 8,00 = 133,005 USD → 133,01 (el lote sin tasa queda fuera).
    expect($report['totals']['normalized_usd'])->toBe('133.01')
        ->and($report['totals']['value_by_currency']['VES'])->toBe('1251.00');
});

it('informa y marca el lote en bolívares sin tasa sin inventarle una tasa [BR-14][C13]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $mortadela = valuedRowsByName($report)['Mortadela'];
    $ves = valuedCurrencyBreakdown($mortadela)['VES'];

    expect($ves['value'])->toBe('250.00')
        ->and($ves['value_usd'])->toBeNull()
        ->and($ves['normalized'])->toBeFalse()
        ->and($mortadela['normalized'])->toBeFalse()
        ->and($mortadela['normalized_usd'])->toBeNull()
        ->and($mortadela['avg_cost_usd'])->toBeNull()
        ->and($report['totals']['normalized'])->toBeFalse()
        ->and($report['totals']['unnormalized_products'])->toBe(1);
});

// ---------------------------------------------------------------------------
// BR-14 / DEC-06: agrupación por producto, por moneda del lote y por tipo de producto.
// ---------------------------------------------------------------------------

it('agrupa por producto y moneda del lote y resume por tipo de producto [BR-14][DEC-06]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $rows = valuedRowsByName($report);

    expect($report['rows'])->toHaveCount(4)
        ->and($rows)->toHaveKeys(['Pollo entero', 'Costilla', 'Mortadela', 'Jamón'])
        ->and($rows['Costilla']['product_type'])->toBe('derived')
        ->and($rows['Costilla']['product_type_label'])->toBe('Derivado')
        ->and($rows['Costilla']['unit'])->toBe('kg')
        ->and($rows['Costilla']['active_batches'])->toBe(3)
        ->and($rows['Jamón']['unit'])->toBe('piece')
        ->and($rows['Jamón']['stock'])->toBe('4.000');

    $types = collect($report['types'])->keyBy('type');

    expect($report['types'])->toHaveCount(3)
        ->and($types['raw_material']['label'])->toBe('Materia prima')
        ->and($types['derived']['label'])->toBe('Derivado')
        ->and($types['resale']['label'])->toBe('Reventa');

    expect($types['raw_material']['product_count'])->toBe(1)
        ->and($types['raw_material']['active_batches'])->toBe(2)
        ->and($types['raw_material']['stock_by_unit']['kg'])->toBe('80.000')
        ->and($types['raw_material']['value_by_currency']['USD'])->toBe('60.00')
        ->and($types['raw_material']['value_by_currency']['VES'])->toBe('600.00')
        ->and($types['raw_material']['normalized_usd'])->toBe('63.00');

    expect($types['derived']['product_count'])->toBe(1)
        ->and($types['derived']['stock_by_unit']['kg'])->toBe('25.000')
        ->and($types['derived']['value_by_currency']['USD'])->toBe('60.00')
        ->and($types['derived']['value_by_currency']['VES'])->toBe('401.00')
        ->and($types['derived']['normalized_usd'])->toBe('62.01');

    expect($types['resale']['product_count'])->toBe(2)
        ->and($types['resale']['stock_by_unit']['kg'])->toBe('5.000')
        ->and($types['resale']['stock_by_unit']['piece'])->toBe('4.000')
        ->and($types['resale']['value_by_currency']['USD'])->toBe('8.00')
        ->and($types['resale']['value_by_currency']['VES'])->toBe('250.00')
        ->and($types['resale']['normalized_usd'])->toBe('8.00')
        ->and($types['resale']['normalized'])->toBeFalse();

    // Totales del inventario: lotes activos y stock separado por unidad (kg y piezas no se suman).
    expect($report['totals']['active_batches'])->toBe(7)
        ->and($report['totals']['stock_by_unit']['kg'])->toBe('110.000')
        ->and($report['totals']['stock_by_unit']['piece'])->toBe('4.000');
});

it('calcula el costo promedio ponderado exacto sobre el valor normalizado [BR-14][C9]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $rows = valuedRowsByName($report);

    // 63,00 USD / 80,000 kg: promedio ponderado sobre el valor normalizado, no promedio de 1,00 y 30,00.
    expect($rows['Pollo entero']['avg_cost_usd'])->toBe('0.7875');

    // 62,005 USD / 25,000 kg = 2,4802 (se redondea una sola vez a 4 decimales).
    expect($rows['Costilla']['avg_cost_usd'])->toBe('2.4802');

    // 8,00 USD / 4,000 piezas.
    expect($rows['Jamón']['avg_cost_usd'])->toBe('2.0000');
});

// ---------------------------------------------------------------------------
// BR-14 / BR-15 / DEC-09: vencimientos de los lotes vivos y saldos negativos (BR-17).
// ---------------------------------------------------------------------------

it('cuenta los lotes por vencer y vencidos con el umbral configurado [BR-14][BR-15][DEC-09]', function () {
    valuedInventoryScenario();

    $query = app(ValuedInventoryReportQuery::class);
    $range = DateRange::forLocalDates('2026-11-01', '2026-11-30');
    $report = $query->execute($range);

    // Por defecto 3 días: L-0003 vence el 25/11 (por vencer) y L-0004 venció el 20/11.
    expect($report['expiry_alert_days'])->toBe(3)
        ->and($report['totals']['expiring_batches'])->toBe(1)
        ->and($report['totals']['expired_batches'])->toBe(1)
        ->and(valuedRowsByName($report)['Costilla']['expiring_batches'])->toBe(1)
        ->and(valuedRowsByName($report)['Costilla']['expired_batches'])->toBe(1);

    // Un lote que vence a 5 días entra solo cuando el umbral configurado lo alcanza (C6).
    $resale = invScreenProduct('Queso', ProductType::Resale);
    valuedLot($resale, 'L-0009', '2.000', '10.00', '5.0000', '2026-11-28 00:00:00');

    expect($query->execute($range)['totals']['expiring_batches'])->toBe(1);

    Setting::query()->where('key', 'inventory.expiry_alert_days')->update(['value' => '5']);

    expect($query->execute($range)['totals']['expiring_batches'])->toBe(2);
});

it('no marca como vencido un lote que vence hoy en Caracas entre las 20:00 y las 24:00 [BR-14][BR-15][C13]', function () {
    valuedInventoryScenario();

    // 21:00 del 23/11 en Caracas = 01:00 UTC del 24/11: la fecha UTC ya avanzó un día.
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23 21:00:00', DisplayTimezone::CARACAS));

    $resale = invScreenProduct('Queso', ProductType::Resale);
    valuedLot($resale, 'L-HOY', '2.000', '10.00', '5.0000', '2026-11-23 00:00:00');

    $rows = valuedRowsByName(app(ValuedInventoryReportQuery::class)
        ->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30')));

    // BR-14: el lote que vence hoy todavía no venció al final del día de Caracas.
    expect($rows['Queso']['expiring_batches'])->toBe(1)
        ->and($rows['Queso']['expired_batches'])->toBe(0)
        // Preservado: el del 20/11 sigue vencido y el del 25/11 sigue por vencer.
        ->and($rows['Costilla']['expired_batches'])->toBe(1)
        ->and($rows['Costilla']['expiring_batches'])->toBe(1);
});

it('informa aparte los saldos negativos sin sumarlos al valor del inventario [BR-17]', function () {
    valuedInventoryScenario();

    $report = app(ValuedInventoryReportQuery::class)->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));

    expect($report['negative_balances'])->toHaveCount(1);

    $negative = $report['negative_balances'][0];

    expect($negative['batch_code'])->toBe('L-0007')
        ->and($negative['product_name'])->toBe('Muslo')
        ->and($negative['product_type'])->toBe('derived')
        ->and($negative['unit'])->toBe('kg')
        ->and($negative['currency'])->toBe('USD')
        ->and($negative['balance'])->toBe('-1.000')
        // El lote vale -5,00 y no resta del valor: el inventario se informa en positivo.
        ->and($report['totals']['value_by_currency']['USD'])->toBe('128.00')
        ->and($report['totals']['normalized_usd'])->toBe('133.01');
});

// ---------------------------------------------------------------------------
// BR-15 / C13: resumen de mermas del período elegido, por tipo, en kg y al costo.
// ---------------------------------------------------------------------------

it('resume las mermas del período por tipo en kg y valor al costo normalizado [BR-15][BR-17][C13]', function () {
    valuedInventoryShrinkageScenario();

    $query = app(ValuedInventoryReportQuery::class);
    $report = $query->execute(DateRange::forLocalDates('2026-11-01', '2026-11-30'));
    $types = collect($report['shrinkage']['types'])->keyBy('key');

    expect($report['shrinkage']['types'])->toHaveCount(4)
        ->and($types['dehydration']['label'])->toBe('Deshidratación')
        ->and($types['slicing']['label'])->toBe('Rebanado')
        ->and($types['expiry']['label'])->toBe('Vencimiento y decomiso')
        ->and($types['count']['label'])->toBe('Ajuste por conteo negativo');

    // Deshidratación: 1,500 kg en USD (1,50 USD) + 2,000 kg en Bs a tasa 200 (60,00 Bs = 0,30 USD).
    expect($types['dehydration']['kg'])->toBe('3.500')
        ->and($types['dehydration']['value_by_currency']['USD'])->toBe('1.50')
        ->and($types['dehydration']['value_by_currency']['VES'])->toBe('60.00')
        ->and($types['dehydration']['normalized_usd'])->toBe('1.80');

    // Rebanado: la merma del 31/10 en Caracas queda fuera del período de noviembre (C13).
    expect($types['slicing']['kg'])->toBe('2.000')
        ->and($types['slicing']['normalized_usd'])->toBe('2.00');

    // Vencimiento y decomiso se resumen juntos; el ajuste por conteo cuenta solo si es negativo.
    expect($types['expiry']['kg'])->toBe('0.750')
        ->and($types['expiry']['normalized_usd'])->toBe('0.75')
        ->and($types['count']['kg'])->toBe('1.000')
        ->and($types['count']['normalized_usd'])->toBe('1.00');

    expect($report['shrinkage']['total']['kg'])->toBe('7.250')
        ->and($report['shrinkage']['total']['value_by_currency']['USD'])->toBe('5.25')
        ->and($report['shrinkage']['total']['value_by_currency']['VES'])->toBe('60.00')
        ->and($report['shrinkage']['total']['normalized_usd'])->toBe('5.55');

    // El período afecta las mermas y nunca la valorización del inventario.
    $narrow = $query->execute(DateRange::forLocalDates('2026-11-10', '2026-11-12'));
    $narrowTypes = collect($narrow['shrinkage']['types'])->keyBy('key');

    expect($narrowTypes['dehydration']['kg'])->toBe('1.500')
        ->and($narrowTypes['slicing']['kg'])->toBe('2.000')
        ->and($narrowTypes['expiry']['kg'])->toBe('0.750')
        ->and($narrowTypes['count']['kg'])->toBe('0.000')
        ->and($narrow['shrinkage']['total']['kg'])->toBe('4.250')
        ->and($narrow['totals']['normalized_usd'])->toBe($report['totals']['normalized_usd'])
        // El valor del lote ya descuenta sus mermas (600,00 − 60,00): la valorización no cambia con el período.
        ->and($narrow['totals']['value_by_currency']['VES'])->toBe('540.00')
        ->and($report['totals']['value_by_currency']['VES'])->toBe('540.00');
});

// ---------------------------------------------------------------------------
// C14 / DEC-04 / DEC-06: autorización por Policy, render de la pantalla y CSV.
// ---------------------------------------------------------------------------

it('autoriza el reporte de inventario valorizado solo con el permiso de reportes [BR-14][C14]', function () {
    $this->actingAs(valuedInventoryAdmin());

    Livewire::test(ValuedInventoryReport::class)
        ->assertOk()
        ->assertSee('Inventario valorizado')
        ->assertSee('Todos')
        ->assertSee('Materia prima')
        ->assertSee('Derivado')
        ->assertSee('Reventa');

    expect(ValuedInventoryReport::getUrl())->toContain('/admin/reportes/inventario-valorizado');

    $this->actingAs(valuedInventoryUser('cajero'));
    Livewire::test(ValuedInventoryReport::class)->assertForbidden();

    $this->actingAs(valuedInventoryUser('carnicero'));
    Livewire::test(ValuedInventoryReport::class)->assertForbidden();
});

it('renderiza la valorización, el resumen por tipo y las mermas del período [BR-14][BR-15][DEC-06]', function () {
    valuedInventoryScenario();

    $this->actingAs(valuedInventoryAdmin());

    Livewire::test(ValuedInventoryReport::class)
        ->assertOk()
        // KPI principal: valor normalizado a USD y el desglose por moneda debajo.
        ->assertSeeInOrder(['Valor normalizado', '$ 133,01'])
        ->assertSee('$ 128,00')
        ->assertSee('Bs 1.251,00')
        ->assertSeeInOrder(['Lotes activos', '7 lotes'])
        ->assertSeeInOrder(['Por vencer y vencidos', '1 por vencer', '1 vencido'])
        // La pantalla aclara que el período solo afecta las mermas.
        ->assertSee('El período afecta solo las mermas')
        // Detalle por producto con su costo promedio normalizado.
        ->assertSee('Pollo entero')
        ->assertSee('0,7875');
});

it('filtra el detalle por tipo de producto con el segmentado [DEC-06]', function () {
    valuedInventoryScenario();

    $this->actingAs(valuedInventoryAdmin());

    Livewire::test(ValuedInventoryReport::class)
        ->assertSee('Mortadela')
        ->set('tab', 'derived')
        ->assertSee('Costilla')
        ->assertDontSee('Mortadela')
        ->assertDontSee('Pollo entero')
        ->set('tab', 'resale')
        ->assertSee('Mortadela')
        ->assertSee('Jamón')
        ->assertDontSee('Costilla')
        ->set('tab', 'no-existe')
        ->assertSee('Pollo entero')
        ->assertSee('Costilla');
});

it('exporta la valorización a CSV con el prefijo del reporte [BR-14][DEC-04]', function () {
    valuedInventoryScenario();

    $this->actingAs(valuedInventoryAdmin());

    Livewire::test(ValuedInventoryReport::class)->assertOk();

    $page = new ValuedInventoryReport;
    $page->period = 'custom';
    $page->customFrom = '2026-11-01';
    $page->customTo = '2026-11-30';

    $response = $page->downloadCsv();
    $callback = $response->getCallback();

    expect($response->headers->get('content-disposition'))
        ->toContain('inventario-valorizado-2026-11-01-2026-11-30.csv');

    ob_start();
    $callback();
    $csv = (string) ob_get_clean();

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('Producto')
        ->and($csv)->toContain('Pollo entero')
        ->and($csv)->toContain('63,00')
        ->and($csv)->toContain('Mortadela')
        ->and($csv)->toContain('133,01');
});
