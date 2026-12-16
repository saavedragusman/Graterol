<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * C11/C12: elimina una compra en borrador que todavía no generó lotes ni
 * movimientos de kardex. Las compras recibidas no se borran: se anulan.
 */
class DeleteDraftPurchaseAction
{
    public function execute(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase): void {
            $locked = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);

            if ($locked->status !== 'draft') {
                throw new RuntimeException('Solo se puede eliminar una compra en borrador; las recibidas se anulan.');
            }

            $purchaseId = $locked->id;
            $locked->lines()->delete();
            $locked->delete();

            DB::afterCommit(static function () use ($purchaseId): void {
                // DEC-NOTIF-02/S1: retirar el aviso es best-effort; el borrado ya quedó confirmado.
                // Las dos bandejas listan las filas sin filtrar `read_at`, así que el aviso resuelto
                // se retira del buzón en vez de solo marcarse leído.
                try {
                    app(DispatchOperationalNotificationAction::class)->resolveByDedupeKey("pending-receipt:{$purchaseId}");
                } catch (Throwable $e) {
                    Log::warning("No se pudo retirar la notificación de recepción pendiente de la compra borrada {$purchaseId}: {$e->getMessage()}");
                }
            });
        });
    }
}
