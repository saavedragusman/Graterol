<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CloseButcheryOrderAction;
use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Butchery\Actions\VoidButcheryOrderAction;
use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Butchery\Models\ButcheryTemplate;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Queries\ButcheryYieldReportQuery;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\Models\Setting;
use App\Filament\Pages\Reports\ButcheryYieldReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
    Filament::setCurrentPanel('admin');
});

// ---------------------------------------------------------------------------
// Fixtures del reporte de rendimiento (acciones reales de despiece de M3).
// ---------------------------------------------------------------------------

function butcheryYieldAdmin(): User
{
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    return $admin;
}

function butcheryYieldUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());

    return $user;
}

/**
 * Carnicero de la prueba: es un usuario con su nombre propio, porque el reporte agrupa
 * por `butchery_orders.butcher_id`.
 */
function butcheryYieldButcher(string $name): User
{
    $butcher = User::factory()->create(['name' => $name]);
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    return $butcher;
}

/**
 * Plantilla de despiece de la prueba con sus cortes y su precio de lista detal (BR-08: los %
 * de los cortes suman 100 junto con la merma esperada; el precio detal lo exige el cierre).
 *
 * @param  array<string, array{yield: string, price: string}>  $cuts
 * @return array{template: ButcheryTemplate, cuts: array<string, Product>}
 */
function butcheryYieldTemplate(User $user, Product $rawMaterial, string $shrinkage, array $cuts): array
{
    $products = [];
    $lines = [];

    foreach ($cuts as $name => $spec) {
        $product = createCut($name);

        ProductPrice::create([
            'product_id' => $product->id,
            'price_list' => PriceList::Detail->value,
            'amount' => $spec['price'],
            'currency' => 'USD',
        ]);

        $products[$name] = $product;
        $lines[] = ['cut_product_id' => $product->id, 'expected_yield_percent' => $spec['yield']];
    }

    $template = (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $rawMaterial->id,
        name: 'Plantilla '.$rawMaterial->name,
        expectedShrinkagePercent: $shrinkage,
        lines: $lines,
        createdByUserId: $user->id,
    );

    return ['template' => $template, 'cuts' => $products];
}

/**
 * Orden de despiece creada con las acciones reales de M3 y cerrada en el instante UTC indicado.
 * Sin `$actualByCut` queda abierta (no registra peso ni cierra).
 *
 * @param  array<string, Product>  $cutProducts
 * @param  array<string, string>|null  $actualByCut
 */
function butcheryYieldOrder(
    User $user,
    Product $rawMaterial,
    ButcheryTemplate $template,
    array $cutProducts,
    string $inputKg,
    string $totalCost,
    int $butcherId,
    string $occurredAtUtc,
    ?array $actualByCut = null,
): ButcheryOrder {
    test()->travelTo(CarbonImmutable::parse($occurredAtUtc));

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: random_int(100000, 900000000),
        productId: $rawMaterial->id,
        pieces: null,
        receivedWeightKg: $inputKg,
        totalCost: $totalCost,
        currency: 'USD',
        exchangeRate: '200.00',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: $inputKg,
        butcherId: $butcherId,
    );

    if ($actualByCut !== null) {
        foreach ($actualByCut as $name => $weight) {
            $line = ButcheryOrderLine::where('order_id', $order->id)
                ->where('cut_product_id', $cutProducts[$name]->id)
                ->firstOrFail();

            (new RegisterButcheryOutputWeightAction)->execute($line->id, $weight);
        }

        $order = (new CloseButcheryOrderAction)->execute($order->id, $user->id);
    }

    test()->travelBack();

    return $order;
}

/**
 * Escenario completo del reporte: dos materias primas, tres órdenes cerradas de pollo con dos
 * carniceros, una de cerdo, una abierta, una anulada y una cerrada fuera del período consultado.
 *
 * Pesos reales por orden (kg de salida):
 *   A (20,000 kg de entrada) → 19,400 kg: rendimiento real 97,00 %, plantilla 97,00 %.
 *   B (10,000 kg) → 9,000 kg: 90,00 %, con tres cortes sobre el umbral de 2 puntos.
 *   C (30,000 kg) → 27,900 kg: 93,00 %, sin cortes sobre el umbral.
 *   D (10,000 kg de cerdo) → 9,000 kg: 90,00 %, plantilla 95,00 %.
 *
 * @return array{
 *     chicken: Product,
 *     pork: Product,
 *     cuts: array<string, Product>,
 *     pork_cuts: array<string, Product>,
 *     orders: array<string, ButcheryOrder>,
 *     butchers: array<string, User>,
 * }
 */
function butcheryYieldScenario(User $admin): array
{
    $chicken = createRawMaterial('Pollo entero');
    $pork = createRawMaterial('Cerdo en canal');

    $chickenTemplate = butcheryYieldTemplate($admin, $chicken, '3.00', [
        'Filete de pechuga' => ['yield' => '24.00', 'price' => '6.50'],
        'Muslo' => ['yield' => '32.00', 'price' => '3.80'],
        'Alas' => ['yield' => '10.00', 'price' => '3.50'],
        'Carapacho' => ['yield' => '22.00', 'price' => '1.20'],
        'Hígado y molleja' => ['yield' => '6.00', 'price' => '2.50'],
        'Piel y grasa' => ['yield' => '3.00', 'price' => '0.50'],
    ]);

    $porkTemplate = butcheryYieldTemplate($admin, $pork, '5.00', [
        'Costilla de cerdo' => ['yield' => '60.00', 'price' => '3.00'],
        'Grasa de cerdo' => ['yield' => '35.00', 'price' => '0.40'],
    ]);

    $uno = butcheryYieldButcher('Carnicero Uno');
    $dos = butcheryYieldButcher('Carnicero Dos');
    $tres = butcheryYieldButcher('Carnicero Tres');

    $orderA = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '20.000', '56.00', $uno->id, '2026-12-04T15:00:00Z', [
        'Filete de pechuga' => '5.600',
        'Muslo' => '6.000',
        'Alas' => '2.000',
        'Carapacho' => '4.400',
        'Hígado y molleja' => '1.000',
        'Piel y grasa' => '0.400',
    ]);

    $orderB = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '10.000', '28.00', $dos->id, '2026-12-04T16:00:00Z', [
        'Filete de pechuga' => '3.000',
        'Muslo' => '2.800',
        'Alas' => '1.000',
        'Carapacho' => '1.600',
        'Hígado y molleja' => '0.400',
        'Piel y grasa' => '0.200',
    ]);

    $orderC = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '30.000', '84.00', $uno->id, '2026-12-04T17:00:00Z', [
        'Filete de pechuga' => '6.900',
        'Muslo' => '9.000',
        'Alas' => '3.000',
        'Carapacho' => '6.000',
        'Hígado y molleja' => '1.800',
        'Piel y grasa' => '1.200',
    ]);

    $orderD = butcheryYieldOrder($admin, $pork, $porkTemplate['template'], $porkTemplate['cuts'], '10.000', '30.00', $dos->id, '2026-12-04T18:00:00Z', [
        'Costilla de cerdo' => '5.500',
        'Grasa de cerdo' => '3.500',
    ]);

    // Abierta: no tiene cierre, nunca entra al reporte.
    $open = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '5.000', '14.00', $tres->id, '2026-12-04T20:00:00Z');

    // Anulada: se cerró y después se anuló (BR-10/C12), tampoco entra al reporte.
    $voided = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '15.000', '42.00', $tres->id, '2026-12-04T19:00:00Z', [
        'Filete de pechuga' => '3.600',
        'Muslo' => '4.800',
        'Alas' => '1.500',
        'Carapacho' => '3.300',
        'Hígado y molleja' => '0.900',
        'Piel y grasa' => '0.450',
    ]);

    $voided = (new VoidButcheryOrderAction)->execute($voided->id, 'Orden anulada en la prueba', $admin->id);

    // Fuera del período del 4-dic: se cierra el 5-dic a la 01:00 de Caracas (05:00 UTC).
    $outside = butcheryYieldOrder($admin, $chicken, $chickenTemplate['template'], $chickenTemplate['cuts'], '8.000', '22.40', $tres->id, '2026-12-05T05:00:00Z', [
        'Filete de pechuga' => '1.920',
        'Muslo' => '2.560',
        'Alas' => '0.800',
        'Carapacho' => '1.760',
        'Hígado y molleja' => '0.480',
        'Piel y grasa' => '0.240',
    ]);

    return [
        'chicken' => $chicken,
        'pork' => $pork,
        'cuts' => $chickenTemplate['cuts'],
        'pork_cuts' => $porkTemplate['cuts'],
        'orders' => [
            'A' => $orderA,
            'B' => $orderB,
            'C' => $orderC,
            'D' => $orderD,
            'open' => $open,
            'voided' => $voided,
            'outside' => $outside,
        ],
        'butchers' => ['uno' => $uno, 'dos' => $dos, 'tres' => $tres],
    ];
}

/**
 * Vista del reporte indexada por el nombre del grupo (materia prima o carnicero).
 *
 * @param  array{rows: list<array<string, mixed>>}  $view
 * @return Collection<string, array<string, mixed>>
 */
function butcheryYieldByLabel(array $view): Collection
{
    return collect($view['rows'])->keyBy('label');
}

/**
 * Desglose por corte consolidado de un grupo, indexado por nombre del corte.
 *
 * @param  array<string, mixed>  $group
 * @return Collection<string, array<string, mixed>>
 */
function butcheryYieldCutsByName(array $group): Collection
{
    return collect($group['cuts'])->keyBy('cut_name');
}

// ---------------------------------------------------------------------------
// BR-28 / BR-08 / DEC-02: rendimiento real contra la plantilla en las tres agrupaciones.
// ---------------------------------------------------------------------------

it('compara el rendimiento real con la plantilla por orden, por materia prima y por carnicero [BR-28][BR-08][DEC-02]', function () {
    $admin = butcheryYieldAdmin();
    $scenario = butcheryYieldScenario($admin);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['threshold_percent'])->toBe('2.00');

    // Por orden: merma real, rendimiento real y plantilla (100 % − merma esperada) de cada orden.
    $orders = collect($report['order']['rows'])->keyBy('id');

    expect($report['order']['rows'])->toHaveCount(4);

    $rowA = $orders[$scenario['orders']['A']->id];

    expect($rowA['raw_material_name'])->toBe('Pollo entero')
        ->and($rowA['butcher_name'])->toBe('Carnicero Uno')
        ->and($rowA['closed_at_local'])->toBe('04/12/2026 11:00')
        ->and($rowA['input_kg'])->toBe('20.000')
        ->and($rowA['output_kg'])->toBe('19.400')
        ->and($rowA['shrinkage_kg'])->toBe('0.600')
        ->and($rowA['shrinkage_percent'])->toBe('3.00')
        ->and($rowA['actual_yield_percent'])->toBe('97.00')
        ->and($rowA['expected_yield_percent'])->toBe('97.00')
        ->and($rowA['deviation_points'])->toBe('0.00');

    $rowB = $orders[$scenario['orders']['B']->id];
    $rowD = $orders[$scenario['orders']['D']->id];

    expect($rowB['actual_yield_percent'])->toBe('90.00')
        ->and($rowB['expected_yield_percent'])->toBe('97.00')
        ->and($rowB['deviation_points'])->toBe('-7.00')
        ->and($rowD['raw_material_name'])->toBe('Cerdo en canal')
        ->and($rowD['actual_yield_percent'])->toBe('90.00')
        ->and($rowD['expected_yield_percent'])->toBe('95.00')
        ->and($rowD['deviation_points'])->toBe('-5.00');

    // Por materia prima: ponderado por kg de entrada (C9).
    $materials = butcheryYieldByLabel($report['raw_material']);

    expect($report['raw_material']['rows'])->toHaveCount(2);

    $chicken = $materials['Pollo entero'];

    expect($chicken['orders'])->toBe(3)
        ->and($chicken['input_kg'])->toBe('60.000')
        ->and($chicken['output_kg'])->toBe('56.300')
        ->and($chicken['shrinkage_kg'])->toBe('3.700')
        ->and($chicken['shrinkage_percent'])->toBe('6.17')
        ->and($chicken['actual_yield_percent'])->toBe('93.83')
        ->and($chicken['expected_yield_percent'])->toBe('97.00')
        ->and($chicken['deviation_points'])->toBe('-3.17');

    $pork = $materials['Cerdo en canal'];

    expect($pork['orders'])->toBe(1)
        ->and($pork['input_kg'])->toBe('10.000')
        ->and($pork['actual_yield_percent'])->toBe('90.00')
        ->and($pork['expected_yield_percent'])->toBe('95.00')
        ->and($pork['deviation_points'])->toBe('-5.00');

    // Por carnicero: también ponderado por kg de entrada, con la plantilla ponderada del grupo.
    $butchers = butcheryYieldByLabel($report['butcher']);

    expect($report['butcher']['rows'])->toHaveCount(2);

    $uno = $butchers['Carnicero Uno'];

    expect($uno['orders'])->toBe(2)
        ->and($uno['input_kg'])->toBe('50.000')
        ->and($uno['output_kg'])->toBe('47.300')
        ->and($uno['actual_yield_percent'])->toBe('94.60')
        ->and($uno['expected_yield_percent'])->toBe('97.00')
        ->and($uno['deviation_points'])->toBe('-2.40');

    $dos = $butchers['Carnicero Dos'];

    expect($dos['orders'])->toBe(2)
        ->and($dos['input_kg'])->toBe('20.000')
        ->and($dos['actual_yield_percent'])->toBe('90.00')
        // Plantilla ponderada: (10 kg × 97 % + 10 kg × 95 %) / 20 kg = 96,00 %.
        ->and($dos['expected_yield_percent'])->toBe('96.00')
        ->and($dos['deviation_points'])->toBe('-6.00');

    // Totales del período: 70,000 kg de entrada y 65,300 kg de salida.
    expect($report['order']['totals']['orders'])->toBe(4)
        ->and($report['order']['totals']['input_kg'])->toBe('70.000')
        ->and($report['order']['totals']['output_kg'])->toBe('65.300')
        ->and($report['order']['totals']['actual_yield_percent'])->toBe('93.29')
        ->and($report['order']['totals']['expected_yield_percent'])->toBe('96.71')
        ->and($report['order']['totals']['deviation_points'])->toBe('-3.42');
});

// ---------------------------------------------------------------------------
// BR-28 / BR-10 / C13: solo órdenes cerradas con cierre dentro del rango de Caracas.
// ---------------------------------------------------------------------------

it('excluye las órdenes abiertas y anuladas y respeta el borde del día en Caracas [BR-28][BR-10][C13]', function () {
    $admin = butcheryYieldAdmin();
    $scenario = butcheryYieldScenario($admin);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    $ids = array_column($report['order']['rows'], 'id');

    // Más reciente primero; la abierta, la anulada y la del 5-dic quedan fuera.
    expect($ids)->toBe([
        $scenario['orders']['D']->id,
        $scenario['orders']['C']->id,
        $scenario['orders']['B']->id,
        $scenario['orders']['A']->id,
    ]);

    $butchers = butcheryYieldByLabel($report['butcher']);

    expect(array_keys($butchers->all()))->toBe(['Carnicero Dos', 'Carnicero Uno'])
        // El carnicero de la orden abierta y de la anulada no aparece en el período.
        ->and($butchers->has('Carnicero Tres'))->toBeFalse()
        ->and($report['raw_material']['totals']['orders'])->toBe(4);

    // La orden cerrada a las 01:00 de Caracas del 5-dic pertenece al 5-dic, no al 4-dic (C13).
    $nextDay = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-05', '2026-12-05'));

    expect(array_column($nextDay['order']['rows'], 'id'))->toBe([$scenario['orders']['outside']->id])
        ->and($nextDay['order']['rows'][0]['closed_at_local'])->toBe('05/12/2026 01:00')
        ->and($nextDay['order']['totals']['input_kg'])->toBe('8.000');
});

// ---------------------------------------------------------------------------
// BR-28 / C9: ponderación exacta por kg de entrada, no promedio simple.
// ---------------------------------------------------------------------------

it('pondera los grupos por kg de entrada y no promedia el rendimiento de las órdenes [BR-28][C9]', function () {
    $admin = butcheryYieldAdmin();

    $beef = createRawMaterial('Res en canal');
    $template = butcheryYieldTemplate($admin, $beef, '4.00', [
        'Lomito' => ['yield' => '70.00', 'price' => '9.00'],
        'Hueso' => ['yield' => '26.00', 'price' => '0.30'],
    ]);

    $butcher = butcheryYieldButcher('Carnicero Ponderado');

    // 10 kg con la plantilla exacta: 96,00 %.
    butcheryYieldOrder($admin, $beef, $template['template'], $template['cuts'], '10.000', '100.00', $butcher->id, '2026-12-04T15:00:00Z', [
        'Lomito' => '7.000',
        'Hueso' => '2.600',
    ]);

    // 30 kg con 89,00 %: pesa tres veces más en el grupo.
    butcheryYieldOrder($admin, $beef, $template['template'], $template['cuts'], '30.000', '300.00', $butcher->id, '2026-12-04T16:00:00Z', [
        'Lomito' => '19.000',
        'Hueso' => '7.700',
    ]);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    $beefGroup = butcheryYieldByLabel($report['raw_material'])['Res en canal'];

    // (7,000 + 19,000) / 40,000 kg = 90,75 %; el promedio simple de 96 % y 89 % sería 92,50 %.
    expect($beefGroup['input_kg'])->toBe('40.000')
        ->and($beefGroup['output_kg'])->toBe('36.300')
        ->and($beefGroup['actual_yield_percent'])->toBe('90.75')
        ->and($beefGroup['actual_yield_percent'])->not->toBe('92.50')
        ->and($beefGroup['expected_yield_percent'])->toBe('96.00')
        ->and($beefGroup['deviation_points'])->toBe('-5.25')
        // Merma real: (10 kg × 4 %) + (30 kg × 11 %) = 3,700 kg sobre 40,000 kg = 9,25 %.
        ->and($beefGroup['shrinkage_kg'])->toBe('3.700')
        ->and($beefGroup['shrinkage_percent'])->toBe('9.25');

    $cuts = butcheryYieldCutsByName($beefGroup);

    // La base de cada corte del grupo es la entrada del grupo (40,000 kg), no la salida.
    expect($cuts['Lomito']['expected_weight_kg'])->toBe('28.000')
        ->and($cuts['Lomito']['actual_weight_kg'])->toBe('26.000')
        ->and($cuts['Lomito']['expected_yield_percent'])->toBe('70.00')
        ->and($cuts['Lomito']['actual_yield_percent'])->toBe('65.00')
        ->and($cuts['Lomito']['deviation_percent'])->toBe('-5.00');
});

// ---------------------------------------------------------------------------
// BR-28 / DEC-02 / BR-11: desglose consolidado por corte en las vistas agrupadas.
// ---------------------------------------------------------------------------

it('consolida el desglose por corte en las vistas por materia prima y por carnicero [BR-28][DEC-02][BR-11]', function () {
    $admin = butcheryYieldAdmin();
    butcheryYieldScenario($admin);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    $chicken = butcheryYieldByLabel($report['raw_material'])['Pollo entero'];
    $cuts = butcheryYieldCutsByName($chicken);

    expect($chicken['cuts'])->toHaveCount(6);

    // Filete: 14,400 kg esperados y 15,500 kg reales sobre 60,000 kg de entrada del grupo.
    expect($cuts['Filete de pechuga']['expected_weight_kg'])->toBe('14.400')
        ->and($cuts['Filete de pechuga']['actual_weight_kg'])->toBe('15.500')
        ->and($cuts['Filete de pechuga']['expected_yield_percent'])->toBe('24.00')
        ->and($cuts['Filete de pechuga']['actual_yield_percent'])->toBe('25.83')
        ->and($cuts['Filete de pechuga']['deviation_percent'])->toBe('1.83')
        ->and($cuts['Filete de pechuga']['over_threshold'])->toBeFalse()
        // Participación sobre los 56,300 kg de salida del grupo: 15,500 / 56,300.
        ->and($cuts['Filete de pechuga']['share_percent'])->toBe('27.53')
        ->and($cuts['Filete de pechuga']['allocated_cost'])->not->toBe('');

    // Muslo: 19,200 kg esperados contra 17,800 kg reales → −2,33 puntos, sobre el umbral de 2.
    expect($cuts['Muslo']['expected_weight_kg'])->toBe('19.200')
        ->and($cuts['Muslo']['actual_weight_kg'])->toBe('17.800')
        ->and($cuts['Muslo']['expected_yield_percent'])->toBe('32.00')
        ->and($cuts['Muslo']['actual_yield_percent'])->toBe('29.67')
        ->and($cuts['Muslo']['deviation_percent'])->toBe('-2.33')
        ->and($cuts['Muslo']['over_threshold'])->toBeTrue()
        ->and($cuts['Muslo']['share_percent'])->toBe('31.62');

    // Carapacho queda exactamente en el umbral: no se marca (|−2,00| no supera 2,00).
    expect($cuts['Carapacho']['deviation_percent'])->toBe('-2.00')
        ->and($cuts['Carapacho']['over_threshold'])->toBeFalse()
        ->and($cuts['Alas']['deviation_percent'])->toBe('0.00');

    // Por carnicero, con el desglose consolidado propio de su grupo.
    $uno = butcheryYieldByLabel($report['butcher'])['Carnicero Uno'];
    $unoCuts = butcheryYieldCutsByName($uno);

    expect($uno['cuts'])->toHaveCount(6)
        ->and($unoCuts['Filete de pechuga']['expected_weight_kg'])->toBe('12.000')
        ->and($unoCuts['Filete de pechuga']['actual_weight_kg'])->toBe('12.500')
        ->and($unoCuts['Filete de pechuga']['expected_yield_percent'])->toBe('24.00')
        ->and($unoCuts['Filete de pechuga']['actual_yield_percent'])->toBe('25.00')
        ->and($unoCuts['Filete de pechuga']['deviation_percent'])->toBe('1.00')
        ->and($unoCuts['Filete de pechuga']['share_percent'])->toBe('26.43')
        ->and($unoCuts['Muslo']['deviation_percent'])->toBe('-2.00')
        ->and($unoCuts['Muslo']['over_threshold'])->toBeFalse()
        ->and($unoCuts['Piel y grasa']['deviation_percent'])->toBe('0.20');

    // El carnicero Dos mezcla dos materias primas: sus cortes consolidan los dos despieces.
    $dos = butcheryYieldByLabel($report['butcher'])['Carnicero Dos'];
    $dosCuts = butcheryYieldCutsByName($dos);

    expect($dosCuts['Filete de pechuga']['expected_weight_kg'])->toBe('2.400')
        ->and($dosCuts['Filete de pechuga']['actual_weight_kg'])->toBe('3.000')
        ->and($dosCuts['Filete de pechuga']['deviation_percent'])->toBe('3.00')
        ->and($dosCuts['Filete de pechuga']['over_threshold'])->toBeTrue()
        ->and($dosCuts['Costilla de cerdo']['expected_weight_kg'])->toBe('6.000')
        ->and($dosCuts['Costilla de cerdo']['actual_weight_kg'])->toBe('5.500')
        ->and($dosCuts['Costilla de cerdo']['deviation_percent'])->toBe('-2.50')
        ->and($dosCuts['Costilla de cerdo']['over_threshold'])->toBeTrue();

    // El desglose por corte de una orden sale de sus propias líneas (una fila por corte).
    $orderA = collect($report['order']['rows'])->firstWhere('input_kg', '20.000');

    expect($orderA['cuts'])->toHaveCount(6);

    $fileteLine = collect($orderA['cuts'])->firstWhere('cut_name', 'Filete de pechuga');

    expect($fileteLine['expected_yield_percent'])->toBe('24.00')
        ->and($fileteLine['actual_yield_percent'])->toBe('28.00')
        ->and($fileteLine['expected_weight_kg'])->toBe('4.800')
        ->and($fileteLine['actual_weight_kg'])->toBe('5.600')
        ->and($fileteLine['deviation_percent'])->toBe('4.00')
        ->and($fileteLine['over_threshold'])->toBeTrue()
        ->and($fileteLine['share_percent'])->toBe('28.87');
});

// ---------------------------------------------------------------------------
// BR-11 / BR-28: conteo y marca de los cortes sobre el umbral configurado.
// ---------------------------------------------------------------------------

it('cuenta y marca los cortes que superan el umbral de desviación configurado [BR-28][BR-11]', function () {
    $admin = butcheryYieldAdmin();
    $scenario = butcheryYieldScenario($admin);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    $orders = collect($report['order']['rows'])->keyBy('id');

    // Orden A: solo el filete se desvía más de 2 puntos; el muslo queda justo en el umbral.
    expect($orders[$scenario['orders']['A']->id]['alert_cuts'])->toBe(1)
        ->and($orders[$scenario['orders']['A']->id]['over_threshold'])->toBeTrue()
        // Orden B: filete (+6), muslo (−4) y carapacho (−6).
        ->and($orders[$scenario['orders']['B']->id]['alert_cuts'])->toBe(3)
        // Orden C: ninguna desviación supera el umbral.
        ->and($orders[$scenario['orders']['C']->id]['alert_cuts'])->toBe(0)
        ->and($orders[$scenario['orders']['C']->id]['over_threshold'])->toBeFalse();

    $materials = butcheryYieldByLabel($report['raw_material']);

    expect($materials['Pollo entero']['alert_orders'])->toBe(2)
        ->and($materials['Pollo entero']['alert_cuts'])->toBe(4)
        ->and($materials['Cerdo en canal']['alert_orders'])->toBe(1)
        ->and($materials['Cerdo en canal']['alert_cuts'])->toBe(1);

    $butchers = butcheryYieldByLabel($report['butcher']);

    expect($butchers['Carnicero Uno']['alert_orders'])->toBe(1)
        ->and($butchers['Carnicero Uno']['alert_cuts'])->toBe(1)
        ->and($butchers['Carnicero Dos']['alert_orders'])->toBe(2)
        ->and($butchers['Carnicero Dos']['alert_cuts'])->toBe(4)
        ->and($report['order']['totals']['alert_orders'])->toBe(3)
        ->and($report['order']['totals']['alert_cuts'])->toBe(5);
});

it('amplía el umbral desde la configuración y deja de marcar los cortes que antes alertaban [BR-28][BR-11][C6]', function () {
    $admin = butcheryYieldAdmin();
    butcheryYieldScenario($admin);

    // BR-11 [abierto]: el umbral es configuración, no un valor fijo en el código (C6).
    Setting::query()
        ->where('key', CompanySettings::DEVIATION_THRESHOLD_PERCENT)
        ->update(['value' => '10.00']);

    $report = app(ButcheryYieldReportQuery::class)->execute(DateRange::forLocalDates('2026-12-04', '2026-12-04'));

    expect($report['threshold_percent'])->toBe('10.00')
        ->and($report['order']['totals']['alert_orders'])->toBe(0)
        ->and($report['order']['totals']['alert_cuts'])->toBe(0);

    $materials = butcheryYieldByLabel($report['raw_material']);

    expect($materials['Pollo entero']['alert_orders'])->toBe(0)
        ->and($materials['Pollo entero']['alert_cuts'])->toBe(0)
        ->and($materials['Cerdo en canal']['alert_cuts'])->toBe(0);

    foreach ($materials['Pollo entero']['cuts'] as $cut) {
        expect($cut['over_threshold'])->toBeFalse();
    }

    // La desviación no cambia: solo cambia si se marca o no.
    $orderB = collect($report['order']['rows'])->firstWhere('deviation_points', '-7.00');

    expect($orderB['alert_cuts'])->toBe(0)
        ->and($orderB['over_threshold'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// C14 / DEC-04 / DEC-02: autorización por permiso, render de las vistas y CSV.
// ---------------------------------------------------------------------------

it('autoriza el reporte de rendimiento solo con el permiso de reportes [BR-28][C14]', function () {
    $admin = butcheryYieldAdmin();

    $this->actingAs($admin);

    Livewire::test(ButcheryYieldReport::class)
        ->assertOk()
        ->assertSee('Rendimiento de despiece')
        ->assertSee('Por orden')
        ->assertSee('Por materia prima')
        ->assertSee('Por carnicero');

    expect(ButcheryYieldReport::getUrl())->toContain('/admin/reportes/rendimiento');

    $this->actingAs(butcheryYieldUser('cajero'));
    Livewire::test(ButcheryYieldReport::class)->assertForbidden();

    $this->actingAs(butcheryYieldUser('carnicero'));
    Livewire::test(ButcheryYieldReport::class)->assertForbidden();
});

it('renderiza las tres vistas y despliega el desglose por corte de una materia prima [BR-28][DEC-02]', function () {
    $admin = butcheryYieldAdmin();
    $scenario = butcheryYieldScenario($admin);

    $this->actingAs($admin);

    Livewire::test(ButcheryYieldReport::class)
        ->set('period', 'custom')
        ->set('customFrom', '2026-12-04')
        ->set('customTo', '2026-12-04')
        ->assertSee('Pollo entero')
        ->assertSee('Carnicero Uno')
        ->assertSee('93,29')
        ->set('tab', 'raw-material')
        ->assertSee('Por materia prima')
        ->assertSee('Cerdo en canal')
        ->assertSee('93,83')
        // El desglose consolidado se abre con el botón de la fila del grupo.
        ->assertDontSee('Hígado y molleja')
        ->call('toggleExpanded', 'raw_material:'.$scenario['chicken']->id)
        ->assertSee('Hígado y molleja')
        ->assertSee('14,400')
        ->set('tab', 'butcher')
        ->assertSee('Carnicero Dos')
        ->assertSee('94,60')
        ->call('toggleExpanded', 'butcher:'.$scenario['butchers']['uno']->id)
        ->assertSee('Filete de pechuga');
});

it('exporta a CSV la vista activa con el prefijo del reporte [BR-28][DEC-04]', function () {
    $admin = butcheryYieldAdmin();
    $scenario = butcheryYieldScenario($admin);

    $this->actingAs($admin);

    Livewire::test(ButcheryYieldReport::class)
        ->set('period', 'custom')
        ->set('customFrom', '2026-12-04')
        ->set('customTo', '2026-12-04')
        ->assertSee('Rendimiento de despiece');

    $page = new ButcheryYieldReport;
    $page->period = 'custom';
    $page->customFrom = '2026-12-04';
    $page->customTo = '2026-12-04';

    $response = $page->downloadCsv();
    $callback = $response->getCallback();

    expect($response->headers->get('content-disposition'))
        ->toContain('rendimiento-2026-12-04-2026-12-04.csv');

    ob_start();
    $callback();
    $csv = (string) ob_get_clean();

    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain('Rendimiento real %')
        ->and($csv)->toContain('Carnicero Uno')
        ->and($csv)->toContain('19,400')
        ->and($csv)->toContain('97,00');

    // La vista activa manda: en «por materia prima» el CSV trae el desglose consolidado por corte.
    $materialsPage = new ButcheryYieldReport;
    $materialsPage->tab = 'raw-material';
    $materialsPage->period = 'custom';
    $materialsPage->customFrom = '2026-12-04';
    $materialsPage->customTo = '2026-12-04';

    $materialsResponse = $materialsPage->downloadCsv();
    $materialsCallback = $materialsResponse->getCallback();

    ob_start();
    $materialsCallback();
    $materialsCsv = (string) ob_get_clean();

    expect($materialsCsv)->toContain('Pollo entero')
        ->and($materialsCsv)->toContain('Hígado y molleja')
        ->and($materialsCsv)->toContain('14,400')
        ->and($materialsCsv)->toContain('27,53')
        ->and($materialsCsv)->not->toContain('Carnicero Uno');
});
