<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\PermissionKey;
use App\Notifications\OperationalAlertNotification;
use App\Support\Formatting\EsVeNumberFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * DEC-NOTIF-04 / DEC-NOTIF-05: evalúa lotes con saldo positivo ya vencidos y despacha
 * una única alerta por lote a `inventory.view`.
 *
 * Los lotes por vencer no generan notificación: el panel ya los lista en
 * `DashboardSummaryQuery::expiryAlerts()` junto con los vencidos (M4), y el aviso
 * repetido quedó fuera de alcance hasta definir su cadencia (DEC-NOTIF-05).
 */
class CheckExpiredBatchesNotificationsJob implements ShouldQueue
{
    use Queueable;

    public function handle(
        StockBalance $stock,
        DispatchOperationalNotificationAction $dispatcher,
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
            /** @var Batch $batch */
            $expiry = CarbonImmutable::parse($batch->expires_at)->setTimezone('UTC')->startOfDay();
            $days = (int) $todayUtc->diff($expiry)->days;
            $productName = $batch->product->name ?? 'Producto';
            $balance = EsVeNumberFormatter::formatKg((string) $batch->getAttribute('balance'));

            $dispatcher->execute(
                [PermissionKey::InventoryView],
                new OperationalAlertNotification(
                    title: "Lote vencido: {$productName}",
                    body: "Lote {$batch->code} ({$balance} {$batch->unit}) venció hace ".$this->daysLabel($days).'.',
                    url: '/admin/inventario',
                    tone: 'danger',
                    category: 'batch_expiry',
                    dedupeKey: "batch-expired:{$batch->id}",
                    actionLabel: 'Ver inventario',
                ),
                dedupeOnlyUnread: false,
            );
        }
    }

    private function daysLabel(int $days): string
    {
        return $days === 1 ? '1 día' : "{$days} días";
    }
}
