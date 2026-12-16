<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Models\ExchangeRate;
use App\Jobs\FetchBcvRateJob;
use App\Support\DisplayTimezone;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

// S3 (BR-02, C7, C13): carga diaria programada de la tasa BCV.

function bcvEvent(): ?Event
{
    // Fuerza la carga de routes/console.php.
    test()->artisan('list');

    return collect(app(Schedule::class)->events())
        ->first(fn (Event $e): bool => $e->description === 'bcv-rate-fetch');
}

afterEach(fn () => Carbon::setTestNow());

it('schedules the fetch Monday to Friday at 07:00 and 17:00 Caracas, without overlapping [S3][BR-02]', function () {
    $event = bcvEvent();

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 7,17 * * 1-5')
        ->and($event->timezone)->toBe(DisplayTimezone::CARACAS)
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('runs both the 07:00 and 17:00 weekday checks even if an automatic rate was already registered today [S3][BR-02]', function () {
    $event = bcvEvent();

    // Viernes 20/11/2026 17:00 Caracas.
    Carbon::setTestNow(Carbon::parse('2026-11-20 17:00:00', DisplayTimezone::CARACAS));
    (new RegisterExchangeRateAction)->execute('90', 'automatic');

    expect($event->filtersPass(app()))->toBeTrue();
});

it('resolves the expected BCV business date using Friday on weekends [BR-02][C13]', function (string $nowCaracas, string $expectedDate) {
    $now = Carbon::parse($nowCaracas, DisplayTimezone::CARACAS);

    expect(ExchangeRate::expectedBusinessDate($now)->toDateString())->toBe($expectedDate);
})->with([
    'monday' => ['2026-12-07 09:00:00', '2026-12-07'],
    'friday' => ['2026-12-04 17:00:00', '2026-12-04'],
    'saturday uses friday' => ['2026-12-05 10:00:00', '2026-12-04'],
    'sunday uses friday' => ['2026-12-06 18:00:00', '2026-12-04'],
]);

it('considers Friday rate current on Saturday and Sunday, and stale on Monday [BR-02][C13]', function () {
    $friday = Carbon::parse('2026-12-04 17:00:00', DisplayTimezone::CARACAS)->utc();
    $rate = (new RegisterExchangeRateAction)->execute('931.25', 'automatic', effectiveAt: $friday);

    expect($rate->isCurrent(Carbon::parse('2026-12-04 18:00:00', DisplayTimezone::CARACAS)))->toBeTrue()
        ->and($rate->isCurrent(Carbon::parse('2026-12-05 11:00:00', DisplayTimezone::CARACAS)))->toBeTrue()
        ->and($rate->isCurrent(Carbon::parse('2026-12-06 20:00:00', DisplayTimezone::CARACAS)))->toBeTrue()
        ->and($rate->isCurrent(Carbon::parse('2026-12-07 08:00:00', DisplayTimezone::CARACAS)))->toBeFalse();

    // Una tasa del jueves ya está vencida el sábado.
    $thursday = Carbon::parse('2026-12-03 17:00:00', DisplayTimezone::CARACAS)->utc();
    $oldRate = (new RegisterExchangeRateAction)->execute('920.00', 'automatic', effectiveAt: $thursday);

    expect($oldRate->isCurrent(Carbon::parse('2026-12-05 11:00:00', DisplayTimezone::CARACAS)))->toBeFalse();
});

it('detects an automatic rate effective today (Caracas day) [S3]', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-20 09:00:00', DisplayTimezone::CARACAS));

    expect(ExchangeRate::hasAutomaticToday())->toBeFalse();

    // Manual de hoy no cuenta.
    (new RegisterExchangeRateAction)->execute('90', 'manual');
    expect(ExchangeRate::hasAutomaticToday())->toBeFalse();

    // Automática de ayer en Caracas (23:30 de Caracas = 03:30 UTC de hoy) no cuenta.
    (new RegisterExchangeRateAction)->execute('91', 'automatic', effectiveAt: Carbon::parse('2026-11-19 23:30:00', DisplayTimezone::CARACAS)->utc());
    expect(ExchangeRate::hasAutomaticToday())->toBeFalse();

    // Automática de hoy en Caracas (00:30 de Caracas = 04:30 UTC) cuenta.
    (new RegisterExchangeRateAction)->execute('92', 'automatic', effectiveAt: Carbon::parse('2026-11-20 00:30:00', DisplayTimezone::CARACAS)->utc());
    expect(ExchangeRate::hasAutomaticToday())->toBeTrue();
});

it('stores the rate when the job runs in the scheduler process [S3]', function () {
    Http::fake(['*' => Http::response(['promedio' => 918.7662])]);

    FetchBcvRateJob::dispatchSync();

    expect(ExchangeRate::count())->toBe(1)
        ->and(ExchangeRate::first()->source)->toBe('automatic')
        ->and(ExchangeRate::first()->rate)->toBe('918.77');
});

it('logs instead of throwing when the source fails [S3][C7]', function () {
    Http::fake(['*' => Http::response('error', 500)]);
    Log::spy();

    FetchBcvRateJob::dispatchSync();

    expect(ExchangeRate::count())->toBe(0);
    Log::shouldHaveReceived('warning')->once();
});
