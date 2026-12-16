<?php

use App\Jobs\CheckExpiredBatchesNotificationsJob;
use App\Jobs\FetchBcvRateJob;
use App\Support\DisplayTimezone;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// S3/BR-02: carga automática de la tasa BCV de lunes a viernes a las 7:00 a. m. y 5:00 p. m.
// de Caracas (sábados y domingos rige la tasa del viernes, sin consultas innecesarias).
// Corre en el proceso del programador (sin worker de cola); el job registra sus errores (C7)
// y omite duplicar filas si la consulta de las 5:00 p. m. devuelve el mismo valor ya vigente hoy.
Schedule::call(fn () => FetchBcvRateJob::dispatchSync())
    ->name('bcv-rate-fetch')
    ->cron('0 7,17 * * 1-5')
    ->timezone(DisplayTimezone::CARACAS)
    ->withoutOverlapping();

// DEC-NOTIF-04 / DEC-NOTIF-05: chequeo diario síncrono de lotes vencidos con saldo (07:05 Caracas).
// Los lotes por vencer no notifican: el dashboard los muestra en su bandeja de alertas.
Schedule::call(fn () => CheckExpiredBatchesNotificationsJob::dispatchSync())
    ->name('inventory-expired-batch-notifications')
    ->dailyAt('07:05')
    ->timezone(DisplayTimezone::CARACAS)
    ->withoutOverlapping();
