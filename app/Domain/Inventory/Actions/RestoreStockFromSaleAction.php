<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\UnitAmount;
use BcMath\Number;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * C10 / DEC-09 (A): reingresa al kardex los lotes consumidos por una venta al anularla
 * o al registrar una devolución (solo inserción, movimientos inversos positivos).
 */
class RestoreStockFromSaleAction
{
    /**
     * Reingresa todas las salidas `sale_out` de una venta anulada al mismo lote y costo exacto.
     */
    public function restoreAllForSale(int $saleId, int $userId, string $reason): void
    {
        DB::transaction(function () use ($saleId, $userId, $reason): void {
            $exits = InventoryMovement::query()
                ->where('reference_type', 'sale')
                ->where('reference_id', $saleId)
                ->where('type', MovementType::SaleOut->value)
                ->orderBy('id')
                ->get();

            foreach ($exits as $exit) {
                $qty = new Number((string) $exit->quantity);
                $absQty = $qty->compare(new Number('0')) < 0 ? new Number('0') - $qty : $qty;
                $cost = new Number((string) $exit->total_cost);
                $absCost = $cost->compare(new Number('0')) < 0 ? new Number('0') - $cost : $cost;

                InventoryMovement::create([
                    'batch_id' => $exit->batch_id,
                    'quantity' => (string) DecimalScale::round($absQty, 3),
                    'type' => MovementType::SaleVoid->value,
                    'unit_cost' => (string) $exit->unit_cost,
                    'total_cost' => (string) DecimalScale::round($absCost, 2),
                    'user_id' => $userId,
                    'responsible_user_id' => $userId,
                    'reference_type' => 'sale',
                    'reference_id' => $saleId,
                    'reason' => $reason,
                    'occurred_at' => now(),
                ]);
            }
        });
    }

    /**
     * Reingresa una cantidad devuelta de un producto de una venta a los lotes que la surtieron.
     */
    public function restorePartialForReturn(
        int $saleId,
        int $saleReturnId,
        int $productId,
        string $quantity,
        int $userId,
        string $reason,
    ): void {
        $requested = DecimalScale::exact($quantity, 3);

        if ($requested->compare(new Number('0')) <= 0) {
            throw new InvalidArgumentException('La cantidad a reingresar debe ser mayor a cero.');
        }

        DB::transaction(function () use ($saleId, $saleReturnId, $productId, $requested, $userId, $reason): void {
            $exits = InventoryMovement::query()
                ->where('reference_type', 'sale')
                ->where('reference_id', $saleId)
                ->where('type', MovementType::SaleOut->value)
                ->whereHas('batch', fn ($q) => $q->where('product_id', $productId))
                ->orderByDesc('id')
                ->get();

            if ($exits->isEmpty()) {
                return;
            }

            // Descontar cantidades y costos ya reingresados por devoluciones previas de esta misma venta (C10, C9).
            $priorReturnIds = DB::table('sale_returns')
                ->where('sale_id', $saleId)
                ->pluck('id')
                ->all();

            /** @var array<int, Number> $alreadyRestoredQtyByBatch */
            $alreadyRestoredQtyByBatch = [];
            /** @var array<int, Money> $alreadyRestoredCostByBatch */
            $alreadyRestoredCostByBatch = [];

            if ($priorReturnIds !== []) {
                $priorRestores = InventoryMovement::query()
                    ->where('reference_type', 'sale_return')
                    ->whereIn('reference_id', $priorReturnIds)
                    ->where('type', MovementType::SaleReturn->value)
                    ->whereIn('batch_id', $exits->pluck('batch_id')->unique()->all())
                    ->get(['batch_id', 'quantity', 'total_cost']);

                foreach ($priorRestores as $prior) {
                    $batchId = (int) $prior->batch_id;
                    $alreadyRestoredQtyByBatch[$batchId] = ($alreadyRestoredQtyByBatch[$batchId] ?? new Number('0'))
                        + new Number((string) $prior->quantity);
                    $alreadyRestoredCostByBatch[$batchId] = ($alreadyRestoredCostByBatch[$batchId] ?? Money::zero())
                        ->add(Money::fromString((string) $prior->total_cost));
                }
            }

            $remaining = $requested;

            foreach ($exits as $exit) {
                if ($remaining->compare(new Number('0')) <= 0) {
                    break;
                }

                $batchId = (int) $exit->batch_id;
                $exitQty = new Number((string) $exit->quantity);
                $absExitQty = $exitQty->compare(new Number('0')) < 0 ? new Number('0') - $exitQty : $exitQty;
                $exitCost = new Number((string) $exit->total_cost);
                $absExitCost = Money::fromString((string) ($exitCost->compare(new Number('0')) < 0 ? new Number('0') - $exitCost : $exitCost));

                $priorQty = $alreadyRestoredQtyByBatch[$batchId] ?? new Number('0');
                $priorCost = $alreadyRestoredCostByBatch[$batchId] ?? Money::zero();
                $restorableQty = $absExitQty - $priorQty;

                if ($restorableQty->compare(new Number('0')) <= 0) {
                    $alreadyRestoredQtyByBatch[$batchId] = $priorQty - $absExitQty;
                    $remainingPriorCost = $priorCost->sub($absExitCost);
                    $alreadyRestoredCostByBatch[$batchId] = $remainingPriorCost->isNegative()
                        ? Money::zero()
                        : $remainingPriorCost;

                    continue;
                }

                $alreadyRestoredQtyByBatch[$batchId] = new Number('0');
                $alreadyRestoredCostByBatch[$batchId] = Money::zero();

                $restoreQty = $remaining < $restorableQty ? $remaining : $restorableQty;
                $restoreCost = $restoreQty->compare($restorableQty) === 0
                    ? $absExitCost->sub($priorCost)
                    : UnitAmount::fromString((string) $exit->unit_cost)->times((string) $restoreQty);

                if ($restoreCost->isNegative()) {
                    $restoreCost = Money::zero();
                }

                InventoryMovement::create([
                    'batch_id' => $batchId,
                    'quantity' => (string) DecimalScale::round($restoreQty, 3),
                    'type' => MovementType::SaleReturn->value,
                    'unit_cost' => (string) $exit->unit_cost,
                    'total_cost' => $restoreCost->toInternalString(),
                    'user_id' => $userId,
                    'responsible_user_id' => $userId,
                    'reference_type' => 'sale_return',
                    'reference_id' => $saleReturnId,
                    'reason' => $reason,
                    'occurred_at' => now(),
                ]);

                $remaining -= $restoreQty;
            }
        });
    }
}
