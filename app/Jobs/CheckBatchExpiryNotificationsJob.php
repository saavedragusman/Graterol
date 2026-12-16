<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Queries\InventoryOverview;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\PermissionKey;
use App\Notifications\OperationalAlertNotification;
use App\Support\Formatting\EsVeNumberFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * DEC-NOTIF-04 / DEC-NOTIF-05 / DEC-NOTIF-06: evalúa lotes con saldo positivo y despacha
 * un único aviso por lote a `inventory.view`:
 *  - ya vencido (`batch-expired:{id}`): cuerpo con la fecha absoluta de vencimiento;
 *  - por vencer dentro del umbral configurable (`InventoryOverview::expiryAlertDays()`):
 *    `batch-expiring:{id}`, una sola vez al entrar en el umbral, sin repetición.
 * Ambas claves tienen dedupe permanente (`dedupeOnlyUnread: false`): el aviso no se
 * reescribe y su texto no debe envejecer, por eso las fechas son absolutas.
 *
 * Invariante del calendario: `config('app.timezone')` y la sesión de PostgreSQL están en
 * UTC, y la corrida programada es a las 07:05 `America/Caracas` (11:05 UTC), el único
 * horario en que la fecha UTC coincide con la de Caracas. Por eso comparar contra
 * `now('UTC')` da el día correcto **solo** en esa corrida. Entre las 20:00 y las 24:00
 * de Caracas la fecha UTC ya avanzó un día: este cálculo no debe reutilizarse en
 * superficies on-demand (dashboard, reporte valorizado, página de Inventario), que sí
 * necesitan `now(DisplayTimezone::CARACAS)`.
 */
class CheckBatchExpiryNotificationsJob implements ShouldQueue
{
    use Queueable;

    public function handle(
        StockBalance $stock,
        DispatchOperationalNotificationAction $dispatcher,
        InventoryOverview $overview,
    ): void {
        $todayUtc = CarbonImmutable::now('UTC')->startOfDay();

        $expired = $stock->batchesWithTotals()
            ->where('balances.balance', '>', 0)
            ->whereNotNull('batches.expires_at')
            ->whereRaw('CAST(batches.expires_at AS date) < ?', [$todayUtc->toDateString()])
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.expires_at')
            ->orderBy('batches.id')
            ->get();

        foreach ($expired as $batch) {
            $this->notify($dispatcher, $batch, 'batch-expired', 'Lote vencido', 'venció el', 'danger');
        }

        $expiring = $stock->expiringWithin($stock->batchesWithTotals(), $overview->expiryAlertDays(), $todayUtc)
            ->whereNotNull('batches.expires_at')
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.expires_at')
            ->orderBy('batches.id')
            ->get();

        foreach ($expiring as $batch) {
            $this->notify($dispatcher, $batch, 'batch-expiring', 'Lote por vencer', 'vence el', 'warning');
        }
    }

    private function notify(
        DispatchOperationalNotificationAction $dispatcher,
        Batch $batch,
        string $dedupePrefix,
        string $titlePrefix,
        string $verb,
        string $tone,
    ): void {
        $expiry = CarbonImmutable::parse($batch->expires_at)->setTimezone('UTC')->startOfDay();
        $productName = $batch->product->name ?? 'Producto';
        $balance = EsVeNumberFormatter::formatKg((string) $batch->getAttribute('balance'));

        $dispatcher->execute(
            [PermissionKey::InventoryView],
            new OperationalAlertNotification(
                title: "{$titlePrefix}: {$productName}",
                body: "Lote {$batch->code} ({$balance} {$batch->unit}) {$verb} {$expiry->format('d/m/Y')}.",
                url: '/admin/inventario',
                tone: $tone,
                category: 'batch_expiry',
                dedupeKey: "{$dedupePrefix}:{$batch->id}",
                actionLabel: 'Ver inventario',
            ),
            dedupeOnlyUnread: false,
        );
    }
}
