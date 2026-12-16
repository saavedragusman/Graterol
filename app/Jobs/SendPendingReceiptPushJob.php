<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Models\PushSubscription;
use App\Support\WebPush\WebPushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;

/**
 * C7: envía un aviso Web Push tras el commit cuando nace una compra en borrador
 * pendiente de recepción, solo a usuarios activos con permiso `purchases.receive`.
 */
class SendPendingReceiptPushJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $purchaseId,
    ) {}

    public function handle(WebPushSender $sender): void
    {
        $purchase = Purchase::with('supplier')
            ->withCount('lines')
            ->find($this->purchaseId);

        if ($purchase === null || $purchase->status !== 'draft') {
            return;
        }

        $eligible = PushSubscription::query()
            ->with('user')
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->get()
            ->filter(fn (PushSubscription $sub): bool => $sub->user !== null
                && Gate::forUser($sub->user)->allows('receiveAny', Purchase::class))
            ->values();

        if ($eligible->isEmpty()) {
            return;
        }

        $supplierName = $purchase->supplier !== null ? $purchase->supplier->name : 'Proveedor';
        $linesCount = (int) $purchase->lines_count;
        $linesLabel = $linesCount === 1 ? '1 línea' : "{$linesCount} líneas";

        $expiredIds = $sender->send($eligible, [
            'title' => 'Nueva recepción pendiente',
            'body' => "{$supplierName} · Factura {$purchase->supplier_invoice_number} ({$linesLabel})",
            'url' => "/purchasing/receipts/{$purchase->id}",
            'tag' => "pending-receipt-{$purchase->id}",
            'icon' => '/pwa-icon/192.png',
        ]);

        if ($expiredIds !== []) {
            PushSubscription::whereIn('id', $expiredIds)->delete();
        }
    }
}
