<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Queries;

use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Settings\Models\Setting;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use BcMath\Number;
use Carbon\CarbonImmutable;

/**
 * DEC-08 A: cifras de la pantalla de inventario, calculadas en el servidor (C5)
 * como sumas del kardex, sin regla nueva. Todo en BcMath/strings, sin decimales binarios (C9).
 */
class InventoryOverview
{
    public const EXPIRY_ALERT_DAYS_KEY = 'inventory.expiry_alert_days';

    public const DEFAULT_EXPIRY_ALERT_DAYS = 3;

    public function __construct(private readonly StockBalance $stock = new StockBalance) {}

    /** DEC-09 A: umbral global de «por vencer» (días), 3 por defecto. */
    public function expiryAlertDays(): int
    {
        $value = Setting::valueFor(self::EXPIRY_ALERT_DAYS_KEY, (string) self::DEFAULT_EXPIRY_ALERT_DAYS);

        return ctype_digit($value) ? (int) $value : self::DEFAULT_EXPIRY_ALERT_DAYS;
    }

    /** Lotes activos: saldo > 0. */
    public function activeBatchCount(): int
    {
        return $this->stock->batchesWithTotals()->where('balances.balance', '>', 0)->count();
    }

    /**
     * Valorizado al costo: Σ del valor de los lotes activos, agrupado por moneda del
     * lote y sin convertir. Moneda => monto con 2 decimales ('259.98').
     *
     * @return array<string, string>
     */
    public function valueByCurrency(): array
    {
        $rows = $this->stock->batchesWithTotals()
            ->where('balances.balance', '>', 0)
            ->toBase()
            ->selectRaw('batches.currency, SUM(batches.total_cost + balances.value_adjustment) AS value')
            ->groupBy('batches.currency')
            ->orderBy('batches.currency')
            ->get();

        $values = [];
        foreach ($rows as $row) {
            $values[(string) $row->currency] = Money::fromString((string) $row->value)->toInternalString();
        }

        return $values;
    }

    /** Lotes activos que vencen dentro de `$days` días (DEC-09). */
    public function expiringCount(int $days, ?CarbonImmutable $now = null): int
    {
        return $this->stock->expiringWithin($this->stock->batchesWithTotals(), $days, $now)->count();
    }

    /**
     * Mermas del mes: Σ kg de los movimientos de merma y de los ajustes por conteo
     * negativos del mes calendario en America/Caracas (C13). Texto con 3 decimales, positivo.
     */
    public function shrinkageKgThisMonth(?CarbonImmutable $now = null): string
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone(DisplayTimezone::CARACAS);
        $from = $local->startOfMonth()->setTimezone('UTC');
        $to = $local->startOfMonth()->addMonth()->setTimezone('UTC');

        $shrinkageTypes = array_map(
            fn (MovementType $type) => $type->value,
            array_filter(MovementType::cases(), fn (MovementType $type) => str_starts_with($type->value, 'shrinkage_'))
        );

        $sum = InventoryMovement::query()
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to)
            ->where(function ($query) use ($shrinkageTypes) {
                $query->whereIn('type', $shrinkageTypes)
                    ->orWhere(fn ($adjustment) => $adjustment
                        ->where('type', MovementType::CountAdjustment->value)
                        ->where('quantity', '<', 0));
            })
            ->sum('quantity');

        // Las mermas restan: se muestra la cantidad perdida en positivo.
        return (string) (new Number('0') - new Number((string) $sum))->round(3);
    }
}
