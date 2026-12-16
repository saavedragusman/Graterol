<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Support\ValueObjects\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * BR-06/BR-07: toda recepción se pesa; el costo del lote = compra + flete +
 * otros costos asignados, y el lote nace aquí, al confirmar. Una recepción
 * por compra (DEC-01); todo en una transacción (C11).
 */
class ReceivePurchaseAction
{
    /**
     * @param  array<int, array{received_weight_kg: string, received_pieces?: int|null, expires_on?: CarbonInterface|null}>  $receivedByLine  indexado por purchase_line id
     */
    public function execute(Purchase $purchase, array $receivedByLine, int $receivedByUserId): Purchase
    {
        return DB::transaction(function () use ($purchase, $receivedByLine, $receivedByUserId) {
            $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== 'draft') {
                throw new RuntimeException('Solo se puede recibir una compra en borrador.');
            }

            $lines = $locked->lines;

            foreach ($lines as $line) {
                if (! array_key_exists($line->id, $receivedByLine)) {
                    throw new RuntimeException("La línea {$line->id} no tiene peso recibido; toda recepción debe pesarse.");
                }
            }

            $weightsByLine = [];
            foreach ($lines as $line) {
                $weightsByLine[$line->id] = $receivedByLine[$line->id]['received_weight_kg'];
            }

            $allocatedFreight = (new AllocateCostsAction)->execute(Money::rounded((string) $locked->freight_amount)->toInternalString(), $weightsByLine);
            $allocatedOtherCosts = (new AllocateCostsAction)->execute(Money::rounded((string) $locked->other_costs_amount)->toInternalString(), $weightsByLine);

            foreach ($lines as $line) {
                $receivedWeight = $receivedByLine[$line->id]['received_weight_kg'];
                $receivedPieces = $receivedByLine[$line->id]['received_pieces'] ?? null;
                $expiresOn = $receivedByLine[$line->id]['expires_on'] ?? null;

                // Las columnas ya son decimal(18,2) (S6); el redondeo explícito es inocuo y
                // tolera valores que aún vengan con 4 decimales desde un cast del modelo.
                $totalCost = Money::rounded((string) $line->line_amount)
                    ->add(Money::fromString($allocatedFreight[$line->id]))
                    ->add(Money::fromString($allocatedOtherCosts[$line->id]));

                $batch = (new CreateLotFromPurchaseLineAction)->execute(
                    sourceType: 'purchase_line',
                    sourceId: $line->id,
                    productId: $line->product_id,
                    pieces: $receivedPieces,
                    receivedWeightKg: $receivedWeight,
                    totalCost: $totalCost->toInternalString(),
                    currency: $locked->currency,
                    exchangeRate: (string) $locked->exchange_rate,
                    userId: $receivedByUserId,
                    expiresOn: $expiresOn,
                );

                $line->update([
                    'received_weight_kg' => $receivedWeight,
                    'received_pieces' => $receivedPieces,
                    'weight_difference_kg' => bcsub($receivedWeight, (string) $line->invoiced_weight_kg, 3),
                    'allocated_freight' => $allocatedFreight[$line->id],
                    'allocated_other_costs' => $allocatedOtherCosts[$line->id],
                    'expires_on' => $expiresOn,
                    'batch_id' => $batch->id,
                ]);
            }

            $locked->update([
                'status' => 'received',
                'received_by' => $receivedByUserId,
                'received_at' => now(),
            ]);

            $purchaseId = $locked->id;
            DB::afterCommit(static function () use ($purchaseId): void {
                // DEC-NOTIF-02/S1: retirar el aviso es best-effort; la recepción ya quedó confirmada.
                // Las dos bandejas listan las filas sin filtrar `read_at`, así que el aviso resuelto
                // se retira del buzón en vez de solo marcarse leído.
                try {
                    app(DispatchOperationalNotificationAction::class)->resolveByDedupeKey("pending-receipt:{$purchaseId}");
                } catch (Throwable $e) {
                    Log::warning("No se pudo retirar la notificación de recepción pendiente de la compra {$purchaseId}: {$e->getMessage()}");
                }
            });

            return $locked->fresh(['lines.batch']);
        });
    }
}
