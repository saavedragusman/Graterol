<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// C6: los datos de la empresa son configuración en datos, nunca código.
// C15: cada cambio de configuración queda auditado.

it('uses neutral product defaults when nothing is configured [C6]', function () {
    $company = app(CompanySettings::class);

    expect($company->name())->toBe(CompanySettings::DEFAULT_NAME)
        ->and($company->brandColor())->toBe(CompanySettings::DEFAULT_BRAND_COLOR)
        ->and($company->accentColor())->toBe(CompanySettings::DEFAULT_ACCENT_COLOR)
        ->and($company->logoUrl())->toBeNull()
        ->and($company->faviconUrl())->toBeNull()
        ->and($company->charcuteriaVatRate())->toBe('16.00');
});

it('stores new values and audits before and after [C6][C15]', function () {
    $user = User::factory()->create();

    app(UpdateSettingsAction::class)->execute([
        CompanySettings::NAME => 'Carnes Demo',
        CompanySettings::BRAND_COLOR => '#123456',
    ], $user->id);

    $company = app(CompanySettings::class);
    expect($company->name())->toBe('Carnes Demo')
        ->and($company->brandColor())->toBe('#123456');

    $audit = AuditLog::where('auditable_type', 'setting')->orderBy('id')->get();
    expect($audit)->toHaveCount(2)
        ->and($audit[0]->user_id)->toBe($user->id)
        ->and($audit[0]->action)->toBe('updated')
        ->and($audit[0]->before)->toBe(['key' => CompanySettings::NAME, 'value' => null])
        ->and($audit[0]->after)->toBe(['key' => CompanySettings::NAME, 'value' => 'Carnes Demo']);
});

it('does not audit values that did not change [C15]', function () {
    $action = app(UpdateSettingsAction::class);
    $action->execute([CompanySettings::NAME => 'Carnes Demo'], null);
    $action->execute([CompanySettings::NAME => 'Carnes Demo'], null);

    expect(AuditLog::where('auditable_type', 'setting')->count())->toBe(1);
});

it('rejects invalid input and leaves stored data unchanged [C6]', function (array $values) {
    $action = app(UpdateSettingsAction::class);
    $action->execute([CompanySettings::NAME => 'Carnes Demo'], null);

    expect(fn () => $action->execute($values, null))->toThrow(InvalidArgumentException::class);

    expect(Setting::pluck('value', 'key')->all())->toBe([CompanySettings::NAME => 'Carnes Demo'])
        ->and(AuditLog::where('auditable_type', 'setting')->count())->toBe(1);
})->with([
    'malformed hex' => [[CompanySettings::NAME => 'Otro', CompanySettings::BRAND_COLOR => 'rojo']],
    'short hex' => [[CompanySettings::ACCENT_COLOR => '#FFF']],
    'empty name' => [[CompanySettings::NAME => '  ']],
    'vat over 100' => [[CompanySettings::CHARCUTERIA_VAT_RATE => '100.01']],
    'vat not numeric' => [[CompanySettings::CHARCUTERIA_VAT_RATE => 'diez']],
    'unknown key' => [['company.slogan' => 'x']],
]);

it('normalizes the VAT rate to two decimals [BR-05]', function () {
    app(UpdateSettingsAction::class)->execute([CompanySettings::CHARCUTERIA_VAT_RATE => '8'], null);

    expect(app(CompanySettings::class)->charcuteriaVatRate())->toBe('8.00');
});

it('clears logo and favicon when set to null [C6]', function () {
    $action = app(UpdateSettingsAction::class);
    $action->execute([CompanySettings::LOGO_PATH => 'branding/logo.png'], null);
    expect(app(CompanySettings::class)->logoUrl())->toEndWith('/storage/branding/logo.png');

    $action->execute([CompanySettings::LOGO_PATH => null], null);
    expect(app(CompanySettings::class)->logoUrl())->toBeNull();
});

it('rejects a hex color with a trailing newline [C6]', function () {
    expect(fn () => app(UpdateSettingsAction::class)->execute(
        [CompanySettings::BRAND_COLOR => "#AABBCC\n"], null
    ))->toThrow(InvalidArgumentException::class);
});

it('falls back to the default when a stored color is malformed [C6]', function () {
    // Filas escritas fuera de UpdateSettingsAction no llegan crudas al CSS del layout.
    Setting::create(['key' => CompanySettings::BRAND_COLOR, 'value' => 'x; } body{display:none']);
    Setting::create(['key' => CompanySettings::ACCENT_COLOR, 'value' => "#AABBCC\n"]);

    $company = app(CompanySettings::class);
    expect($company->brandColor())->toBe(CompanySettings::DEFAULT_BRAND_COLOR)
        ->and($company->accentColor())->toBe(CompanySettings::DEFAULT_ACCENT_COLOR);
});

it('reads the butchery deviation threshold from settings with 2 points by default [BR-11][C6]', function () {
    expect(app(CompanySettings::class)->deviationThresholdPercent())->toBe('2.00');

    app(UpdateSettingsAction::class)->execute([CompanySettings::DEVIATION_THRESHOLD_PERCENT => '3,5'], null);

    expect(app(CompanySettings::class)->deviationThresholdPercent())->toBe('3.50');
});

it('rejects a deviation threshold outside 0 to 100 [BR-11]', function () {
    expect(fn () => app(UpdateSettingsAction::class)->execute(
        [CompanySettings::DEVIATION_THRESHOLD_PERCENT => '120'], null
    ))->toThrow(InvalidArgumentException::class);

    expect(Setting::count())->toBe(0);
});

// M1 / S10: moneda por defecto configurable (USD o VES).
it('defaults the currency to USD without configuration [S8][S10]', function () {
    expect(app(CompanySettings::class)->defaultCurrency())->toBe('USD');
});

it('stores the default currency and audits the change [S7][S10]', function () {
    (new UpdateSettingsAction)->execute([CompanySettings::DEFAULT_CURRENCY => 'VES'], null);

    expect(app(CompanySettings::class)->defaultCurrency())->toBe('VES')
        ->and(AuditLog::where('auditable_type', 'setting')->count())->toBe(1);
});

it('rejects a currency other than USD or VES and changes nothing [S7][S10]', function (string $currency) {
    expect(fn () => (new UpdateSettingsAction)->execute([CompanySettings::DEFAULT_CURRENCY => $currency], null))
        ->toThrow(InvalidArgumentException::class);

    expect(Setting::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);
})->with(['EUR', 'usd', '', 'VES ']);

// M5b / DEC-12: la ventana de sanidad de `sold_at` es configuración por instalación (C6), con los
// valores de DEC-09 como valor por defecto.
it('exposes the sold_at window with 7 days and 5 minutes by default [C6][DEC-09]', function () {
    $company = app(CompanySettings::class);

    expect($company->soldAtMaxAgeDays())->toBe(7)
        ->and($company->soldAtClockToleranceMinutes())->toBe(5);
});

it('stores the sold_at window and falls back to the defaults on an invalid stored row [C6][DEC-09]', function () {
    (new UpdateSettingsAction)->execute([
        CompanySettings::SOLD_AT_MAX_AGE_DAYS => '2',
        CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES => '0',
    ], null);

    expect(app(CompanySettings::class)->soldAtMaxAgeDays())->toBe(2)
        ->and(app(CompanySettings::class)->soldAtClockToleranceMinutes())->toBe(0);

    // Filas escritas fuera de UpdateSettingsAction no rompen la lectura: cada umbral cae a su valor por defecto.
    Setting::where('key', CompanySettings::SOLD_AT_MAX_AGE_DAYS)->update(['value' => 'siete']);
    Setting::where('key', CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES)->update(['value' => '999']);
    app()->forgetInstance(CompanySettings::class);

    expect(app(CompanySettings::class)->soldAtMaxAgeDays())->toBe(7)
        ->and(app(CompanySettings::class)->soldAtClockToleranceMinutes())->toBe(5);
});

it('rejects sold_at window values outside their technical bounds and stores nothing [C6][DEC-09]', function (string $key, string $value) {
    expect(fn () => (new UpdateSettingsAction)->execute([$key => $value], null))
        ->toThrow(InvalidArgumentException::class);

    expect(Setting::count())->toBe(0);
})->with([
    'age zero' => [CompanySettings::SOLD_AT_MAX_AGE_DAYS, '0'],
    'age over a year' => [CompanySettings::SOLD_AT_MAX_AGE_DAYS, '366'],
    'age not numeric' => [CompanySettings::SOLD_AT_MAX_AGE_DAYS, 'siete'],
    'negative tolerance' => [CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES, '-1'],
    'tolerance over two hours' => [CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES, '121'],
]);

it('builds image URLs relative to the current host, not to a fixed APP_URL [C6]', function () {
    app(UpdateSettingsAction::class)->execute([CompanySettings::LOGO_PATH => 'branding/logo.png'], null);

    expect(app(CompanySettings::class)->logoUrl())->toBe('/storage/branding/logo.png');
});
