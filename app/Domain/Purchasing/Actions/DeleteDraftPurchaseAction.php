<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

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

            DB::afterCommit(static fn () => app(DispatchOperationalNotificationAction::class)->markReadByDedupeKey("pending-receipt:{$purchaseId}"));
        });
    }
}
