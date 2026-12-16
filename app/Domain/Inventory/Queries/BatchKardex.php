<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Queries;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Purchasing\Models\PurchaseLine;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleReturn;
use App\Support\DisplayTimezone;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use BcMath\Number;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * BR-14/C10: kardex de un lote para la pantalla de inventario. Una fila por
 * movimiento, del más nuevo al más viejo, con el saldo corrido (Σ de los movimientos
 * hasta ese renglón). Solo lectura. Las horas salen en America/Caracas (C13).
 * Aritmética con BcMath\Number; sin decimales binarios (C9).
 */
class BatchKardex
{
    /**
     * @return array{
     *     code: string,
     *     product: string,
     *     subtitle: string,
     *     balance: string,
     *     rows: list<array{id: int, label: string, icon: string, tone: string, occurred_at: string, reference: ?string, quantity: string, running_balance: string, reason: ?string, responsible: ?string}>
     * }
     */
    public function forBatch(Batch $batch): array
    {
        $movements = InventoryMovement::query()
            ->where('batch_id', $batch->id)
            ->with('responsible:id,name')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        $references = $this->referenceLabels($movements->all());

        $running = new Number('0');
        $rows = [];

        foreach ($movements as $movement) {
            $quantity = new Number((string) $movement->quantity);
            $running += $quantity;

            $type = MovementType::tryFrom($movement->type);
            $withReason = $type !== null && (str_starts_with($type->value, 'shrinkage_') || $type === MovementType::CountAdjustment);

            $rows[] = [
                'id' => $movement->id,
                'label' => $type?->label() ?? $movement->type,
                'icon' => $type?->icon() ?? 'heroicon-o-arrows-right-left',
                'tone' => $type?->tone() ?? 'neutral',
                'occurred_at' => $this->displayDateTime($movement->occurred_at),
                'reference' => $references[$movement->reference_type.'#'.$movement->reference_id] ?? null,
                'quantity' => $this->signed($quantity),
                'running_balance' => EsVeNumberFormatter::formatKg((string) $running->round(3)),
                'reason' => $withReason ? $movement->reason : null,
                'responsible' => $withReason ? $movement->responsible?->name : null,
            ];
        }

        return [
            'code' => $batch->code,
            'product' => $batch->product->name ?? '—',
            'subtitle' => $this->subtitle($batch),
            'balance' => (string) $running->round(3),
            'rows' => array_reverse($rows),
        ];
    }

    /** «Del despiece D-0118 · costo $ 4,65 /kg» (o «De la compra #12»). */
    private function subtitle(Batch $batch): string
    {
        $cost = 'Costo '.Money::display((string) $batch->unit_cost, $batch->currency).' /kg';

        $origin = match ($batch->source_type) {
            'butchery_order_line' => ($code = $this->butcheryCodeOfLine((int) $batch->source_id)) !== null ? "Del despiece {$code}" : null,
            'purchase_line' => ($purchaseId = PurchaseLine::query()->whereKey($batch->source_id)->value('purchase_id')) !== null ? "De la compra #{$purchaseId}" : null,
            default => null,
        };

        return $origin === null ? $cost : "{$origin} · ".lcfirst($cost);
    }

    private function butcheryCodeOfLine(int $lineId): ?string
    {
        return ButcheryOrderLine::query()->with('order:id,code')->find($lineId)?->order?->code;
    }

    /**
     * Referencia legible de cada movimiento, resuelta en consultas por tipo (sin N+1).
     *
     * @param  list<InventoryMovement>  $movements
     * @return array<string, string> clave `tipo#id` => texto
     */
    private function referenceLabels(array $movements): array
    {
        $ids = [];
        foreach ($movements as $movement) {
            if ($movement->reference_type !== null && $movement->reference_id !== null) {
                $ids[$movement->reference_type][] = $movement->reference_id;
            }
        }

        $labels = [];

        foreach (ButcheryOrderLine::query()->with('order:id,code')->whereIn('id', $ids['butchery_order_line'] ?? [])->get() as $line) {
            $labels['butchery_order_line#'.$line->id] = 'Despiece '.$line->order?->code;
        }

        foreach (ButcheryOrder::query()->whereIn('id', $ids['butchery_order'] ?? [])->get(['id', 'code']) as $order) {
            $labels['butchery_order#'.$order->id] = 'Despiece '.$order->code;
        }

        foreach (InventoryCount::query()->whereIn('id', $ids['inventory_count'] ?? [])->get(['id', 'code']) as $count) {
            $labels['inventory_count#'.$count->id] = 'Conteo '.$count->code;
        }

        foreach (PurchaseLine::query()->whereIn('id', $ids['purchase_line'] ?? [])->get(['id', 'purchase_id']) as $line) {
            $labels['purchase_line#'.$line->id] = 'Compra #'.$line->purchase_id;
        }

        foreach (Sale::query()->whereIn('id', $ids['sale'] ?? [])->get(['id', 'code']) as $sale) {
            $labels['sale#'.$sale->id] = 'Venta '.$sale->code;
        }

        foreach (SaleReturn::query()->with('sale:id,code')->whereIn('id', $ids['sale_return'] ?? [])->get(['id', 'sale_id']) as $return) {
            $labels['sale_return#'.$return->id] = 'Devolución '.($return->sale !== null ? $return->sale->code : '#'.$return->id);
        }

        return $labels;
    }

    /** Fecha y hora en Caracas: «20/11/2026 10:30 p. m.» (design.md §4, C13). */
    private function displayDateTime(DateTimeInterface|string $moment): string
    {
        $local = CarbonImmutable::parse($moment, 'UTC')->setTimezone(DisplayTimezone::CARACAS);

        return $local->format('d/m/Y g:i').($local->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }

    /** Cantidad con signo explícito (2 decimales si el tercero es 0; 3 si no): «+20,00», «-3,756». */
    private function signed(Number $quantity): string
    {
        $text = EsVeNumberFormatter::formatKg((string) $quantity->round(3));

        return $quantity->compare(new Number('0')) > 0 ? '+'.$text : $text;
    }
}
