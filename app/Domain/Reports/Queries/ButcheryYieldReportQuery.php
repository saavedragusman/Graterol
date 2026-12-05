<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Reports\Data\DateRange;
use App\Domain\Settings\CompanySettings;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\DecimalScale;
use BcMath\Number;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * BR-28 / BR-08 / BR-10 / BR-11 / DEC-02 / C5 / C9 / C13: reporte de rendimiento de despiece.
 *
 * Solo lectura (C3/C4). Considera únicamente las órdenes cerradas (`status = 'closed'`) cuyo
 * `closed_at` cae en `[fromUtc, toExclusiveUtc)`; una orden abierta todavía no tiene rendimiento
 * real y una anulada no cuenta (BR-10, C12).
 *
 * Las tres agrupaciones comparten la métrica de DEC-02: rendimiento real = Σ kg de salida / Σ kg de
 * entrada × 100 y rendimiento plantilla = 100 % − merma esperada (ponderado por kg de entrada en las
 * vistas por materia prima y por carnicero, nunca promedio simple). La desviación siempre va en
 * puntos (real − plantilla) y el conteo de cortes fuera del umbral usa el umbral configurado de
 * BR-11 (`CompanySettings`), jamás un valor fijo.
 *
 * El desglose consolidado por corte de las vistas agrupadas toma como base la entrada del grupo y
 * no su salida, para no cambiar la métrica de DEC-02, e informa la participación del corte sobre la
 * salida del grupo.
 *
 * Toda la aritmética es exacta con `BcMath\Number`; los porcentajes se redondean una sola vez a 2
 * decimales y los pesos se informan con los 3 decimales de la base (C9, BR-01).
 *
 * @phpstan-type CutRow array{
 *     cut_product_id: int,
 *     cut_name: string,
 *     expected_yield_percent: string|null,
 *     actual_yield_percent: string|null,
 *     expected_weight_kg: string,
 *     actual_weight_kg: string,
 *     deviation_percent: string|null,
 *     allocated_cost: string,
 *     share_percent: string|null,
 *     over_threshold: bool,
 * }
 * @phpstan-type OrderRow array{
 *     id: int,
 *     code: string,
 *     closed_at_local: string,
 *     raw_material_id: int,
 *     raw_material_name: string,
 *     butcher_id: int,
 *     butcher_name: string,
 *     input_kg: string,
 *     output_kg: string,
 *     expected_kg: string,
 *     shrinkage_kg: string,
 *     shrinkage_percent: string|null,
 *     actual_yield_percent: string|null,
 *     expected_yield_percent: string|null,
 *     deviation_points: string|null,
 *     alert_cuts: int,
 *     over_threshold: bool,
 *     cuts: list<CutRow>,
 * }
 * @phpstan-type GroupRow array{
 *     key: int,
 *     label: string,
 *     orders: int,
 *     input_kg: string,
 *     output_kg: string,
 *     expected_kg: string,
 *     shrinkage_kg: string,
 *     shrinkage_percent: string|null,
 *     actual_yield_percent: string|null,
 *     expected_yield_percent: string|null,
 *     deviation_points: string|null,
 *     alert_orders: int,
 *     alert_cuts: int,
 *     over_threshold: bool,
 *     cuts: list<CutRow>,
 * }
 * @phpstan-type YieldTotals array{
 *     orders: int,
 *     input_kg: string,
 *     output_kg: string,
 *     expected_kg: string,
 *     shrinkage_kg: string,
 *     shrinkage_percent: string|null,
 *     actual_yield_percent: string|null,
 *     expected_yield_percent: string|null,
 *     deviation_points: string|null,
 *     alert_orders: int,
 *     alert_cuts: int,
 *     over_threshold: bool,
 *     cuts: list<CutRow>,
 * }
 */
final class ButcheryYieldReportQuery
{
    public const VIEW_ORDER = 'order';

    public const VIEW_RAW_MATERIAL = 'raw-material';

    public const VIEW_BUTCHER = 'butcher';

    public function __construct(private readonly CompanySettings $settings) {}

    /**
     * Reporte completo del período, con las tres agrupaciones y sus totales.
     *
     * @return array{
     *     range: array{from: string, to: string, label: string},
     *     threshold_percent: string,
     *     order: array{rows: list<OrderRow>, totals: YieldTotals},
     *     raw_material: array{rows: list<GroupRow>, totals: YieldTotals},
     *     butcher: array{rows: list<GroupRow>, totals: YieldTotals},
     * }
     */
    public function execute(DateRange $range): array
    {
        $threshold = $this->threshold();

        $orders = $this->closedOrders($range);
        $lines = $this->linesByOrder(array_column($orders, 'id'));

        $orderRows = [];
        $materialGroups = [];
        $butcherGroups = [];
        $totals = $this->emptyGroup(0, 'Total del período');

        foreach ($orders as $order) {
            $orderLines = $lines[$order['id']] ?? [];
            $metrics = $this->orderMetrics($order, $orderLines, $threshold);

            $orderRows[] = [
                'id' => $order['id'],
                'code' => $order['code'],
                'closed_at_local' => $order['closed_at_local'],
                'raw_material_id' => $order['raw_material_id'],
                'raw_material_name' => $order['raw_material_name'],
                'butcher_id' => $order['butcher_id'],
                'butcher_name' => $order['butcher_name'],
                'input_kg' => $metrics['input_kg'],
                'output_kg' => $metrics['output_kg'],
                'expected_kg' => $metrics['expected_kg'],
                'shrinkage_kg' => $metrics['shrinkage_kg'],
                'shrinkage_percent' => $metrics['shrinkage_percent'],
                'actual_yield_percent' => $metrics['actual_yield_percent'],
                'expected_yield_percent' => $metrics['expected_yield_percent'],
                'deviation_points' => $metrics['deviation_points'],
                'alert_cuts' => $metrics['alert_cuts'],
                'over_threshold' => $metrics['alert_cuts'] > 0,
                'cuts' => $metrics['cuts'],
            ];

            $materialGroups = $this->accumulate(
                $materialGroups,
                $order['raw_material_id'],
                $order['raw_material_name'],
                $metrics,
                $orderLines,
            );

            $butcherGroups = $this->accumulate(
                $butcherGroups,
                $order['butcher_id'],
                $order['butcher_name'],
                $metrics,
                $orderLines,
            );

            $totals = $this->accumulateGroup($totals, $metrics, $orderLines);
        }

        $materialRows = $this->groupRows($materialGroups, $threshold);
        $butcherRows = $this->groupRows($butcherGroups, $threshold);
        $totalsRow = $this->groupMetrics($totals, $threshold, withCuts: false);

        return [
            'range' => [
                'from' => $range->fromLocalDate(),
                'to' => $range->toLocalDate(),
                'label' => $range->label(),
            ],
            'threshold_percent' => $threshold,
            'order' => ['rows' => $orderRows, 'totals' => $totalsRow],
            'raw_material' => ['rows' => $materialRows, 'totals' => $totalsRow],
            'butcher' => ['rows' => $butcherRows, 'totals' => $totalsRow],
        ];
    }

    /**
     * Órdenes cerradas del período con su materia prima y su carnicero. La materia prima sale de la
     * plantilla y, si esa relación faltara, del producto del lote de entrada (C13: la fecha se
     * muestra en Caracas y se filtra en UTC con límite superior exclusivo).
     *
     * @return list<array{
     *     id: int,
     *     code: string,
     *     closed_at_local: string,
     *     raw_material_id: int,
     *     raw_material_name: string,
     *     butcher_id: int,
     *     butcher_name: string,
     *     input_weight_kg: string,
     *     expected_shrinkage_percent: string,
     *     actual_shrinkage_kg: string|null,
     * }>
     */
    private function closedOrders(DateRange $range): array
    {
        // C13: `closed_at` es timestamptz (guardado en UTC); se muestra en la hora de Caracas.
        $localClosedAt = '(orders.closed_at AT TIME ZONE \''.DisplayTimezone::CARACAS.'\')';

        $rows = DB::table('butchery_orders as orders')
            ->leftJoin('butchery_templates as templates', 'templates.id', '=', 'orders.template_id')
            ->leftJoin('batches as input_batches', 'input_batches.id', '=', 'orders.batch_id')
            ->leftJoin('products as template_materials', 'template_materials.id', '=', 'templates.raw_material_product_id')
            ->leftJoin('products as batch_materials', 'batch_materials.id', '=', 'input_batches.product_id')
            ->leftJoin('users as butchers', 'butchers.id', '=', 'orders.butcher_id')
            ->where('orders.status', 'closed')
            ->whereNotNull('orders.closed_at')
            ->where('orders.closed_at', '>=', $range->fromUtc)
            ->where('orders.closed_at', '<', $range->toExclusiveUtc)
            ->selectRaw('orders.id AS id')
            ->selectRaw('orders.code AS code')
            ->selectRaw("to_char({$localClosedAt}, 'DD/MM/YYYY HH24:MI') AS closed_at_local")
            ->selectRaw('COALESCE(orders.template_id, 0) AS template_id')
            ->selectRaw('COALESCE(templates.raw_material_product_id, input_batches.product_id, 0) AS raw_material_id')
            ->selectRaw("COALESCE(template_materials.name, batch_materials.name, '') AS raw_material_name")
            ->selectRaw('COALESCE(orders.butcher_id, 0) AS butcher_id')
            ->selectRaw("COALESCE(butchers.name, '') AS butcher_name")
            ->selectRaw('orders.input_weight_kg AS input_weight_kg')
            ->selectRaw('orders.expected_shrinkage_percent AS expected_shrinkage_percent')
            ->selectRaw('orders.actual_shrinkage_kg AS actual_shrinkage_kg')
            ->orderByDesc('orders.closed_at')
            ->orderByDesc('orders.id')
            ->get();

        $orders = [];

        foreach ($rows as $row) {
            $data = (array) $row;

            $orders[] = [
                'id' => (int) ($data['id'] ?? 0),
                'code' => $this->text($data['code'] ?? null),
                'closed_at_local' => $this->text($data['closed_at_local'] ?? null),
                'raw_material_id' => (int) ($data['raw_material_id'] ?? 0),
                'raw_material_name' => $this->text($data['raw_material_name'] ?? null),
                'butcher_id' => (int) ($data['butcher_id'] ?? 0),
                'butcher_name' => $this->text($data['butcher_name'] ?? null),
                'input_weight_kg' => $this->decimal($data['input_weight_kg'] ?? null),
                'expected_shrinkage_percent' => $this->decimal($data['expected_shrinkage_percent'] ?? null),
                'actual_shrinkage_kg' => $this->nullableDecimal($data['actual_shrinkage_kg'] ?? null),
            ];
        }

        return $orders;
    }

    /**
     * Líneas de corte de las órdenes del período, con el nombre del corte.
     *
     * @param  list<int>  $orderIds
     * @return array<int, list<array{
     *     cut_product_id: int,
     *     cut_name: string,
     *     expected_yield_percent: string,
     *     expected_weight_kg: string,
     *     actual_weight_kg: string,
     *     deviation_percent: string|null,
     *     allocated_cost: string|null,
     * }>>
     */
    private function linesByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('butchery_order_lines as lines')
            ->join('products as cuts', 'cuts.id', '=', 'lines.cut_product_id')
            ->whereIn('lines.order_id', $orderIds)
            ->selectRaw('lines.order_id AS order_id')
            ->selectRaw('lines.cut_product_id AS cut_product_id')
            ->selectRaw('cuts.name AS cut_name')
            ->selectRaw('lines.expected_yield_percent AS expected_yield_percent')
            ->selectRaw('lines.expected_weight_kg AS expected_weight_kg')
            ->selectRaw('lines.actual_weight_kg AS actual_weight_kg')
            ->selectRaw('lines.deviation_percent AS deviation_percent')
            ->selectRaw('lines.allocated_cost AS allocated_cost')
            ->orderBy('lines.id')
            ->get();

        $lines = [];

        foreach ($rows as $row) {
            $data = (array) $row;

            $lines[(int) ($data['order_id'] ?? 0)][] = [
                'cut_product_id' => (int) ($data['cut_product_id'] ?? 0),
                'cut_name' => $this->text($data['cut_name'] ?? null),
                'expected_yield_percent' => $this->decimal($data['expected_yield_percent'] ?? null),
                'expected_weight_kg' => $this->decimal($data['expected_weight_kg'] ?? null),
                'actual_weight_kg' => $this->decimal($data['actual_weight_kg'] ?? null),
                'deviation_percent' => $this->nullableDecimal($data['deviation_percent'] ?? null),
                'allocated_cost' => $this->nullableDecimal($data['allocated_cost'] ?? null),
            ];
        }

        return $lines;
    }

    /**
     * Métricas de una orden cerrada más su desglose por corte (una fila por línea).
     *
     * @param  array{id: int, code: string, closed_at_local: string, raw_material_id: int, raw_material_name: string, butcher_id: int, butcher_name: string, input_weight_kg: string, expected_shrinkage_percent: string, actual_shrinkage_kg: string|null}  $order
     * @param  list<array{cut_product_id: int, cut_name: string, expected_yield_percent: string, expected_weight_kg: string, actual_weight_kg: string, deviation_percent: string|null, allocated_cost: string|null}>  $orderLines
     * @return array{
     *     input: Number,
     *     output: Number,
     *     expected: Number,
     *     shrinkage: Number,
     *     template_yield_weighted: Number,
     *     input_kg: string,
     *     output_kg: string,
     *     expected_kg: string,
     *     shrinkage_kg: string,
     *     shrinkage_percent: string|null,
     *     actual_yield_percent: string|null,
     *     expected_yield_percent: string|null,
     *     deviation_points: string|null,
     *     alert_cuts: int,
     *     cuts: list<CutRow>,
     * }
     */
    private function orderMetrics(array $order, array $orderLines, string $threshold): array
    {
        $input = new Number($order['input_weight_kg']);
        $output = new Number('0');
        $expected = new Number('0');
        $alertCuts = 0;

        foreach ($orderLines as $line) {
            $output = $output->add(new Number($line['actual_weight_kg']));
            $expected = $expected->add(new Number($line['expected_weight_kg']));
        }

        $shrinkage = $order['actual_shrinkage_kg'] === null
            ? $input->sub($output)
            : new Number($order['actual_shrinkage_kg']);

        $expectedYield = (string) DecimalScale::round(
            (new Number('100'))->sub(new Number($order['expected_shrinkage_percent'])),
            2,
        );

        $actualYield = $this->percent($output, $input);
        $deviation = $this->deviationPoints($actualYield, $expectedYield);

        $cuts = [];

        foreach ($orderLines as $line) {
            $lineActualYield = $this->percent(new Number($line['actual_weight_kg']), $input);
            $lineDeviation = $line['deviation_percent']
                ?? $this->deviationPoints($lineActualYield, $line['expected_yield_percent']);

            if ($this->overThreshold($lineDeviation, $threshold)) {
                $alertCuts++;
            }

            $cuts[] = [
                'cut_product_id' => $line['cut_product_id'],
                'cut_name' => $line['cut_name'],
                'expected_yield_percent' => (string) DecimalScale::round($line['expected_yield_percent'], 2),
                'actual_yield_percent' => $lineActualYield,
                'expected_weight_kg' => (string) DecimalScale::round($line['expected_weight_kg'], 3),
                'actual_weight_kg' => (string) DecimalScale::round($line['actual_weight_kg'], 3),
                'deviation_percent' => $lineDeviation,
                'allocated_cost' => $this->roundMoney($line['allocated_cost']),
                'share_percent' => $this->percent(new Number($line['actual_weight_kg']), $output),
                'over_threshold' => $this->overThreshold($lineDeviation, $threshold),
            ];
        }

        return [
            'input' => $input,
            'output' => $output,
            'expected' => $expected,
            'shrinkage' => $shrinkage,
            'template_yield_weighted' => $input->mul(new Number($expectedYield)),
            'input_kg' => (string) DecimalScale::round($input, 3),
            'output_kg' => (string) DecimalScale::round($output, 3),
            'expected_kg' => (string) DecimalScale::round($expected, 3),
            'shrinkage_kg' => (string) DecimalScale::round($shrinkage, 3),
            'shrinkage_percent' => $this->percent($shrinkage, $input),
            'actual_yield_percent' => $actualYield,
            'expected_yield_percent' => $expectedYield,
            'deviation_points' => $deviation,
            'alert_cuts' => $alertCuts,
            'cuts' => $cuts,
        ];
    }

    /**
     * Acumula una orden en el grupo indicado (materia prima o carnicero) creándolo si es nuevo.
     *
     * @param  array<int, array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}>  $groups
     * @param  array{input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_cuts: int}  $metrics
     * @param  list<array{cut_product_id: int, cut_name: string, expected_weight_kg: string, actual_weight_kg: string, allocated_cost: string|null}>  $orderLines
     * @return array<int, array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}>
     */
    private function accumulate(array $groups, int $key, string $label, array $metrics, array $orderLines): array
    {
        $groups[$key] = $this->accumulateGroup(
            $groups[$key] ?? $this->emptyGroup($key, $label),
            $metrics,
            $orderLines,
        );

        return $groups;
    }

    /**
     * Suma las métricas de una orden al acumulado recibido (grupo o total del período).
     *
     * @param  array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}  $group
     * @param  array{input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_cuts: int}  $metrics
     * @param  list<array{cut_product_id: int, cut_name: string, expected_weight_kg: string, actual_weight_kg: string, allocated_cost: string|null}>  $orderLines
     * @return array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}
     */
    private function accumulateGroup(array $group, array $metrics, array $orderLines): array
    {
        $group['orders']++;
        $group['input'] = $group['input']->add($metrics['input']);
        $group['output'] = $group['output']->add($metrics['output']);
        $group['expected'] = $group['expected']->add($metrics['expected']);
        $group['shrinkage'] = $group['shrinkage']->add($metrics['shrinkage']);
        $group['template_yield_weighted'] = $group['template_yield_weighted']->add($metrics['template_yield_weighted']);
        $group['alert_cuts'] += $metrics['alert_cuts'];

        if ($metrics['alert_cuts'] > 0) {
            $group['alert_orders']++;
        }

        foreach ($orderLines as $line) {
            $cut = $group['cuts'][$line['cut_product_id']] ?? [
                'cut_name' => $line['cut_name'],
                'expected' => new Number('0'),
                'actual' => new Number('0'),
                'allocated' => new Number('0'),
            ];

            $cut['expected'] = $cut['expected']->add(new Number($line['expected_weight_kg']));
            $cut['actual'] = $cut['actual']->add(new Number($line['actual_weight_kg']));
            $cut['allocated'] = $cut['allocated']->add(new Number($this->roundMoney($line['allocated_cost'])));

            $group['cuts'][$line['cut_product_id']] = $cut;
        }

        return $group;
    }

    /**
     * @return array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}
     */
    private function emptyGroup(int $key, string $label): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'orders' => 0,
            'input' => new Number('0'),
            'output' => new Number('0'),
            'expected' => new Number('0'),
            'shrinkage' => new Number('0'),
            'template_yield_weighted' => new Number('0'),
            'alert_orders' => 0,
            'alert_cuts' => 0,
            'cuts' => [],
        ];
    }

    /**
     * Filas de los grupos (materia prima o carnicero) con su desglose por corte consolidado.
     *
     * @param  array<int, array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}>  $groups
     * @return list<GroupRow>
     */
    private function groupRows(array $groups, string $threshold): array
    {
        $rows = [];

        foreach ($groups as $group) {
            $rows[] = [
                'key' => $group['key'],
                'label' => $group['label'],
                ...$this->groupMetrics($group, $threshold, withCuts: true),
            ];
        }

        usort(
            $rows,
            fn (array $left, array $right): int => strcmp((string) $left['label'], (string) $right['label']),
        );

        return $rows;
    }

    /**
     * Métricas del grupo (o del total del período) a partir de lo acumulado, con el desglose
     * consolidado por corte cuando se pide.
     *
     * @param  array{key: int, label: string, orders: int, input: Number, output: Number, expected: Number, shrinkage: Number, template_yield_weighted: Number, alert_orders: int, alert_cuts: int, cuts: array<int, array{cut_name: string, expected: Number, actual: Number, allocated: Number}>}  $group
     * @return YieldTotals
     */
    private function groupMetrics(array $group, string $threshold, bool $withCuts): array
    {
        $actualYield = $this->percent($group['output'], $group['input']);
        // Σ (kg de entrada × plantilla %) / Σ kg de entrada: la ponderación de DEC-02 (C9). El
        // acumulado ya viene en puntos porcentuales, así que no se multiplica otra vez por 100.
        $expectedYield = $group['input']->compare(new Number('0')) <= 0
            ? null
            : (string) DecimalScale::round($group['template_yield_weighted']->div($group['input'], 12), 2);
        $deviation = $this->deviationPoints($actualYield, $expectedYield);

        $cuts = [];

        if ($withCuts) {
            foreach ($group['cuts'] as $cutProductId => $cut) {
                // BR-28 / DEC-02: la base es la entrada del grupo, no su salida.
                $cutActualYield = $this->percent($cut['actual'], $group['input']);
                $cutExpectedYield = $this->percent($cut['expected'], $group['input']);
                $cutDeviation = $this->deviationPoints($cutActualYield, $cutExpectedYield);

                $cuts[] = [
                    'cut_product_id' => $cutProductId,
                    'cut_name' => $cut['cut_name'],
                    'expected_yield_percent' => $cutExpectedYield,
                    'actual_yield_percent' => $cutActualYield,
                    'expected_weight_kg' => (string) DecimalScale::round($cut['expected'], 3),
                    'actual_weight_kg' => (string) DecimalScale::round($cut['actual'], 3),
                    'deviation_percent' => $cutDeviation,
                    'allocated_cost' => (string) DecimalScale::round($cut['allocated'], 2),
                    'share_percent' => $this->percent($cut['actual'], $group['output']),
                    'over_threshold' => $this->overThreshold($cutDeviation, $threshold),
                ];
            }

            usort(
                $cuts,
                fn (array $left, array $right): int => strcmp((string) $left['cut_name'], (string) $right['cut_name']),
            );
        }

        return [
            'orders' => $group['orders'],
            'input_kg' => (string) DecimalScale::round($group['input'], 3),
            'output_kg' => (string) DecimalScale::round($group['output'], 3),
            'expected_kg' => (string) DecimalScale::round($group['expected'], 3),
            'shrinkage_kg' => (string) DecimalScale::round($group['shrinkage'], 3),
            'shrinkage_percent' => $this->percent($group['shrinkage'], $group['input']),
            'actual_yield_percent' => $actualYield,
            'expected_yield_percent' => $expectedYield,
            'deviation_points' => $deviation,
            'alert_orders' => $group['alert_orders'],
            'alert_cuts' => $group['alert_cuts'],
            'over_threshold' => $group['alert_orders'] > 0,
            'cuts' => $cuts,
        ];
    }

    /**
     * Umbral de BR-11 desde la configuración del cliente (nunca fijo, C6). Una fila escrita fuera
     * de la pantalla de configuración con un valor no numérico cae al valor por defecto del producto.
     */
    private function threshold(): string
    {
        try {
            return (string) DecimalScale::round($this->settings->deviationThresholdPercent(), 2);
        } catch (InvalidArgumentException) {
            return CompanySettings::DEFAULT_DEVIATION_THRESHOLD_PERCENT;
        }
    }

    /**
     * Porcentaje exacto con 2 decimales, o null cuando la base es cero (no se divide entre cero).
     */
    private function percent(Number $numerator, Number $denominator): ?string
    {
        if ($denominator->compare(new Number('0')) <= 0) {
            return null;
        }

        return (string) DecimalScale::round(
            $numerator->div($denominator, 12)->mul(new Number('100')),
            2,
        );
    }

    /**
     * Desviación en puntos: real − plantilla, con 2 decimales (BR-11).
     */
    private function deviationPoints(?string $actual, ?string $expected): ?string
    {
        if ($actual === null || $expected === null) {
            return null;
        }

        return (string) DecimalScale::round(
            DecimalScale::parse($actual)->sub(DecimalScale::parse($expected)),
            2,
        );
    }

    /**
     * BR-11: el corte se marca solo cuando la desviación SUPERA el umbral configurado.
     */
    private function overThreshold(?string $deviation, string $threshold): bool
    {
        if ($deviation === null) {
            return false;
        }

        $absolute = ltrim($deviation, '-');

        return DecimalScale::parse($absolute)->compare(DecimalScale::parse($threshold)) > 0;
    }

    /**
     * Monto de la base con 2 decimales; sin costo asignado queda en cero (no se inventa un monto).
     */
    private function roundMoney(?string $value): string
    {
        if ($value === null) {
            return '0.00';
        }

        return (string) DecimalScale::round($value, 2);
    }

    /**
     * Texto decimal exacto de un valor de la base.
     */
    private function decimal(mixed $value): string
    {
        return $this->nullableDecimal($value) ?? '0';
    }

    /**
     * Texto decimal exacto de un valor de la base, o null cuando viene vacío o nulo.
     */
    private function nullableDecimal(mixed $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * Texto de la base con valor vacío si viene nulo.
     */
    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
