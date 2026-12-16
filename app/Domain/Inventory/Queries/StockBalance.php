<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Queries;

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\UnitAmount;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * BR-14: única fuente de saldo del código. Stock = Σ inventory_movements.quantity
 * por lote; nunca se guarda un saldo denormalizado (C4). Todos los saldos salen
 * como string con 3 decimales; la aritmética es con BcMath\Number, sin decimales binarios (C9).
 */
class StockBalance
{
    private const ZERO = '0.000';

    /**
     * Saldo de un lote: Σ de todos sus movimientos (entradas, salidas, mermas y anulaciones).
     */
    public function forBatch(int $batchId): string
    {
        return $this->normalize(
            InventoryMovement::query()->where('batch_id', $batchId)->sum('quantity')
        );
    }

    /**
     * Saldo de un producto: Σ del saldo de todos sus lotes.
     */
    public function forProduct(int $productId): string
    {
        $total = InventoryMovement::query()
            ->whereIn('batch_id', Batch::query()->where('product_id', $productId)->select('id'))
            ->sum('quantity');

        return $this->normalize($total);
    }

    /**
     * Saldo de un lote para usar dentro de una transacción.
     *
     * El llamador (FEFO, merma, conteo) ya tomó `lockForUpdate` sobre las filas de
     * `batches`; esto relee el saldo desde la base de datos dentro de esa misma
     * transacción, así que ve los movimientos confirmados hasta ese momento y
     * ninguno nuevo puede colarse mientras el bloqueo siga vigente (los demás
     * escritores esperan el bloqueo del lote). No guarda nada en memoria.
     */
    public function forBatchLocked(int $batchId): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('forBatchLocked() debe llamarse dentro de una transacción con el lote bloqueado.');
        }

        return $this->forBatch($batchId);
    }

    /**
     * Valor de un lote (C9): `batches.total_cost` + Σ `total_cost` con signo de sus
     * movimientos que no son la entrada inicial (`purchase_in` o `butchery_out`).
     * Un movimiento sin `total_cost` (anterior a la columna) se valora con
     * round(quantity × unit_cost) al centavo, half-up. Nunca es saldo × unit_cost.
     */
    public function valueForBatch(int $batchId): Money
    {
        $total = Batch::query()->whereKey($batchId)->value('total_cost');
        $value = Money::fromString($total === null ? '0' : (string) $total);

        $movements = InventoryMovement::query()
            ->where('batch_id', $batchId)
            ->whereNotIn('type', [MovementType::PurchaseIn->value, MovementType::ButcheryOut->value])
            ->get(['quantity', 'unit_cost', 'total_cost']);

        foreach ($movements as $movement) {
            $amount = $movement->total_cost !== null
                ? Money::fromString((string) $movement->total_cost)
                : UnitAmount::fromString((string) $movement->unit_cost)->times((string) $movement->quantity);

            $value = $value->add($amount);
        }

        return $value;
    }

    /**
     * Valor del lote para usar dentro de una transacción con el lote bloqueado (ver forBatchLocked).
     */
    public function valueForBatchLocked(int $batchId): Money
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('valueForBatchLocked() debe llamarse dentro de una transacción con el lote bloqueado.');
        }

        return $this->valueForBatch($batchId);
    }

    /**
     * Lotes activos (saldo > 0) en una sola consulta agregada sobre
     * inventory_movements(batch_id), con `balance` como atributo string de 3 decimales.
     *
     * @return Collection<int, Batch>
     */
    public function activeBatches(?int $productId = null, ?ProductType $productType = null): Collection
    {
        $balances = InventoryMovement::query()
            ->selectRaw('batch_id, SUM(quantity) as balance')
            ->groupBy('batch_id');

        $query = Batch::query()
            ->joinSub($balances, 'balances', 'balances.batch_id', '=', 'batches.id')
            ->where('balances.balance', '>', 0)
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.id');

        if ($productId !== null) {
            $query->where('batches.product_id', $productId);
        }

        if ($productType !== null) {
            $query->whereHas('product', fn ($product) => $product->where('product_type', $productType->value));
        }

        return $query->get()->each(
            fn (Batch $batch) => $batch->setAttribute('balance', $this->normalize($batch->getAttribute('balance')))
        );
    }

    /**
     * Lotes contables (saldo ≠ 0: activos positivos y lotes con saldo negativo por BR-17)
     * para sesiones de conteo físico, excluyendo únicamente lotes agotados en 0,000 kg.
     *
     * @return Collection<int, Batch>
     */
    public function countableBatches(): Collection
    {
        $balances = InventoryMovement::query()
            ->selectRaw('batch_id, SUM(quantity) as balance')
            ->groupBy('batch_id');

        return Batch::query()
            ->joinSub($balances, 'balances', 'balances.batch_id', '=', 'batches.id')
            ->where('balances.balance', '!=', 0)
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.id')
            ->get()
            ->each(
                fn (Batch $batch) => $batch->setAttribute('balance', $this->normalize($batch->getAttribute('balance')))
            );
    }

    /**
     * Lotes con saldo y valor calculados en una sola consulta agregada sobre el
     * kardex (sin N+1). Une cada lote con sus totales como `balances`:
     * `balances.balance` = Σ quantity y `balances.value_adjustment` = Σ del monto
     * con signo de los movimientos que no son la entrada inicial (misma regla de
     * `valueForBatch`; sin `total_cost`, round(quantity × unit_cost) al centavo).
     * No selecciona columnas ni filtra el saldo: el llamador decide.
     *
     * @return Builder<Batch>
     */
    public function batchesWithTotals(): Builder
    {
        $initial = "'".MovementType::PurchaseIn->value."', '".MovementType::ButcheryOut->value."'";

        $totals = InventoryMovement::query()
            ->toBase()
            ->selectRaw(
                'batch_id, SUM(quantity) AS balance, '
                ."COALESCE(SUM(CASE WHEN type NOT IN ({$initial}) THEN COALESCE(total_cost, ROUND(quantity * unit_cost, 2)) ELSE 0 END), 0) AS value_adjustment"
            )
            ->groupBy('batch_id');

        return Batch::query()->joinSub($totals, 'balances', 'balances.batch_id', '=', 'batches.id');
    }

    /**
     * Pantalla de inventario: lotes con saldo distinto de cero (activos y con saldo
     * negativo, BR-17) con `balance` y `lot_value` como atributos. Los lotes vacíos no salen.
     *
     * @return Builder<Batch>
     */
    public function listedBatches(): Builder
    {
        return $this->batchesWithTotals()
            ->where('balances.balance', '<>', 0)
            ->select('batches.*', 'balances.balance')
            ->selectRaw('(batches.total_cost + balances.value_adjustment) AS lot_value');
    }

    /**
     * Restringe a los lotes activos (saldo > 0) que vencen entre hoy y dentro de
     * `$days` días, ambos inclusive. La fecha de `expires_at` se compara como fecha
     * UTC, sin convertir a Caracas (§4.0 del ODD M4); un lote ya vencido no entra.
     * «Hoy» es el día calendario de Caracas (`todayUtc()`): un lote que vence hoy no
     * figura vencido ni queda fuera de la ventana entre las 20:00 y las 24:00.
     *
     * @param  Builder<Batch>  $query  Consulta que ya une `balances` (batchesWithTotals)
     * @return Builder<Batch>
     */
    public function expiringWithin(Builder $query, int $days, ?CarbonImmutable $now = null): Builder
    {
        $today = $this->todayUtc($now);

        return $query
            ->where('balances.balance', '>', 0)
            ->whereRaw('CAST(batches.expires_at AS date) BETWEEN ? AND ?', [
                $today->toDateString(),
                $today->addDays($days)->toDateString(),
            ]);
    }

    /**
     * «Hoy» para comparar vencimientos, expresado como medianoche UTC.
     *
     * `expires_at` se guarda como medianoche UTC y se compara como fecha UTC, sin convertir a
     * Caracas (§4.0 del ODD M4); lo que sí manda es el día calendario de la oficina (C13).
     * `config('app.timezone')` y la sesión de PostgreSQL están en UTC: entre las 20:00 y las
     * 24:00 de Caracas la fecha UTC ya avanzó un día, así que `now('UTC')` adelanta «hoy» y da
     * por vencido un lote que todavía vence hoy. Por eso se toma la fecha de `America/Caracas`
     * y se reinterpreta en UTC, que es la misma convención de fecha del job diario de
     * vencimientos (`CheckBatchExpiryNotificationsJob`).
     */
    public function todayUtc(?CarbonImmutable $now = null): CarbonImmutable
    {
        if ($now !== null) {
            return $now->setTimezone('UTC')->startOfDay();
        }

        return CarbonImmutable::parse(
            CarbonImmutable::now()->setTimezone(DisplayTimezone::CARACAS)->toDateString(),
            'UTC',
        );
    }

    /**
     * Fija el formato de salida: string con 3 decimales ('0.000' si no hay movimientos).
     */
    private function normalize(mixed $sum): string
    {
        if ($sum === null || $sum === '') {
            return self::ZERO;
        }

        return (string) (new Number((string) $sum))->round(3);
    }
}
