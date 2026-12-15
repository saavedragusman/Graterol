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
 * BR-14 / DEC-NOTIF-04: evalúa lotes con saldo positivo vencidos o próximos a vencer
 * según `inventory.expiry_alert_days` y despacha alertas deduplicadas a `inventory.view`.
 */
class CheckExpiringBatchesNotificationsJob implements ShouldQueue
{
    use Queueable;

    public function handle(
        StockBalance $stock,
        InventoryOverview $overview,
        DispatchOperationalNotificationAction $dispatcher,
    ): void {
        $alertDays = $overview->expiryAlertDays();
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

        $expiring = $stock->expiringWithin($stock->batchesWithTotals(), $alertDays)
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

        foreach ($expiring as $batch) {
            /** @var Batch $batch */
            $expiry = CarbonImmutable::parse($batch->expires_at)->setTimezone('UTC')->startOfDay();
            $days = (int) $todayUtc->diff($expiry)->days;
            $productName = $batch->product->name ?? 'Producto';
            $balance = EsVeNumberFormatter::formatKg((string) $batch->getAttribute('balance'));
            $when = $days === 0 ? 'vence hoy' : 'vence en '.$this->daysLabel($days);

            $dispatcher->execute(
                [PermissionKey::InventoryView],
                new OperationalAlertNotification(
                    title: "Lote por vencer: {$productName}",
                    body: "Lote {$batch->code} ({$balance} {$batch->unit}) {$when}.",
                    url: '/admin/inventario',
                    tone: 'warning',
                    category: 'batch_expiry',
                    dedupeKey: "batch-expiring:{$batch->id}",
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
