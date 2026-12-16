<?php

declare(strict_types=1);

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Models\Setting;
use App\Filament\Pages\Inventory;
use App\Support\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/Support/inventoryScreenHelpers.php';

uses(RefreshDatabase::class);

// M4 4.1 · BR-14, BR-17: pantalla de inventario por lote (KPI, tabla, filtros). Hoy = 23/11/2026.

beforeEach(fn () => Carbon::setTestNow('2026-11-23 15:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('lets inventory.view open the page and lists it in the navigation [BR-14][C14]', function () {
    invScreenUser('administrador');

    $this->get(Inventory::getUrl())->assertOk()->assertSee('Inventario');
    expect(Inventory::canAccess())->toBeTrue()
        ->and(Inventory::getNavigationLabel())->toBe('Inventario')
        ->and(invScreenNavigationLabels())->toContain('Inventario');
});

it('denies the page and hides the navigation without inventory.view [C14]', function () {
    invScreenUser('carnicero');

    $this->get(Inventory::getUrl())->assertForbidden();
    Livewire::test(Inventory::class)->assertForbidden();
    expect(Inventory::canAccess())->toBeFalse()
        ->and(invScreenNavigationLabels())->not->toContain('Inventario');
});

it('computes the four KPI with exact values [BR-14][BR-17]', function () {
    invScreenUser('administrador');
    invScreenScenario();

    $component = Livewire::test(Inventory::class);

    // Activos: A, B, C, D (E negativo y F vacío no cuentan).
    $component->assertSeeInOrder(['Lotes activos', '4'])
        // A 218,98 + C 25,00 + D 16,00 = 259,98 en Bs; B 40,00 en USD (sin convertir).
        ->assertSeeInOrder(['Valorizado al costo', 'Bs 259,98', '$ 40,00'])
        // Solo C (25/11): B ya venció y D vence el 27/11 (fuera de 3 días).
        ->assertSeeInOrder(['Vencen en 3 días', '1'])
        // 2,500 + 1,000 de noviembre en Caracas; el sobrante (+4) y octubre quedan fuera.
        ->assertSeeInOrder(['Mermas del mes', '3,50 kg']);
});

it('reads the expiry alert days from settings [DEC-09]', function () {
    invScreenUser('administrador');
    invScreenScenario();
    Setting::create(['key' => 'inventory.expiry_alert_days', 'value' => '5']);

    // 5 días: C (25/11) y D (27/11).
    Livewire::test(Inventory::class)->assertSeeInOrder(['Vencen en 5 días', '2']);
});

it('computes the value per lot with the cost rule, not balance times unit cost [C9]', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    // 234,500 kg × 0,9501 = 222,80; el valor real del kardex es 218,98.
    expect((new StockBalance)->valueForBatch($lots['a']->id)->toInternalString())->toBe('218.98');

    // El valor de la tabla (consulta agregada) coincide con la regla por lote en todos los lotes.
    $component = Livewire::test(Inventory::class)
        ->assertTableColumnFormattedStateSet('lot_value', 'Bs 218,98', $lots['a']);
    foreach (['a', 'c', 'd', 'e'] as $key) {
        $expected = Money::display((new StockBalance)->valueForBatch($lots[$key]->id)->toInternalString(), 'VES');
        $component->assertTableColumnFormattedStateSet('lot_value', $expected, $lots[$key]);
    }
});

it('lists active and negative lots with their columns and hides the empty ones [BR-14][BR-17]', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    Livewire::test(Inventory::class)
        ->assertCanSeeTableRecords([$lots['a'], $lots['b'], $lots['c'], $lots['d'], $lots['e']])
        ->assertCanNotSeeTableRecords([$lots['f']])
        ->assertTableColumnFormattedStateSet('code', 'L-0001', $lots['a'])
        ->assertTableColumnStateSet('product.name', 'Pollo entero', $lots['a'])
        ->assertTableColumnFormattedStateSet('product.product_type', 'Materia prima', $lots['a'])
        ->assertTableColumnFormattedStateSet('balance', '234,50', $lots['a'])
        ->assertTableColumnFormattedStateSet('unit_cost', 'Bs 0,95', $lots['a'])
        ->assertTableColumnFormattedStateSet('expires_at', 'Sin fecha', $lots['a'])
        ->assertTableColumnFormattedStateSet('balance', '10,00', $lots['b'])
        ->assertTableColumnFormattedStateSet('unit_cost', '$ 4,00', $lots['b'])
        ->assertTableColumnFormattedStateSet('lot_value', '$ 40,00', $lots['b'])
        // La fecha se muestra tal cual (UTC), sin pasar al día anterior en Caracas.
        ->assertTableColumnFormattedStateSet('expires_at', '20/11/2026', $lots['b'])
        ->assertTableColumnFormattedStateSet('expires_at', '25/11/2026', $lots['c'])
        ->assertTableColumnFormattedStateSet('balance', '-1,00', $lots['e'])
        ->assertTableColumnFormattedStateSet('lot_value', 'Bs -5,00', $lots['e']);
});

it('marks expired, expiring and negative lots with their badges [DEC-09][BR-17]', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    Livewire::test(Inventory::class)
        ->assertTableColumnStateSet('status', ['Vencido'], $lots['b'])
        ->assertTableColumnStateSet('status', ['Por vencer'], $lots['c'])
        ->assertTableColumnStateSet('status', null, $lots['d'])
        ->assertTableColumnStateSet('status', ['Ajuste pendiente'], $lots['e'])
        ->assertTableColumnStateSet('status', null, $lots['a']);
});

it('keeps a lot expiring today as expiring during the 20:00-24:00 Caracas window [DEC-09]', function () {
    // 21:00 del 23/11 en Caracas = 01:00 UTC del 24/11.
    Carbon::setTestNow('2026-11-24 01:00:00');
    invScreenUser('administrador');
    $lots = invScreenScenario();
    $expiringToday = invScreenLot('L-0007', 'Chorizo', ProductType::Resale, '1.000', '7.00', '7.0000', '2026-11-23 00:00:00');

    Livewire::test(Inventory::class)
        ->assertTableColumnStateSet('status', ['Por vencer'], $expiringToday)
        ->assertTableColumnStateSet('status', ['Vencido'], $lots['b'])
        ->assertSee('Vence hoy')
        ->assertSee('Venció hace 3 días')
        ->assertSee('Vence en 2 días');
});

it('filters the lots with the tabs [BR-04][DEC-09]', function (string $tab, array $visible, array $hidden) {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    Livewire::test(Inventory::class)
        ->set('activeTab', $tab)
        ->assertCanSeeTableRecords(array_map(fn (string $k) => $lots[$k], $visible))
        ->assertCanNotSeeTableRecords(array_map(fn (string $k) => $lots[$k], $hidden));
})->with([
    'todos' => ['all', ['a', 'b', 'c', 'd', 'e'], ['f']],
    'materia prima' => ['raw_material', ['a', 'd'], ['b', 'c', 'e', 'f']],
    'derivado' => ['derived', ['b', 'e'], ['a', 'c', 'd', 'f']],
    'reventa' => ['resale', ['c'], ['a', 'b', 'd', 'e', 'f']],
    'por vencer' => ['expiring', ['c'], ['a', 'b', 'd', 'e', 'f']],
]);

it('searches by lot code and product, and sorts by stock [BR-14]', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    Livewire::test(Inventory::class)
        ->searchTable('L-0003')
        ->assertCanSeeTableRecords([$lots['c']])
        ->assertCanNotSeeTableRecords([$lots['a'], $lots['b']])
        ->searchTable('Pechuga')
        ->assertCanSeeTableRecords([$lots['d']])
        ->assertCanNotSeeTableRecords([$lots['c']])
        ->searchTable(null)
        ->sortTable('balance', 'desc')
        ->assertCanSeeTableRecords([$lots['a'], $lots['b'], $lots['d'], $lots['c'], $lots['e']], inOrder: true);
});

it('shows the empty state when there are no lots with stock [BR-14]', function () {
    invScreenUser('administrador');

    Livewire::test(Inventory::class)
        ->assertSee('Sin lotes con existencias')
        ->assertSeeInOrder(['Lotes activos', '0'])
        ->assertSeeInOrder(['Valorizado al costo', '$ 0,00'])
        ->assertSeeInOrder(['Mermas del mes', '0,00 kg']);
});

it('loads the table balances in a single aggregate query without N+1 [BR-14]', function () {
    invScreenUser('administrador');
    invScreenScenario();

    $component = Livewire::test(Inventory::class);

    DB::enableQueryLog();
    $component->call('$refresh');
    $movementQueries = collect(DB::getQueryLog())
        ->filter(fn (array $q) => str_contains($q['query'], 'inventory_movements'))
        ->count();
    DB::disableQueryLog();

    // Tabla (1 + conteo) y KPI: constante, no crece con el número de lotes.
    expect($movementQueries)->toBeLessThanOrEqual(8);
});

it('renders accessible filter pills, dark mode classes, expiring count noun and relative expiry descriptions', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    $component = Livewire::test(Inventory::class)
        ->assertSee('1 lote')
        ->assertSee('Venció hace 3 días')
        ->assertSee('Vence en 2 días')
        ->assertSeeHtml('role="group"')
        ->assertSeeHtml('aria-pressed="true"')
        ->assertSeeHtml('dark:bg-gray-900')
        ->assertSeeHtml('dark:bg-amber-950/50')
        ->callTableAction('select', $lots['a'])
        ->assertSeeHtml('aria-label="Kardex del lote L-0001"');

    expect($component->html())->toContain('min-h-10');
});
