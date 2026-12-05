<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductType;
use App\Domain\Settings\Models\ExchangeRate;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\UnitAmount;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BR-28 / BR-04 / BR-12 / BR-02 / DEC-01 (C) / C9 / C13: pestaña «Referencia de catálogo» del
 * reporte de margen por corte.
 *
 * Solo lectura (C3/C4), sin ventas ni devoluciones: compara el precio detal vigente (BR-04) con el
 * último costo asignado de un despiece cerrado (BR-12), para saber si el precio de lista actual cubre
 * el costo del último despiece incluso en cortes que todavía no se vendieron en el período.
 *
 * - Precio: `product_prices` con `price_list = 'detail'` (una fila por producto, sin vigencia
 *   histórica). Si está en VES se normaliza a USD con `ExchangeRate::current()` (BR-02), la misma
 *   conversión VES → USD de `SaleCalculator` (C13).
 * - Último costo: la última línea de `butchery_order_lines` de una orden `closed` con
 *   `actual_weight_kg > 0`, por `closed_at DESC, id DESC` (las abiertas y anuladas quedan fuera). El
 *   costo por unidad es `allocated_cost / actual_weight_kg` con 4 decimales; su moneda y su tasa son
 *   las del lote de salida (`output_batch_id → batches.currency / exchange_rate`), así que un lote en
 *   VES se divide por la tasa con la que nació (C13).
 * - Sin precio o sin despiece cerrado la fila queda en «—» y no entra en los totales: nunca se asume
 *   precio ni costo cero. Un lote en VES sin tasa tampoco se normaliza: la fila queda marcada.
 */
final class CatalogReferenceMarginQuery
{
    /**
     * Referencia de catálogo de los productos activos.
     *
     * @return array{
     *     product_type: string,
     *     rows: list<array{
     *         product_id: int,
     *         product_name: string,
     *         unit: string,
     *         product_type: string,
     *         price_amount: string|null,
     *         price_currency: string|null,
     *         price_usd: string|null,
     *         cost_usd: string|null,
     *         margin_usd: string|null,
     *         margin_percent: string|null,
     *         margin_bar: int|null,
     *         closed_at_local: string|null,
     *         missing_price: bool,
     *         missing_cost: bool,
     *     }>,
     *     totals: array{
     *         products: int,
     *         with_price: int,
     *         with_cost: int,
     *         covered: int,
     *         coverage_percent: string,
     *         margin_percent: string|null,
     *     },
     * }
     */
    public function execute(?ProductType $productType = ProductType::Derived): array
    {
        $products = Product::query()
            ->where('active', true)
            ->when($productType !== null, fn ($query) => $query->where('product_type', $productType->value))
            ->with(['prices' => fn ($query) => $query->where('price_list', PriceList::Detail->value)])
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'product_type']);

        $productIds = $products->pluck('id')->all();
        $latestCosts = $this->latestClosedCosts($productIds);
        $currentRate = ExchangeRate::current()?->rate;
        $rate = $currentRate === null ? null : (string) $currentRate;

        $rows = [];
        $withPrice = 0;
        $withCost = 0;
        $covered = 0;
        $sumPrice = new Number('0');
        $sumMargin = new Number('0');

        foreach ($products as $product) {
            $price = $product->prices->first();
            $cost = $latestCosts[$product->id] ?? null;

            $priceUsd = $price === null
                ? null
                : $this->normalize((string) $price->amount, (string) $price->currency, $rate);

            $costUsd = $cost === null ? null : $this->costInUsd($cost);

            $marginUsd = $priceUsd === null || $costUsd === null
                ? null
                : (string) DecimalScale::round(DecimalScale::parse($priceUsd)->sub(DecimalScale::parse($costUsd)), 4);

            $marginPercent = $marginUsd === null ? null : $this->percentOf($marginUsd, $priceUsd);

            if ($price !== null) {
                $withPrice++;
            }

            if ($costUsd !== null) {
                $withCost++;
            }

            if ($priceUsd !== null && $costUsd !== null && $marginUsd !== null) {
                $covered++;
                $sumPrice = $sumPrice + DecimalScale::parse($priceUsd);
                $sumMargin = $sumMargin + DecimalScale::parse($marginUsd);
            }

            $rows[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit' => $product->unit->value,
                'product_type' => $product->product_type->value,
                'price_amount' => $price === null ? null : (string) $price->amount,
                'price_currency' => $price === null ? null : strtoupper($price->currency),
                'price_usd' => $priceUsd,
                'cost_usd' => $costUsd,
                'margin_usd' => $marginUsd,
                'margin_percent' => $marginPercent,
                'margin_bar' => $marginPercent === null ? null : $this->barPercent($marginPercent),
                'closed_at_local' => $cost === null ? null : $this->localDate($cost['closed_at']),
                'missing_price' => $price === null,
                'missing_cost' => $costUsd === null,
            ];
        }

        $productCount = count($rows);

        return [
            'product_type' => $productType === null ? 'all' : $productType->value,
            'rows' => $rows,
            'totals' => [
                'products' => $productCount,
                'with_price' => $withPrice,
                'with_cost' => $withCost,
                'covered' => $covered,
                'coverage_percent' => $productCount === 0
                    ? '0.00'
                    : (string) DecimalScale::round(
                        (new Number((string) $covered))->div((string) $productCount, 12) * new Number('100'),
                        2,
                    ),
                'margin_percent' => $sumPrice->compare(new Number('0')) === 0
                    ? null
                    : (string) DecimalScale::round($sumMargin->div($sumPrice, 12) * new Number('100'), 2),
            ],
        ];
    }

    /**
     * Último costo asignado de despiece por producto: la línea de la orden cerrada más reciente
     * (`closed_at DESC, id DESC`) con peso real > 0, con la moneda y la tasa de su lote de salida.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{allocated_cost: string, actual_weight_kg: string, currency: string, exchange_rate: string, closed_at: string|null}>
     */
    private function latestClosedCosts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $rows = DB::table('butchery_order_lines')
            ->join('butchery_orders', 'butchery_orders.id', '=', 'butchery_order_lines.order_id')
            ->leftJoin('batches', 'batches.id', '=', 'butchery_order_lines.output_batch_id')
            ->where('butchery_orders.status', 'closed')
            ->where('butchery_order_lines.actual_weight_kg', '>', 0)
            ->whereIn('butchery_order_lines.cut_product_id', $productIds)
            ->selectRaw('DISTINCT ON (butchery_order_lines.cut_product_id) butchery_order_lines.cut_product_id AS product_id')
            ->selectRaw('butchery_order_lines.allocated_cost AS allocated_cost')
            ->selectRaw('butchery_order_lines.actual_weight_kg AS actual_weight_kg')
            ->selectRaw('batches.currency AS currency')
            ->selectRaw('batches.exchange_rate AS exchange_rate')
            ->selectRaw('butchery_orders.closed_at AS closed_at')
            ->orderByRaw('butchery_order_lines.cut_product_id')
            ->orderByRaw('butchery_orders.closed_at DESC NULLS LAST')
            ->orderByRaw('butchery_order_lines.id DESC')
            ->get();

        $costs = [];

        foreach ($rows as $row) {
            $data = (array) $row;

            $costs[(int) ($data['product_id'] ?? 0)] = [
                'allocated_cost' => $this->decimalString($data['allocated_cost'] ?? null),
                'actual_weight_kg' => $this->decimalString($data['actual_weight_kg'] ?? null),
                'currency' => $this->decimalString($data['currency'] ?? null, 'USD'),
                'exchange_rate' => $this->decimalString($data['exchange_rate'] ?? null, '0'),
                'closed_at' => is_string($data['closed_at'] ?? null) ? $data['closed_at'] : null,
            ];
        }

        return $costs;
    }

    /**
     * Costo por unidad en USD: `allocated_cost / actual_weight_kg` con 4 decimales (BR-01) y, si su
     * lote de salida está en VES, dividido por la tasa con la que nació el lote (C13). Devuelve null
     * cuando no hay peso real o cuando un lote en VES no tiene tasa para normalizar.
     *
     * @param  array{allocated_cost: string, actual_weight_kg: string, currency: string, exchange_rate: string, closed_at: string|null}  $cost
     */
    private function costInUsd(array $cost): ?string
    {
        $weight = DecimalScale::parse($cost['actual_weight_kg']);

        if ($weight->compare(new Number('0')) <= 0) {
            return null;
        }

        $unit = UnitAmount::fromTotal(Money::fromString($cost['allocated_cost']), $cost['actual_weight_kg']);

        if (strtoupper(trim($cost['currency'])) !== 'VES') {
            return $unit->toStorageString();
        }

        if ($cost['exchange_rate'] === '' || DecimalScale::parse($cost['exchange_rate'])->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round($unit->toNumber()->div($cost['exchange_rate'], 12), 4);
    }

    /**
     * Precio unitario normalizado a USD con 4 decimales: el de VES se divide por la tasa vigente
     * (BR-02). Sin tasa devuelve null: la tasa no se inventa.
     */
    private function normalize(string $amount, string $currency, ?string $rate): ?string
    {
        if (strtoupper(trim($currency)) !== 'VES') {
            return (string) DecimalScale::round($amount, 4);
        }

        if ($rate === null || trim($rate) === '' || DecimalScale::parse($rate)->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round(DecimalScale::parse($amount)->div($rate, 12), 4);
    }

    /**
     * Margen porcentual de referencia con 2 decimales, o null cuando el precio es cero.
     */
    private function percentOf(string $margin, string $price): ?string
    {
        $priceValue = DecimalScale::parse($price);

        if ($priceValue->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round(
            DecimalScale::parse($margin)->div($priceValue, 12) * new Number('100'),
            2,
        );
    }

    /**
     * Porcentaje entero 0..100 para la barra de margen: se calcula en el servidor (C5).
     */
    private function barPercent(string $percent): int
    {
        return max(0, min(100, (int) (string) DecimalScale::round($percent, 0)));
    }

    /**
     * Fecha de cierre de la orden en America/Caracas (C13), o null si la fila no la trae.
     */
    private function localDate(?string $closedAt): ?string
    {
        if ($closedAt === null || trim($closedAt) === '') {
            return null;
        }

        return CarbonImmutable::parse($closedAt, 'UTC')
            ->setTimezone(DisplayTimezone::CARACAS)
            ->format('d/m/Y');
    }

    /**
     * Texto decimal exacto de un valor de la base, con el valor por defecto si viene vacío o nulo.
     */
    private function decimalString(mixed $value, string $default = '0'): string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return $default;
    }
}
