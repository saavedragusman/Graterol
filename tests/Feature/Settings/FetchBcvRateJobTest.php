<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Models\ExchangeRate;
use App\Jobs\FetchBcvRateJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

// BR-02/C7: carga automática de la tasa BCV, encolada y fuera del núcleo.

it('registers an automatic rate from the configured BCV source [BR-02]', function () {
    Http::fake([
        config('services.bcv.rate_url') => Http::response([
            'fuente' => 'oficial',
            'nombre' => 'Oficial',
            'compra' => 85.5,
            'venta' => 85.5,
            'promedio' => 85.5,
            'fechaActualizacion' => now()->toISOString(),
        ], 200),
    ]);

    app(FetchBcvRateJob::class)->handle(app(RegisterExchangeRateAction::class));

    $rate = ExchangeRate::current();

    expect($rate)->not->toBeNull()
        ->and($rate->source)->toBe('automatic')
        ->and((float) $rate->rate)->toBe(85.5);
});

it('never lets a failed BCV fetch throw: it logs and keeps going [BR-02][C7]', function () {
    Http::fake([
        config('services.bcv.rate_url') => Http::response('service unavailable', 503),
    ]);
    Log::shouldReceive('warning')->once();

    app(FetchBcvRateJob::class)->handle(app(RegisterExchangeRateAction::class));

    expect(ExchangeRate::count())->toBe(0);
});

it('skips inserting a duplicate row when the afternoon fetch returns the same rate already registered today [BR-02]', function () {
    Illuminate\Support\Carbon::setTestNow(
        Illuminate\Support\Carbon::parse('2026-12-07 07:00:00', App\Support\DisplayTimezone::CARACAS)
    );

    Http::fake([
        config('services.bcv.rate_url') => Http::sequence()
            ->push(['promedio' => 931.254], 200)
            ->push(['promedio' => 931.251], 200)
            ->push(['promedio' => 935.40], 200),
    ]);

    $job = app(FetchBcvRateJob::class);
    $action = app(RegisterExchangeRateAction::class);

    $job->handle($action);
    expect(ExchangeRate::count())->toBe(1);

    // 5:00 p. m. del mismo día con mismo valor redondeado (931.25): no duplica.
    Illuminate\Support\Carbon::setTestNow(
        Illuminate\Support\Carbon::parse('2026-12-07 17:00:00', App\Support\DisplayTimezone::CARACAS)
    );
    $job->handle($action);
    expect(ExchangeRate::count())->toBe(1);

    // Si cambió el valor a las 5:00 p. m., sí registra la nueva tasa.
    $job->handle($action);
    expect(ExchangeRate::count())->toBe(2)
        ->and(ExchangeRate::current()?->rate)->toBe('935.40');

    Illuminate\Support\Carbon::setTestNow();
});

it('registers a new business day row at 07:00 even if the rate value equals Friday rate [BR-02][C13]', function () {
    $friday = Illuminate\Support\Carbon::parse('2026-12-04 17:00:00', App\Support\DisplayTimezone::CARACAS)->utc();
    app(RegisterExchangeRateAction::class)->execute('931.25', 'automatic', effectiveAt: $friday);

    Illuminate\Support\Carbon::setTestNow(
        Illuminate\Support\Carbon::parse('2026-12-07 07:00:00', App\Support\DisplayTimezone::CARACAS)
    );

    Http::fake([
        config('services.bcv.rate_url') => Http::response(['promedio' => 931.25], 200),
    ]);

    app(FetchBcvRateJob::class)->handle(app(RegisterExchangeRateAction::class));

    expect(ExchangeRate::count())->toBe(2)
        ->and(ExchangeRate::current()?->isCurrent())->toBeTrue();

    Illuminate\Support\Carbon::setTestNow();
});
