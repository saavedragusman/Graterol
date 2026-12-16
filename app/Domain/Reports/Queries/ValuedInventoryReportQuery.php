<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\InventoryOverview;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Reports\Data\DateRange;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * DEC-06 / BR-14 / BR-15 / BR-17 / C5 / C9 / C13: reporte de inventario valorizado.
 *
 * Solo lectura (C3/C4): no escribe nada y no duplica fórmulas de Inventario. El valor de cada lote
 * es el mismo que ya suma `InventoryOverview::valueByCurrency()` —`batches.total_cost` más
 * `balances.value_adjustment`— y el saldo sale de `StockBalance::batchesWithTotals()` (BR-14). Solo
 * entran los lotes con saldo mayor que cero; los lotes con saldo negativo se informan aparte
 * (BR-17) y nunca restan del valor del inventario.
 *
 * Cada lote se valúa primero en su propia moneda y después se normaliza a USD con la tasa con la
 * que se compró el lote (`batches.exchange_rate`, C13): un lote en USD ya está en dólares y uno en
 * VES se divide por su tasa. Un lote en VES sin tasa no se normaliza —nunca se asume una tasa—: se
 * informa en su moneda y la fila queda marcada. Los bolívares y los dólares nunca se suman.
 *
 * Los lotes vivos se agrupan por producto y por moneda del lote (stock, lotes activos, costo
 * promedio en su moneda y valor en su moneda) y por producto se informa el valor normalizado y el
 * costo promedio ponderado sobre ese valor normalizado; el resumen por `products.product_type`
 * (materia prima, derivado y reventa) y el detalle por producto dentro de cada tipo completan la
 * vista gerencial.
 *
 * Las mermas del período elegido salen del kardex (BR-15) en el rango local de Caracas llevado a
 * UTC con límite superior exclusivo (C13): deshidratación, rebanado, vencimiento/decomiso y ajuste
 * por conteo negativo, en kg y valor al costo por moneda, más su equivalente normalizado a USD. El
 * período afecta solo las mermas: la valorización es a la fecha de consulta.
 *
 * Toda la aritmética es exacta con `BcMath\Number` y `Money` (C9); los kg van con 3 decimales,
 * los montos con 2 y los valores unitarios (costo promedio) con 4.
 *
 * @phpstan-type CurrencyLine array{
 *     currency: string,
 *     active_batches: int,
 *     stock: string,
 *     value: string,
 *     avg_cost: string,
 *     value_usd: string|null,
 *     normalized: bool,
 * }
 * @phpstan-type ProductRow array{
 *     product_id: int,
 *     name: string,
 *     product_type: string,
 *     product_type_label: string,
 *     unit: string,
 *     active_batches: int,
 *     stock: string,
 *     normalized_usd: string|null,
 *     avg_cost_usd: string|null,
 *     normalized: bool,
 *     expiring_batches: int,
 *     expired_batches: int,
 *     currency_breakdown: list<CurrencyLine>,
 * }
 * @phpstan-type TypeGroup array{
 *     type: string,
 *     label: string,
 *     product_count: int,
 *     active_batches: int,
 *     stock_by_unit: array<string, string>,
 *     value_by_currency: array<string, string>,
 *     normalized_usd: string|null,
 *     normalized: bool,
 *     expiring_batches: int,
 *     expired_batches: int,
 * }
 * @phpstan-type ShrinkageRow array{
 *     key: string,
 *     label: string,
 *     kg: string,
 *     value_by_currency: array<string, string>,
 *     normalized_usd: string|null,
 *     normalized: bool,
 * }
 * @phpstan-type NegativeBalance array{
 *     batch_id: int,
 *     batch_code: string,
 *     product_id: int,
 *     product_name: string,
 *     product_type: string,
 *     product_type_label: string,
 *     unit: string,
 *     currency: string,
 *     balance: string,
 * }
 * @phpstan-type ValuedReport array{
 *     range: array{from: string, to: string, label: string},
 *     expiry_alert_days: int,
 *     totals: array{
 *         active_batches: int,
 *         stock_by_unit: array<string, string>,
 *         value_by_currency: array<string, string>,
 *         normalized_usd: string|null,
 *         normalized: bool,
 *         unnormalized_products: int,
 *         expiring_batches: int,
 *         expired_batches: int,
 *     },
 *     rows: list<ProductRow>,
 *     types: list<TypeGroup>,
 *     shrinkage: array{types: list<ShrinkageRow>, total: array{
 *         kg: string,
 *         value_by_currency: array<string, string>,
 *         normalized_usd: string|null,
 *         normalized: bool,
 *     }},
 *     negative_balances: list<NegativeBalance>,
 * }
 */
final class ValuedInventoryReportQuery
{
    private const USD = 'USD';

    private const VES = 'VES';

    private const SCALE_KG = 3;

    private const SCALE_MONEY = 2;

    private const SCALE_UNIT = 4;

    /**
     * Tipos de merma de BR-15 agrupados como los muestra la pantalla: vencimiento y decomiso son la
     * misma pérdida para el dueño. El ajuste por conteo entra solo cuando la diferencia es negativa.
     *
     * @var array<string, array{label: string, types: list<MovementType>}>
     */
    private const SHRINKAGE_GROUPS = [
        'dehydration' => ['label' => 'Deshidratación', 'types' => [MovementType::ShrinkageDehydration]],
        'slicing' => ['label' => 'Rebanado', 'types' => [MovementType::ShrinkageSlicing]],
        'expiry' => ['label' => 'Vencimiento y decomiso', 'types' => [MovementType::ShrinkageExpiry, MovementType::ShrinkageConfiscation]],
        'count' => ['label' => 'Ajuste por conteo negativo', 'types' => [MovementType::CountAdjustment]],
    ];

    public function __construct(
        private readonly StockBalance $stock = new StockBalance,
        private readonly InventoryOverview $overview = new InventoryOverview,
    ) {}

    /**
     * Reporte completo: valorización a la fecha de consulta y mermas del período elegido.
     *
     * @return ValuedReport
     */
    public function execute(DateRange $range): array
    {
        $alertDays = $this->overview->expiryAlertDays();
        // Hoy es el día calendario de Caracas, no el de UTC (C13): si no, entre las 20:00 y las
        // 24:00 el lote que vence hoy figuraría vencido.
        $today = $this->stock->todayUtc();
        $expiryLimit = $today->addDays($alertDays);

        $currencyLines = [];
        $products = [];

        foreach ($this->activeBatches() as $row) {
            $type = ProductType::tryFrom($this->text($row->product_type));

            if ($type === null) {
                // Columna de tipo de producto no reconocida: nunca se inventa un tipo.
                continue;
            }

            $productId = (int) $row->product_id;
            $currency = $this->currency($this->text($row->currency));
            $stock = DecimalScale::parse($this->text($row->balance));
            $value = Money::rounded($this->nullableText($row->lot_value) ?? '0');
            $normalized = $this->normalizeToUsd($value->toNumber(), $currency, $this->nullableText($row->exchange_rate));
            $expiry = $this->expiryState($row->expires_at, $today, $expiryLimit);

            $lineKey = $productId.'|'.$currency;

            $currencyLines[$lineKey] ??= [
                'product_id' => $productId,
                'currency' => $currency,
                'active_batches' => 0,
                'stock' => new Number('0'),
                'value' => Money::zero(),
                'value_usd' => new Number('0'),
                'has_normalized' => false,
                'has_unnormalized' => false,
            ];

            $currencyLines[$lineKey]['active_batches']++;
            $currencyLines[$lineKey]['stock'] = $currencyLines[$lineKey]['stock']->add($stock);
            $currencyLines[$lineKey]['value'] = $currencyLines[$lineKey]['value']->add($value);

            $products[$productId] ??= [
                'product_id' => $productId,
                'name' => $this->text($row->product_name),
                'type' => $type,
                'unit' => $this->text($row->unit),
                'active_batches' => 0,
                'stock' => new Number('0'),
                'value_by_currency' => [],
                'value_usd' => new Number('0'),
                'has_normalized' => false,
                'has_unnormalized' => false,
                'expiring_batches' => 0,
                'expired_batches' => 0,
            ];

            $products[$productId]['active_batches']++;
            $products[$productId]['stock'] = $products[$productId]['stock']->add($stock);
            $products[$productId]['value_by_currency'][$currency]
                = ($products[$productId]['value_by_currency'][$currency] ?? Money::zero())->add($value);

            if ($expiry === 'expired') {
                $products[$productId]['expired_batches']++;
            } elseif ($expiry === 'expiring') {
                $products[$productId]['expiring_batches']++;
            }

            if ($normalized === null) {
                $currencyLines[$lineKey]['has_unnormalized'] = true;
                $products[$productId]['has_unnormalized'] = true;

                continue;
            }

            $currencyLines[$lineKey]['has_normalized'] = true;
            $currencyLines[$lineKey]['value_usd'] = $currencyLines[$lineKey]['value_usd']->add($normalized);
            $products[$productId]['has_normalized'] = true;
            $products[$productId]['value_usd'] = $products[$productId]['value_usd']->add($normalized);
        }

        $rows = $this->productRows($products, $currencyLines);
        $types = $this->typeGroups($products);

        return [
            'range' => [
                'from' => $range->fromLocalDate(),
                'to' => $range->toLocalDate(),
                'label' => $range->label(),
            ],
            'expiry_alert_days' => $alertDays,
            'totals' => $this->totals($products),
            'rows' => $rows,
            'types' => $types,
            'shrinkage' => $this->shrinkage($range),
            'negative_balances' => $this->negativeBalances(),
        ];
    }

    /**
     * Lotes con saldo mayor que cero, con el valor del lote calculado como en
     * `InventoryOverview::valueByCurrency()` (C4: no se duplica la fórmula, se lee la misma).
     *
     * @return list<object>
     */
    private function activeBatches(): array
    {
        return $this->stock->batchesWithTotals()
            ->toBase()
            ->join('products', 'products.id', '=', 'batches.product_id')
            ->where('balances.balance', '>', 0)
            ->select([
                'batches.currency as currency',
                'batches.exchange_rate as exchange_rate',
                'batches.expires_at as expires_at',
                'products.id as product_id',
                'products.name as product_name',
                'products.product_type as product_type',
                'products.unit as unit',
            ])
            ->selectRaw('balances.balance as balance')
            ->selectRaw('(batches.total_cost + balances.value_adjustment) as lot_value')
            ->orderBy('products.name')
            ->orderBy('batches.id')
            ->get()
            ->all();
    }

    /**
     * Filas de producto con su desglose por moneda del lote, ordenadas por tipo y nombre.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<string, array<string, mixed>>  $currencyLines
     * @return list<ProductRow>
     */
    private function productRows(array $products, array $currencyLines): array
    {
        $rows = [];

        foreach ($this->sortedProductIds($products) as $productId) {
            $product = $products[$productId];
            $breakdown = [];

            foreach ($this->currencyBreakdown($productId, $currencyLines) as $line) {
                $breakdown[] = $this->currencyLine($line);
            }

            $fullyNormalized = $product['has_normalized'] && ! $product['has_unnormalized'];

            $rows[] = [
                'product_id' => $product['product_id'],
                'name' => $product['name'],
                'product_type' => $product['type']->value,
                'product_type_label' => $this->typeLabel($product['type']),
                'unit' => $product['unit'],
                'active_batches' => $product['active_batches'],
                'stock' => $this->kg($product['stock']),
                'normalized_usd' => $product['has_normalized'] ? $this->money($product['value_usd']) : null,
                'avg_cost_usd' => $fullyNormalized ? $this->avgCost($product['value_usd'], $product['stock']) : null,
                'normalized' => $fullyNormalized,
                'expiring_batches' => $product['expiring_batches'],
                'expired_batches' => $product['expired_batches'],
                'currency_breakdown' => $breakdown,
            ];
        }

        return $rows;
    }

    /**
     * Desglose por moneda de un producto, ordenado por moneda (USD antes que VES).
     *
     * @param  array<string, array<string, mixed>>  $currencyLines
     * @return list<array<string, mixed>>
     */
    private function currencyBreakdown(int $productId, array $currencyLines): array
    {
        $lines = [];

        foreach ($currencyLines as $key => $line) {
            if (str_starts_with($key, $productId.'|')) {
                $lines[] = $line;
            }
        }

        usort($lines, fn (array $a, array $b): int => strcmp((string) $a['currency'], (string) $b['currency']));

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return CurrencyLine
     */
    private function currencyLine(array $line): array
    {
        /** @var Money $value */
        $value = $line['value'];
        /** @var Number $stock */
        $stock = $line['stock'];
        /** @var Number $valueUsd */
        $valueUsd = $line['value_usd'];

        return [
            'currency' => (string) $line['currency'],
            'active_batches' => (int) $line['active_batches'],
            'stock' => $this->kg($stock),
            'value' => $value->toInternalString(),
            'avg_cost' => (string) DecimalScale::round($this->divide($value->toNumber(), $stock), self::SCALE_UNIT),
            'value_usd' => (bool) $line['has_normalized'] ? $this->money($valueUsd) : null,
            'normalized' => ! (bool) $line['has_unnormalized'],
        ];
    }

    /**
     * Resumen por tipo de producto (materia prima, derivado y reventa), siempre con los tres tipos
     * para que la pantalla no cambie de forma cuando un tipo se queda sin stock.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return list<TypeGroup>
     */
    private function typeGroups(array $products): array
    {
        $groups = [];

        foreach (ProductType::cases() as $type) {
            $groups[$type->value] = [
                'type' => $type->value,
                'label' => $this->typeLabel($type),
                'product_count' => 0,
                'active_batches' => 0,
                'stock' => [],
                'value_by_currency' => [],
                'value_usd' => new Number('0'),
                'has_normalized' => false,
                'has_unnormalized' => false,
                'expiring_batches' => 0,
                'expired_batches' => 0,
            ];
        }

        foreach ($products as $product) {
            $key = $product['type']->value;
            /** @var Number $stock */
            $stock = $product['stock'];
            /** @var array<string, Money> $values */
            $values = $product['value_by_currency'];

            $unit = (string) $product['unit'];
            $groups[$key]['product_count']++;
            $groups[$key]['active_batches'] += (int) $product['active_batches'];
            $groups[$key]['stock'][$unit] = ($groups[$key]['stock'][$unit] ?? new Number('0'))->add($stock);
            $groups[$key]['expiring_batches'] += (int) $product['expiring_batches'];
            $groups[$key]['expired_batches'] += (int) $product['expired_batches'];

            foreach ($values as $currency => $value) {
                $groups[$key]['value_by_currency'][$currency]
                    = ($groups[$key]['value_by_currency'][$currency] ?? Money::zero())->add($value);
            }

            if ((bool) $product['has_normalized']) {
                $groups[$key]['has_normalized'] = true;
                $groups[$key]['value_usd'] = $groups[$key]['value_usd']->add($product['value_usd']);
            }

            if ((bool) $product['has_unnormalized']) {
                $groups[$key]['has_unnormalized'] = true;
            }
        }

        $result = [];

        foreach ($groups as $group) {
            /** @var Number $valueUsd */
            $valueUsd = $group['value_usd'];
            $stockByUnit = [];

            foreach ($group['stock'] as $unit => $stock) {
                $stockByUnit[(string) $unit] = $this->kg($stock);
            }

            ksort($stockByUnit);

            $result[] = [
                'type' => (string) $group['type'],
                'label' => (string) $group['label'],
                'product_count' => (int) $group['product_count'],
                'active_batches' => (int) $group['active_batches'],
                'stock_by_unit' => $stockByUnit,
                'value_by_currency' => $this->moneyByCurrency($group['value_by_currency']),
                'normalized_usd' => (bool) $group['has_normalized'] ? $this->money($valueUsd) : null,
                'normalized' => (bool) $group['has_normalized'] && ! (bool) $group['has_unnormalized'],
                'expiring_batches' => (int) $group['expiring_batches'],
                'expired_batches' => (int) $group['expired_batches'],
            ];
        }

        return $result;
    }

    /**
     * Totales del inventario: lotes activos, stock por unidad (los kg y las piezas no se suman) y
     * el desglose por moneda junto al total normalizado a USD.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return ValuedReport['totals']
     */
    private function totals(array $products): array
    {
        $activeBatches = 0;
        $stock = [];
        $values = [];
        $normalized = new Number('0');
        $hasNormalized = false;
        $hasUnnormalized = false;
        $unnormalizedProducts = 0;
        $expiring = 0;
        $expired = 0;

        foreach ($products as $product) {
            /** @var Number $productStock */
            $productStock = $product['stock'];
            /** @var array<string, Money> $productValues */
            $productValues = $product['value_by_currency'];

            $unit = (string) $product['unit'];
            $activeBatches += (int) $product['active_batches'];
            $stock[$unit] = ($stock[$unit] ?? new Number('0'))->add($productStock);
            $expiring += (int) $product['expiring_batches'];
            $expired += (int) $product['expired_batches'];

            foreach ($productValues as $currency => $value) {
                $values[$currency] = ($values[$currency] ?? Money::zero())->add($value);
            }

            if ((bool) $product['has_normalized']) {
                $hasNormalized = true;
                $normalized = $normalized->add($product['value_usd']);
            }

            if ((bool) $product['has_unnormalized']) {
                $hasUnnormalized = true;
                $unnormalizedProducts++;
            }
        }

        $stockByUnit = [];

        foreach ($stock as $unit => $value) {
            $stockByUnit[(string) $unit] = $this->kg($value);
        }

        ksort($stockByUnit);

        return [
            'active_batches' => $activeBatches,
            'stock_by_unit' => $stockByUnit,
            'value_by_currency' => $this->moneyByCurrency($values),
            'normalized_usd' => $hasNormalized ? $this->money($normalized) : null,
            'normalized' => $hasNormalized && ! $hasUnnormalized,
            'unnormalized_products' => $unnormalizedProducts,
            'expiring_batches' => $expiring,
            'expired_batches' => $expired,
        ];
    }

    /**
     * Mermas del período (BR-15): kg perdidos y valor al costo por moneda del lote, con su
     * equivalente normalizado a USD. Las salidas del kardex son negativas, así que el kg y el valor
     * se informan en positivo (se perdieron).
     *
     * @return ValuedReport['shrinkage']
     */
    private function shrinkage(DateRange $range): array
    {
        $shrinkageTypes = array_map(
            fn (MovementType $type): string => $type->value,
            array_filter(
                MovementType::cases(),
                fn (MovementType $type): bool => str_starts_with($type->value, 'shrinkage_'),
            ),
        );

        $rows = DB::table('inventory_movements as movements')
            ->join('batches', 'batches.id', '=', 'movements.batch_id')
            ->where('movements.occurred_at', '>=', $range->fromUtc)
            ->where('movements.occurred_at', '<', $range->toExclusiveUtc)
            ->where(function ($query) use ($shrinkageTypes): void {
                $query->whereIn('movements.type', $shrinkageTypes)
                    ->orWhere(fn ($adjustment) => $adjustment
                        ->where('movements.type', MovementType::CountAdjustment->value)
                        ->where('movements.quantity', '<', 0));
            })
            ->select([
                'movements.type as type',
                'batches.currency as currency',
                'batches.exchange_rate as exchange_rate',
            ])
            ->selectRaw('SUM(movements.quantity) as kg')
            ->selectRaw('SUM(COALESCE(movements.total_cost, ROUND(movements.quantity * movements.unit_cost, 2))) as amount')
            ->groupBy('movements.type', 'batches.currency', 'batches.exchange_rate')
            ->get();

        $groups = [];

        foreach (array_keys(self::SHRINKAGE_GROUPS) as $key) {
            $groups[$key] = [
                'key' => $key,
                'label' => self::SHRINKAGE_GROUPS[$key]['label'],
                'kg' => new Number('0'),
                'value_by_currency' => [],
                'value_usd' => new Number('0'),
                'has_normalized' => false,
                'has_unnormalized' => false,
            ];
        }

        $total = [
            'kg' => new Number('0'),
            'value_by_currency' => [],
            'value_usd' => new Number('0'),
            'has_normalized' => false,
            'has_unnormalized' => false,
        ];

        foreach ($rows as $row) {
            $key = $this->shrinkageKey($this->text($row->type));

            if ($key === null) {
                continue;
            }

            $kg = $this->absolute(DecimalScale::parse($this->text($row->kg)));
            $amount = Money::rounded($this->nullableText($row->amount) ?? '0');
            $value = Money::rounded($this->absolute($amount->toNumber()));
            $currency = $this->currency($this->text($row->currency));
            $normalized = $this->normalizeToUsd($value->toNumber(), $currency, $this->nullableText($row->exchange_rate));

            $groups[$key]['kg'] = $groups[$key]['kg']->add($kg);
            $groups[$key]['value_by_currency'][$currency]
                = ($groups[$key]['value_by_currency'][$currency] ?? Money::zero())->add($value);
            $total['kg'] = $total['kg']->add($kg);
            $total['value_by_currency'][$currency]
                = ($total['value_by_currency'][$currency] ?? Money::zero())->add($value);

            if ($normalized === null) {
                $groups[$key]['has_unnormalized'] = true;
                $total['has_unnormalized'] = true;

                continue;
            }

            $groups[$key]['has_normalized'] = true;
            $groups[$key]['value_usd'] = $groups[$key]['value_usd']->add($normalized);
            $total['has_normalized'] = true;
            $total['value_usd'] = $total['value_usd']->add($normalized);
        }

        $typeRows = [];

        foreach ($groups as $group) {
            /** @var Number $valueUsd */
            $valueUsd = $group['value_usd'];

            $typeRows[] = [
                'key' => (string) $group['key'],
                'label' => (string) $group['label'],
                'kg' => $this->kg($group['kg']),
                'value_by_currency' => $this->moneyByCurrency($group['value_by_currency']),
                'normalized_usd' => (bool) $group['has_normalized'] ? $this->money($valueUsd) : null,
                'normalized' => (bool) $group['has_normalized'] && ! (bool) $group['has_unnormalized'],
            ];
        }

        /** @var Number $totalNormalized */
        $totalNormalized = $total['value_usd'];

        return [
            'types' => $typeRows,
            'total' => [
                'kg' => $this->kg($total['kg']),
                'value_by_currency' => $this->moneyByCurrency($total['value_by_currency']),
                'normalized_usd' => (bool) $total['has_normalized'] ? $this->money($totalNormalized) : null,
                'normalized' => (bool) $total['has_normalized'] && ! (bool) $total['has_unnormalized'],
            ],
        ];
    }

    /**
     * Lotes con saldo negativo (BR-17): se informan aparte, con su producto, su saldo y su moneda,
     * y nunca se suman al valor del inventario ni se esconden.
     *
     * @return list<NegativeBalance>
     */
    private function negativeBalances(): array
    {
        $rows = $this->stock->batchesWithTotals()
            ->toBase()
            ->join('products', 'products.id', '=', 'batches.product_id')
            ->where('balances.balance', '<', 0)
            ->select([
                'batches.id as batch_id',
                'batches.code as batch_code',
                'batches.currency as currency',
                'products.id as product_id',
                'products.name as product_name',
                'products.product_type as product_type',
                'products.unit as unit',
            ])
            ->selectRaw('balances.balance as balance')
            ->orderBy('products.name')
            ->orderBy('batches.code')
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $type = ProductType::tryFrom($this->text($row->product_type));
            $typeValue = '';
            $typeLabel = 'Sin tipo';

            if ($type !== null) {
                $typeValue = $type->value;
                $typeLabel = $this->typeLabel($type);
            }

            $balances[] = [
                'batch_id' => (int) $row->batch_id,
                'batch_code' => $this->text($row->batch_code),
                'product_id' => (int) $row->product_id,
                'product_name' => $this->text($row->product_name),
                'product_type' => $typeValue,
                'product_type_label' => $typeLabel,
                'unit' => $this->text($row->unit),
                'currency' => $this->currency($this->text($row->currency)),
                'balance' => $this->kg(DecimalScale::parse($this->text($row->balance))),
            ];
        }

        return $balances;
    }

    /**
     * Tipo de merma al que pertenece un movimiento del kardex (o null si no es merma del reporte).
     */
    private function shrinkageKey(string $movementType): ?string
    {
        foreach (self::SHRINKAGE_GROUPS as $key => $group) {
            foreach ($group['types'] as $type) {
                if ($type->value === $movementType) {
                    return $key;
                }
            }
        }

        return null;
    }

    /**
     * Normalización VES → USD con la tasa del lote (C13). Un monto en USD ya está en dólares; un
     * lote en VES sin tasa positiva no se normaliza (null) y la fila queda marcada. Una moneda
     * distinta de USD o VES tampoco se normaliza: nunca se asume una tasa.
     */
    private function normalizeToUsd(Number $amount, string $currency, ?string $rate): ?Number
    {
        if ($currency === self::USD) {
            return $amount;
        }

        if ($currency !== self::VES) {
            return null;
        }

        $rateNumber = $this->positiveRate($rate);

        return $rateNumber === null ? null : $amount->div($rateNumber, 10);
    }

    /**
     * Tasa positiva del lote, o null cuando falta, no es numérica o no es mayor que cero.
     */
    private function positiveRate(?string $rate): ?Number
    {
        if ($rate === null) {
            return null;
        }

        try {
            $number = DecimalScale::parse($rate);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $number->compare(new Number('0')) > 0 ? $number : null;
    }

    /**
     * Estado de vencimiento del lote como fecha UTC, sin convertir a Caracas (§4.0 del ODD M4):
     * «expired» antes de hoy y «expiring» desde hoy hasta el umbral configurado, ambos inclusive.
     */
    private function expiryState(mixed $value, CarbonImmutable $today, CarbonImmutable $expiryLimit): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse(trim($value), 'UTC')->setTimezone('UTC')->startOfDay();
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($date->lessThan($today)) {
            return 'expired';
        }

        return $date->lessThanOrEqualTo($expiryLimit) ? 'expiring' : null;
    }

    /**
     * Ids de producto ordenados por tipo (materia prima, derivado, reventa) y después por nombre.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return list<int>
     */
    private function sortedProductIds(array $products): array
    {
        $ids = array_keys($products);

        usort($ids, function (int $left, int $right) use ($products): int {
            /** @var ProductType $leftType */
            $leftType = $products[$left]['type'];
            /** @var ProductType $rightType */
            $rightType = $products[$right]['type'];

            $byType = $this->typeOrder($leftType) <=> $this->typeOrder($rightType);

            if ($byType !== 0) {
                return $byType;
            }

            return strcmp((string) $products[$left]['name'], (string) $products[$right]['name']);
        });

        return $ids;
    }

    /**
     * Orden de los tipos de producto en la pantalla: materia prima, derivado y reventa.
     */
    private function typeOrder(ProductType $type): int
    {
        return match ($type) {
            ProductType::RawMaterial => 0,
            ProductType::Derived => 1,
            ProductType::Resale => 2,
        };
    }

    private function typeLabel(ProductType $type): string
    {
        return match ($type) {
            ProductType::RawMaterial => 'Materia prima',
            ProductType::Derived => 'Derivado',
            ProductType::Resale => 'Reventa',
        };
    }

    /**
     * Moneda en mayúsculas tal como la guarda el lote; sin valor queda «SIN MONEDA» para que la
     * fila sea visible en vez de mezclarse con los dólares.
     */
    private function currency(string $currency): string
    {
        $normalized = strtoupper(trim($currency));

        return $normalized === '' ? 'SIN MONEDA' : $normalized;
    }

    /**
     * @param  array<string, Money>  $values
     * @return array<string, string>
     */
    private function moneyByCurrency(array $values): array
    {
        $result = [];

        foreach ($values as $currency => $value) {
            $result[(string) $currency] = $value->toInternalString();
        }

        ksort($result);

        return $result;
    }

    private function divide(Number $numerator, Number $denominator): Number
    {
        return $numerator->div($denominator, 12);
    }

    /**
     * Costo promedio con 4 decimales (BR-01: los valores unitarios no son montos).
     */
    private function avgCost(Number $value, Number $stock): ?string
    {
        if ($stock->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round($this->divide($value, $stock), self::SCALE_UNIT);
    }

    /**
     * Monto de pantalla y de CSV con 2 decimales exactos.
     */
    private function money(Number $value): string
    {
        return (string) DecimalScale::round($value, self::SCALE_MONEY);
    }

    /**
     * Peso con los 3 decimales de la base (BR-01).
     */
    private function kg(Number $value): string
    {
        return (string) DecimalScale::round($value, self::SCALE_KG);
    }

    /**
     * Valor absoluto con BcMath (las salidas del kardex son negativas y se informan en positivo).
     */
    private function absolute(Number $value): Number
    {
        return $value->compare(new Number('0')) < 0 ? $value->mul(new Number('-1')) : $value;
    }

    /**
     * Texto decimal exacto de la base.
     */
    private function text(mixed $value): string
    {
        return $this->nullableText($value) ?? '';
    }

    /**
     * Texto decimal exacto de la base, o null cuando viene vacío o nulo.
     */
    private function nullableText(mixed $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
}
