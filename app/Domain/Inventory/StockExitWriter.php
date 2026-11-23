<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\Queries\StockBalance;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BcMath\Number;

/**
 * BR-14/BR-15/C9: costeo y escritura de una salida de un lote, compartidos por FEFO y mermas.
 *
 * Ambos métodos deben llamarse dentro de una transacción con el lote bloqueado (C11).
 */
class StockExitWriter
{
    public function __construct(private readonly StockBalance $stock = new StockBalance) {}

    /**
     * Costo (positivo) de sacar `$kg` de un lote cuyo saldo actual es `$balance` (BR-14, C9, DEC-11 B):
     * - la salida que deja el lote en 0,000 kg toma exactamente el valor restante del lote;
     * - toda otra salida cuesta valor restante × kg ÷ saldo (costo efectivo por kilo), redondeado una
     *   sola vez al centavo half-up; así un sobrante por conteo (entra a 0,00) nunca deja un residuo
     *   negativo y Σ de las salidas = valor del lote;
     * - con saldo <= 0 o valor <= 0 el costo es 0,00 (nunca negativo ni división entre cero).
     */
    public function costOf(Batch $batch, Number $kg, Number $balance): Money
    {
        $zero = new Number('0');

        if ($balance->compare($zero) <= 0) {
            return Money::zero();
        }

        $value = $this->stock->valueForBatchLocked($batch->id);

        if ($value->toNumber()->compare($zero) <= 0) {
            return Money::zero();
        }

        if ($kg->compare($balance) === 0) {
            return $value;
        }

        // División con 12 decimales y un único redondeo al centavo (C9).
        return Money::rounded(($value->toNumber() * $kg)->div($balance, 12));
    }

    /**
     * Escribe el movimiento negativo de la salida con su monto exacto (negativo).
     */
    public function write(
        Batch $batch,
        Number $kg,
        Money $cost,
        MovementType $type,
        ?string $referenceType,
        ?int $referenceId,
        int $userId,
        ?string $reason,
        ?int $responsibleUserId = null,
    ): InventoryMovement {
        return InventoryMovement::create([
            'batch_id' => $batch->id,
            'type' => $type->value,
            'quantity' => '-'.DecimalScale::round($kg, 3),
            'unit_cost' => $batch->unit_cost,
            'total_cost' => Money::zero()->sub($cost)->toInternalString(),
            'user_id' => $userId,
            'responsible_user_id' => $responsibleUserId,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
