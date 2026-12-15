<?php

declare(strict_types=1);

use App\Domain\Sales\Queries\PosBootstrapBuilder;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use App\Support\DisplayTimezone;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

// BR-02 / C13 / C14: alertas de tasa BCV desactualizada o ausente en oficina y bootstrap POS.

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

afterEach(fn () => Carbon::setTestNow());

function rateAlertUser(string $roleName): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $roleName)->first());

    return $user->fresh();
}

it('hides the office alert banner on a weekday when today has a rate [BR-02][C13]', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', DisplayTimezone::CARACAS));
    (new RegisterExchangeRateAction)->execute('931.25', 'automatic');

    $this->actingAs(rateAlertUser('administrador'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('Tasa BCV de hoy')
        ->assertSee('Bs 931,25')
        ->assertDontSee('office-stale-rate-banner', false)
        ->assertDontSee('Registrar tasa manual');
});

it('shows the office alert banner with manual link to admin when today has no rate [BR-02][C14]', function () {
    $old = Carbon::parse('2026-12-01 19:57:00', DisplayTimezone::CARACAS)->utc();
    (new RegisterExchangeRateAction)->execute('931.25', 'manual', effectiveAt: $old);

    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', DisplayTimezone::CARACAS));

    $this->actingAs(rateAlertUser('administrador'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('office-stale-rate-banner', false)
        ->assertSee('Tasa BCV del 01/12: Bs 931,25')
        ->assertSee('No hay tasa BCV para hoy. Regístrala manualmente.')
        ->assertSee('Registrar tasa manual')
        ->assertSee('/admin/exchange-rates');
});

it('shows the office alert banner to cashier without the manual link [BR-02][C14]', function () {
    $old = Carbon::parse('2026-12-01 19:57:00', DisplayTimezone::CARACAS)->utc();
    (new RegisterExchangeRateAction)->execute('931.25', 'manual', effectiveAt: $old);

    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', DisplayTimezone::CARACAS));

    $this->actingAs(rateAlertUser('cajero'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('office-stale-rate-banner', false)
        ->assertSee('Tasa BCV del 01/12: Bs 931,25')
        ->assertSee('No hay tasa BCV para hoy. Avisa a administración para actualizarla.')
        ->assertDontSee('Registrar tasa manual');
});

it('does not alert on Saturday or Sunday when Friday rate is registered [BR-02][C13]', function (string $weekendCaracas) {
    $friday = Carbon::parse('2026-12-04 17:00:00', DisplayTimezone::CARACAS)->utc();
    (new RegisterExchangeRateAction)->execute('931.25', 'automatic', effectiveAt: $friday);

    Carbon::setTestNow(Carbon::parse($weekendCaracas, DisplayTimezone::CARACAS));

    $this->actingAs(rateAlertUser('administrador'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('Tasa BCV vigente (04/12)')
        ->assertDontSee('office-stale-rate-banner', false)
        ->assertDontSee('Registrar tasa manual');
})->with([
    'saturday' => ['2026-12-05 11:00:00'],
    'sunday' => ['2026-12-06 16:00:00'],
]);

it('alerts on Saturday when the latest rate is from Thursday [BR-02][C13]', function () {
    $thursday = Carbon::parse('2026-12-03 17:00:00', DisplayTimezone::CARACAS)->utc();
    (new RegisterExchangeRateAction)->execute('920.00', 'automatic', effectiveAt: $thursday);

    Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00', DisplayTimezone::CARACAS));

    $this->actingAs(rateAlertUser('administrador'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('office-stale-rate-banner', false)
        ->assertSee('No hay tasa BCV del viernes. Regístrala manualmente.')
        ->assertSee('Registrar tasa manual');
});

it('alerts when no rate exists and keeps the login screen clean [BR-02]', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', DisplayTimezone::CARACAS));

    $this->get('/admin/login')
        ->assertOk()
        ->assertDontSee('office-stale-rate-banner', false);

    $this->actingAs(rateAlertUser('administrador'))
        ->get('/admin')
        ->assertOk()
        ->assertSee('office-stale-rate-banner', false)
        ->assertSee('Sin tasa BCV registrada')
        ->assertSee('Registrar tasa manual');
});

it('exposes Caracas rate date and Policy-based can_manage_rates in POS bootstrap [BR-02][C13][C14]', function () {
    // 20:30 Caracas del lunes 07/12 = 00:30 UTC del martes 08/12: la fecha debe ser 2026-12-07 (Caracas).
    $mondayNightUtc = Carbon::parse('2026-12-07 20:30:00', DisplayTimezone::CARACAS)->utc();
    (new RegisterExchangeRateAction)->execute('931.25', 'manual', effectiveAt: $mondayNightUtc);

    Carbon::setTestNow($mondayNightUtc->copy()->addMinutes(5));

    $builder = app(PosBootstrapBuilder::class);

    $adminPayload = $builder->build(rateAlertUser('administrador'));
    $cashierPayload = $builder->build(rateAlertUser('cajero'));

    expect($adminPayload['exchange_rate']['date'])->toBe('2026-12-07')
        ->and($adminPayload['permissions']['can_manage_rates'])->toBeTrue()
        ->and($cashierPayload['permissions']['can_manage_rates'])->toBeFalse();
});
