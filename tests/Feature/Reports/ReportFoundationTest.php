<?php

declare(strict_types=1);

use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Data\ReportPeriod;
use App\Domain\Reports\Policies\ReportPolicy;
use App\Domain\Reports\Report;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

// C14 / BR-03: el módulo de reportes se autoriza solo por permiso reports.view.
it('autoriza el módulo de reportes solo con el permiso reports.view [C14]', function () {
    (new RolePermissionSeeder)->run();

    $policy = new ReportPolicy;

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $withoutRole = User::factory()->create();

    expect($policy->viewAny($admin))->toBeTrue()
        ->and($policy->viewAny($cashier))->toBeFalse()
        ->and($policy->viewAny($butcher))->toBeFalse()
        ->and($policy->viewAny($withoutRole))->toBeFalse();
});

it('registra la política del módulo de reportes en el contenedor de autorización [C14]', function () {
    (new RolePermissionSeeder)->run();

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    expect(Gate::forUser($admin)->allows('viewAny', Report::class))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->allows('viewAny', Report::class))->toBeFalse();
});

// C13: la oficina elige fechas en Caracas y la consulta se hace en UTC.
it('construye la ventana del rango local en Caracas y la consulta en UTC [C13]', function () {
    $range = DateRange::forLocalDates('2026-12-04', '2026-12-04');

    expect($range->fromUtc->format('Y-m-d H:i'))->toBe('2026-12-04 04:00')
        ->and($range->toExclusiveUtc->format('Y-m-d H:i'))->toBe('2026-12-05 04:00')
        ->and($range->fromLocalDate())->toBe('2026-12-04')
        ->and($range->toLocalDate())->toBe('2026-12-04')
        ->and($range->label())->toBe('04/12/2026');
});

it('resuelve el día local y no el día UTC cuando el reloj ya cambió de día [C13]', function () {
    // Las 02:30 UTC del 4-dic son las 22:30 del 3-dic en Caracas.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 02:30:00', 'UTC'));

    $range = DateRange::forPeriod(ReportPeriod::Today);

    expect($range->fromLocalDate())->toBe('2026-12-03')
        ->and($range->fromUtc->format('Y-m-d H:i'))->toBe('2026-12-03 04:00')
        ->and($range->toExclusiveUtc->format('Y-m-d H:i'))->toBe('2026-12-04 04:00');
});

it('resuelve los presets de período: hoy, últimos 7 días y mes en curso [C13]', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:00', 'UTC'));

    expect(DateRange::forPeriod(ReportPeriod::Today)->label())->toBe('10/12/2026')
        ->and(DateRange::forPeriod(ReportPeriod::Last7Days)->label())->toBe('04/12/2026 al 10/12/2026')
        ->and(DateRange::forPeriod(ReportPeriod::ThisMonth)->label())->toBe('01/12/2026 al 10/12/2026')
        ->and(DateRange::forPeriod(ReportPeriod::Custom, customFrom: '2026-11-20', customTo: '2026-11-25')->label())
        ->toBe('20/11/2026 al 25/11/2026');
});

it('rechaza un rango invertido o una fecha mal formada [C13]', function () {
    DateRange::forLocalDates('2026-12-10', '2026-12-04');
})->throws(InvalidArgumentException::class);

it('rechaza una fecha de calendario inexistente [C13]', function () {
    DateRange::forLocalDates('2026-02-30', '2026-03-01');
})->throws(InvalidArgumentException::class);

// DEC-04 / DEC-07: CSV nativo con BOM y formato es-VE, sin dependencias.
it('exporta CSV con BOM, punto y coma y coma decimal [DEC-04]', function () {
    $csv = app(ExportReportToCsvAction::class)->execute(
        headers: ['Producto', 'Margen USD'],
        rows: [
            ['Pollo entero', ExportReportToCsvAction::decimal('12.50')],
            ['Res', ''],
        ],
    );

    // fputcsv entrecomilla solo los campos que necesitan comillas (espacios incluidos).
    expect($csv)->toStartWith("\xEF\xBB\xBF")
        ->and($csv)->toContain("Producto;\"Margen USD\"\n")
        ->and($csv)->toContain("\"Pollo entero\";12,50\n")
        ->and($csv)->toContain("Res;\n");
});

it('redondea los decimales del CSV sin arrastrar ceros de más [DEC-04]', function () {
    expect(ExportReportToCsvAction::decimal('12.5050'))->toBe('12,51')
        ->and(ExportReportToCsvAction::decimal('0.000', 3))->toBe('0,000')
        ->and(ExportReportToCsvAction::decimal(null))->toBe('');
});

it('nombra el archivo del reporte con su rango de fechas [DEC-04]', function () {
    $range = DateRange::forLocalDates('2026-12-01', '2026-12-04');

    expect(ExportReportToCsvAction::filename('ventas', $range))->toBe('ventas-2026-12-01-2026-12-04.csv');
});
