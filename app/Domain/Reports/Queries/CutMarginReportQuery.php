<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\MovementType;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Sales\Enums\SaleStatus;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BR-28 / BR-12 / BR-13 / DEC-01 (C) / DEC-08 / C5 / C9 / C13: pestaña «Margen realizado» del
 * reporte de margen por corte.
 *
 * Solo lectura (C3/C4). Por producto vendido en el período con ventas confirmadas
 * (`sales.sold_at` en `[fromUtc, toExclusiveUtc)`, C13): cantidad neta vendida, ingreso neto de IVA,
 * costo en USD, precio y costo promedio por unidad y margen (BR-28: precio de venta − costo asignado
 * de BR-12).
 *
 * - Costo en USD sin mezclar monedas (C9/C13): cada movimiento `sale_out` de la venta aporta el costo
 *   de su lote. Si el lote está en USD el monto ya es USD (y coincide con `sale_lines.cost_total`);
 *   si el lote está en VES se divide por su `exchange_rate` y se redondea una sola vez al centavo.
 * - Devoluciones (DEC-08): cada devolución se atribuye a la venta que la originó, sin filtrar por
 *   `sale_returns.returned_at`, porque el margen mide la rentabilidad de lo vendido en el período. Se
 *   restan cantidad, ingreso neto de IVA e costo proporcional con redondeo telescópico, de modo que el
 *   residuo cae en la última devolución de la línea y devolver el 100 % deja el margen en cero exacto.
 * - Costo incompleto: se marca el corte cuando alguna de sus ventas tiene `needs_inventory_adjustment`
 *   (faltante offline sin lote, costo 0) o cuando un lote en VES no tiene tasa para normalizar a USD.
 */
final class CutMarginReportQuery
{
    /**
     * Reporte de margen realizado del período.
     *
     * @return array{
     *     range: array{from: string, to: string, label: string},
     *     product_type: string,
     *     rows: list<array{
     *         product_id: int,
     *         product_name: string,
     *         unit: string,
     *         product_type: string,
     *         quantity: string,
     *         avg_price_usd: string|null,
     *         avg_cost_usd: string|null,
     *         revenue_usd: string,
     *         revenue_ves: string,
     *         cost_usd: string,
     *         margin_usd: string,
     *         margin_percent: string|null,
     *         margin_bar: int,
     *         has_incomplete_cost: bool,
     *     }>,
     *     totals: array{
     *         products: int,
     *         quantity: string,
     *         revenue_usd: string,
     *         revenue_ves: string,
     *         cost_usd: string,
     *         margin_usd: string,
     *         margin_percent: string|null,
     *         incomplete_products: int,
     *     },
     * }
     */
    public function execute(DateRange $range, ?ProductType $productType = ProductType::Derived): array
    {
        $lines = $this->saleLines($range->fromUtc, $range->toExclusiveUtc, $productType);

        $rows = [];
        $totals = [
            'products' => 0,
            'quantity' => new Number('0'),
            'revenue_usd' => Money::zero(),
            'revenue_ves' => Money::zero(),
            'cost_usd' => Money::zero(),
            'margin_usd' => Money::zero(),
            'incomplete_products' => 0,
        ];

        if ($lines !== []) {
            $costs = $this->movementCostsUsd($lines);
            $returns = $this->returnsBySaleLine(array_column($lines, 'line_id'));

            /** @var array<int, array{
             *     product_name: string,
             *     unit: string,
             *     product_type: string,
             *     quantity: Number,
             *     revenue_usd: Money,
             *     revenue_ves: Money,
             *     cost_usd: Money,
             *     incomplete: bool,
             * }> $byProduct
             */
            $byProduct = [];

            foreach ($lines as $line) {
                $key = $line['sale_id'].':'.$line['product_id'];
                $quantity = new Number($line['quantity']);
                $revenueUsd = Money::fromString($line['line_subtotal_usd']);
                $revenueVes = Money::fromString($line['line_subtotal_ves']);
                $costUsd = $costs['costs'][$key] ?? Money::fromString($line['cost_total']);

                // Devoluciones atribuidas a la venta que las originó (DEC-08), con redondeo telescópico (C9).
                $returned = $this->returnedShares(
                    $returns[$line['line_id']] ?? [],
                    $quantity,
                    $revenueUsd,
                    $revenueVes,
                    $costUsd,
                );

                $product = $byProduct[$line['product_id']] ?? [
                    'product_name' => $line['product_name'],
                    'unit' => $line['unit'],
                    'product_type' => $line['product_type'],
                    'quantity' => new Number('0'),
                    'revenue_usd' => Money::zero(),
                    'revenue_ves' => Money::zero(),
                    'cost_usd' => Money::zero(),
                    'incomplete' => false,
                ];

                $product['quantity'] = $product['quantity'] + $returned['net_quantity'];
                $product['revenue_usd'] = $product['revenue_usd']->add($returned['net_revenue_usd']);
                $product['revenue_ves'] = $product['revenue_ves']->add($returned['net_revenue_ves']);
                $product['cost_usd'] = $product['cost_usd']->add($returned['net_cost_usd']);
                $product['incomplete'] = $product['incomplete']
                    || $line['needs_inventory_adjustment']
                    || isset($costs['missing_rate'][$key]);

                $byProduct[$line['product_id']] = $product;
            }

            foreach ($byProduct as $productId => $product) {
                $marginUsd = $product['revenue_usd']->sub($product['cost_usd']);
                $marginPercent = $this->percentOf($marginUsd, $product['revenue_usd']);

                $rows[] = [
                    'product_id' => $productId,
                    'product_name' => $product['product_name'],
                    'unit' => $product['unit'],
                    'product_type' => $product['product_type'],
                    'quantity' => (string) DecimalScale::round($product['quantity'], 3),
                    'avg_price_usd' => $this->unitValue($product['revenue_usd'], $product['quantity']),
                    'avg_cost_usd' => $this->unitValue($product['cost_usd'], $product['quantity']),
                    'revenue_usd' => $product['revenue_usd']->toInternalString(),
                    'revenue_ves' => $product['revenue_ves']->toInternalString(),
                    'cost_usd' => $product['cost_usd']->toInternalString(),
                    'margin_usd' => $marginUsd->toInternalString(),
                    'margin_percent' => $marginPercent,
                    'margin_bar' => $this->barPercent($marginPercent),
                    'has_incomplete_cost' => $product['incomplete'],
                ];

                $totals['quantity'] = $totals['quantity'] + $product['quantity'];
                $totals['revenue_usd'] = $totals['revenue_usd']->add($product['revenue_usd']);
                $totals['revenue_ves'] = $totals['revenue_ves']->add($product['revenue_ves']);
                $totals['cost_usd'] = $totals['cost_usd']->add($product['cost_usd']);
                $totals['margin_usd'] = $totals['margin_usd']->add($marginUsd);

                if ($product['incomplete']) {
                    $totals['incomplete_products']++;
                }
            }

            $rows = $this->sortByMargin($rows);
        }

        return [
            'range' => [
                'from' => $range->fromLocalDate(),
                'to' => $range->toLocalDate(),
                'label' => $range->label(),
            ],
            'product_type' => $productType === null ? 'all' : $productType->value,
            'rows' => $rows,
            'totals' => [
                'products' => count($rows),
                'quantity' => (string) DecimalScale::round($totals['quantity'], 3),
                'revenue_usd' => $totals['revenue_usd']->toInternalString(),
                'revenue_ves' => $totals['revenue_ves']->toInternalString(),
                'cost_usd' => $totals['cost_usd']->toInternalString(),
                'margin_usd' => $totals['margin_usd']->toInternalString(),
                'margin_percent' => $this->percentOf($totals['margin_usd'], $totals['revenue_usd']),
                'incomplete_products' => $totals['incomplete_products'],
            ],
        ];
    }

    /**
     * Líneas de las ventas confirmadas del período con el producto de cada una.
     *
     * @return list<array{
     *     line_id: int,
     *     sale_id: int,
     *     product_id: int,
     *     product_name: string,
     *     unit: string,
     *     product_type: string,
     *     quantity: string,
     *     line_subtotal_usd: string,
     *     line_subtotal_ves: string,
     *     cost_total: string,
     *     needs_inventory_adjustment: bool,
     * }>
     */
    private function saleLines(CarbonImmutable $from, CarbonImmutable $to, ?ProductType $productType): array
    {
        $query = DB::table('sale_lines')
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->join('products', 'products.id', '=', 'sale_lines.product_id')
            ->where('sales.status', SaleStatus::Confirmed->value)
            ->where('sales.sold_at', '>=', $from)
            ->where('sales.sold_at', '<', $to)
            ->selectRaw('sale_lines.id AS line_id')
            ->selectRaw('sale_lines.sale_id AS sale_id')
            ->selectRaw('sale_lines.product_id AS product_id')
            ->selectRaw('products.name AS product_name')
            ->selectRaw('products.unit AS unit')
            ->selectRaw('products.product_type AS product_type')
            ->selectRaw('sale_lines.quantity AS quantity')
            ->selectRaw('sale_lines.line_subtotal_usd AS line_subtotal_usd')
            ->selectRaw('sale_lines.line_subtotal_ves AS line_subtotal_ves')
            ->selectRaw('sale_lines.cost_total AS cost_total')
            ->selectRaw('sales.needs_inventory_adjustment AS needs_inventory_adjustment')
            ->orderBy('sale_lines.id');

        if ($productType !== null) {
            $query->where('products.product_type', $productType->value);
        }

        $lines = [];

        foreach ($query->get() as $row) {
            $data = (array) $row;

            $lines[] = [
                'line_id' => (int) ($data['line_id'] ?? 0),
                'sale_id' => (int) ($data['sale_id'] ?? 0),
                'product_id' => (int) ($data['product_id'] ?? 0),
                'product_name' => (string) ($data['product_name'] ?? ''),
                'unit' => (string) ($data['unit'] ?? ''),
                'product_type' => (string) ($data['product_type'] ?? ''),
                'quantity' => $this->decimalString($data['quantity'] ?? null),
                'line_subtotal_usd' => $this->decimalString($data['line_subtotal_usd'] ?? null, '0'),
                'line_subtotal_ves' => $this->decimalString($data['line_subtotal_ves'] ?? null, '0'),
                'cost_total' => $this->decimalString($data['cost_total'] ?? null, '0'),
                'needs_inventory_adjustment' => (bool) ($data['needs_inventory_adjustment'] ?? false),
            ];
        }

        return $lines;
    }

    /**
     * Costo en USD de lo consumido por cada venta y producto, leído del kardex con la moneda y la
     * tasa de cada lote (C9/C13). Un lote en VES se divide por la tasa guardada con el lote; un lote
     * en VES sin tasa válida aporta 0 y queda marcado como costo incompleto (no se inventa una tasa).
     *
     * @param  list<array{sale_id: int, product_id: int}>  $lines
     * @return array{costs: array<string, Money>, missing_rate: array<string, true>}
     */
    private function movementCostsUsd(array $lines): array
    {
        $saleIds = array_values(array_unique(array_column($lines, 'sale_id')));
        $productIds = array_values(array_unique(array_column($lines, 'product_id')));

        $rows = DB::table('inventory_movements')
            ->join('batches', 'batches.id', '=', 'inventory_movements.batch_id')
            ->where('inventory_movements.reference_type', 'sale')
            ->where('inventory_movements.type', MovementType::SaleOut->value)
            ->whereIn('inventory_movements.reference_id', $saleIds)
            ->whereIn('batches.product_id', $productIds)
            ->selectRaw('inventory_movements.reference_id AS sale_id')
            ->selectRaw('batches.product_id AS product_id')
            ->selectRaw('batches.currency AS currency')
            ->selectRaw('batches.exchange_rate AS exchange_rate')
            ->selectRaw('inventory_movements.total_cost AS total_cost')
            ->orderBy('inventory_movements.id')
            ->get();

        /** @var array<string, Money> $costs */
        $costs = [];
        /** @var array<string, true> $missingRate */
        $missingRate = [];

        foreach ($rows as $row) {
            $data = (array) $row;
            $key = ((int) ($data['sale_id'] ?? 0)).':'.((int) ($data['product_id'] ?? 0));
            $absolute = ltrim($this->decimalString($data['total_cost'] ?? null, '0'), '-');
            $amount = Money::fromString($absolute);

            $usd = $this->toUsd(
                $amount,
                $this->decimalString($data['currency'] ?? null, 'USD'),
                $this->decimalString($data['exchange_rate'] ?? null, '0'),
            );

            if ($usd === null) {
                $missingRate[$key] = true;
                $usd = Money::zero();
            }

            $costs[$key] = ($costs[$key] ?? Money::zero())->add($usd);
        }

        return ['costs' => $costs, 'missing_rate' => $missingRate];
    }

    /**
     * Devoluciones agrupadas por línea de venta, en el orden en que se registraron, para poder repartir
     * los montos de forma telescópica (C9).
     *
     * @param  list<int>  $saleLineIds
     * @return array<int, list<string>> cantidades devueltas por línea de venta
     */
    private function returnsBySaleLine(array $saleLineIds): array
    {
        if ($saleLineIds === []) {
            return [];
        }

        $rows = DB::table('sale_return_lines')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_lines.sale_return_id')
            ->whereIn('sale_return_lines.sale_line_id', $saleLineIds)
            ->selectRaw('sale_return_lines.sale_line_id AS sale_line_id')
            ->selectRaw('sale_return_lines.quantity AS quantity')
            ->orderBy('sale_returns.returned_at')
            ->orderBy('sale_returns.id')
            ->orderBy('sale_return_lines.id')
            ->get();

        /** @var array<int, list<string>> $returns */
        $returns = [];

        foreach ($rows as $row) {
            $data = (array) $row;
            $returns[(int) ($data['sale_line_id'] ?? 0)][] = $this->decimalString($data['quantity'] ?? null);
        }

        return $returns;
    }

    /**
     * Neto de una línea después de sus devoluciones, con redondeo telescópico por acumulado: cada
     * devolución resta lo que falta para el acumulado redondeado y el residuo cae en la última, así
     * devolver el 100 % deja exactamente cero y la suma nunca gana ni pierde centavos (C9).
     *
     * @param  list<string>  $returnedQuantities
     * @return array{
     *     net_quantity: Number,
     *     net_revenue_usd: Money,
     *     net_revenue_ves: Money,
     *     net_cost_usd: Money,
     * }
     */
    private function returnedShares(
        array $returnedQuantities,
        Number $quantity,
        Money $revenueUsd,
        Money $revenueVes,
        Money $costUsd,
    ): array {
        $cumulative = new Number('0');
        $allocatedUsd = Money::zero();
        $allocatedVes = Money::zero();
        $allocatedCost = Money::zero();

        foreach ($returnedQuantities as $returnedQuantity) {
            $cumulative = $cumulative + new Number($returnedQuantity);

            $cumulativeUsd = $this->share($revenueUsd, $cumulative, $quantity);
            $cumulativeVes = $this->share($revenueVes, $cumulative, $quantity);
            $cumulativeCost = $this->share($costUsd, $cumulative, $quantity);

            $allocatedUsd = $cumulativeUsd;
            $allocatedVes = $cumulativeVes;
            $allocatedCost = $cumulativeCost;
        }

        return [
            'net_quantity' => $quantity - $cumulative,
            'net_revenue_usd' => $revenueUsd->sub($allocatedUsd),
            'net_revenue_ves' => $revenueVes->sub($allocatedVes),
            'net_cost_usd' => $costUsd->sub($allocatedCost),
        ];
    }

    /**
     * Parte de un monto que corresponde a `$cumulative` unidades de un total de `$quantity`, redondeada
     * una sola vez al centavo (half-up). Con `$cumulative == $quantity` devuelve el monto completo.
     */
    private function share(Money $amount, Number $cumulative, Number $quantity): Money
    {
        if ($quantity->compare(new Number('0')) <= 0) {
            return Money::zero();
        }

        return Money::rounded(
            $amount->mul((string) DecimalScale::round($cumulative, 3))->div((string) $quantity, 12)
        );
    }

    /**
     * Monto en USD de un lote: si está en USD ya lo está; si está en VES se divide por su tasa y se
     * redondea una sola vez al centavo. Sin tasa válida devuelve null (no se inventa la tasa).
     */
    private function toUsd(Money $amount, string $currency, string $exchangeRate): ?Money
    {
        if (strtoupper(trim($currency)) !== 'VES') {
            return $amount;
        }

        if ($exchangeRate === '' || DecimalScale::parse($exchangeRate)->compare(new Number('0')) <= 0) {
            return null;
        }

        return Money::rounded($amount->div($exchangeRate, 12));
    }

    /**
     * Margen porcentual con 2 decimales, o null cuando el ingreso es cero (no se divide entre cero).
     */
    private function percentOf(Money $margin, Money $revenue): ?string
    {
        if ($revenue->compareTo(Money::zero()) === 0) {
            return null;
        }

        return (string) DecimalScale::round(
            $margin->toNumber()->div($revenue->toNumber(), 12) * new Number('100'),
            2,
        );
    }

    /**
     * Valor por unidad con 4 decimales (BR-01: precio y costo por kg son unitarios), o null sin unidades.
     */
    private function unitValue(Money $amount, Number $quantity): ?string
    {
        if ($quantity->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round($amount->toNumber()->div($quantity, 12), 4);
    }

    /**
     * Porcentaje entero 0..100 para la barra de margen (ProgressBar de docs/design.md §3). Se calcula
     * en el servidor (C5) y la vista solo dibuja.
     */
    private function barPercent(?string $percent): int
    {
        if ($percent === null) {
            return 0;
        }

        $value = (int) (string) DecimalScale::round($percent, 0);

        return max(0, min(100, $value));
    }

    /**
     * Ordena por margen porcentual descendente (como la sección «Margen por corte» de d-dashboard.html),
     * deja al final los cortes sin ingreso y desempata por margen en USD y nombre.
     *
     * @param  list<array{
     *     product_id: int,
     *     product_name: string,
     *     unit: string,
     *     product_type: string,
     *     quantity: string,
     *     avg_price_usd: string|null,
     *     avg_cost_usd: string|null,
     *     revenue_usd: string,
     *     revenue_ves: string,
     *     cost_usd: string,
     *     margin_usd: string,
     *     margin_percent: string|null,
     *     margin_bar: int,
     *     has_incomplete_cost: bool,
     * }>  $rows
     * @return list<array{
     *     product_id: int,
     *     product_name: string,
     *     unit: string,
     *     product_type: string,
     *     quantity: string,
     *     avg_price_usd: string|null,
     *     avg_cost_usd: string|null,
     *     revenue_usd: string,
     *     revenue_ves: string,
     *     cost_usd: string,
     *     margin_usd: string,
     *     margin_percent: string|null,
     *     margin_bar: int,
     *     has_incomplete_cost: bool,
     * }>
     */
    private function sortByMargin(array $rows): array
    {
        usort($rows, function (array $left, array $right): int {
            $leftPercent = $left['margin_percent'];
            $rightPercent = $right['margin_percent'];

            if ($leftPercent === null || $rightPercent === null) {
                if ($leftPercent !== $rightPercent) {
                    return $leftPercent === null ? 1 : -1;
                }
            } else {
                $comparison = DecimalScale::parse($rightPercent)->compare(DecimalScale::parse($leftPercent));

                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            $comparison = DecimalScale::parse($right['margin_usd'])->compare(DecimalScale::parse($left['margin_usd']));

            return $comparison !== 0 ? $comparison : strcmp($left['product_name'], $right['product_name']);
        });

        return $rows;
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
