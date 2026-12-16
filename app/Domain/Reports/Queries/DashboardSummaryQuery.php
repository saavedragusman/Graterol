<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Inventory\Queries\InventoryOverview;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Data\ReportPeriod;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use App\Support\DisplayTimezone;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\Weight;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BR-06 / BR-11 / BR-14 / BR-21 / BR-26 / BR-28 / DEC-03 (A) / C5 / C9 / C13: resumen ejecutivo
 * del Inicio de la oficina (`/admin`, d-dashboard.html).
 *
 * Solo lectura (C3/C4): no escribe tablas de otros módulos y compone los bloques a partir de las
 * consultas ya existentes de los cuatro reportes de M6, de `StockBalance` e `InventoryOverview`
 * (C4: no se duplica ninguna fórmula de saldo, valorización ni margen).
 *
 * - «Hoy», «últimos 7 días», «últimos 14 días» y «últimos 30 días» se resuelven en America/Caracas
 *   y se consultan en UTC con límite superior exclusivo (C13, `DateRange`).
 * - Toda aritmética es exacta con `BcMath\Number` / `Money` / `Weight` (C9); las barras y los
 *   porcentajes llegan resueltos del servidor (C5).
 * - La bandeja «Requiere atención» (DEC-03 A) solo muestra alertas respaldadas por una BR: lotes
 *   vencidos y por vencer (M4, umbral de `InventoryOverview::expiryAlertDays()`), despieces con
 *   cortes sobre el umbral de BR-11, recepciones con diferencia de peso (BR-06) y ventas con ajuste
 *   de stock pendiente o discrepancia offline (BR-26). No hay conteo de talonario (BR-25 lo excluye)
 *   ni variaciones contra períodos anteriores (DEC-03 A).
 *
 * @phpstan-type SeriesDay array{date: string, label: string, usd: string, ves: string, kg: string, tickets: int}
 * @phpstan-type MarginRow array{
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
 * }
 * @phpstan-type PaymentRow array{
 *     payment_method_id: int,
 *     code: string,
 *     name: string,
 *     currency: string,
 *     is_cash: bool,
 *     payments_in: string,
 *     change_out: string,
 *     net_native: string,
 *     net_ves: string,
 *     net_usd: string,
 * }
 * @phpstan-type ButcherRow array{
 *     butcher_name: string,
 *     orders: int,
 *     input_kg: string,
 *     actual_yield_percent: string|null,
 *     expected_yield_percent: string|null,
 *     deviation_points: string|null,
 *     alert_cuts: int,
 * }
 * @phpstan-type AlertRow array{group: string, title: string, detail: string, tone: string}
 * @phpstan-type DashboardSummary array{
 *     ranges: array{
 *         today: array{from: string, to: string, label: string},
 *         last_7_days: array{from: string, to: string, label: string},
 *         series: array{from: string, to: string, label: string},
 *         last_30_days: array{from: string, to: string, label: string},
 *     },
 *     sales_today: array{tickets: int, usd: string, ves: string},
 *     margin_7d: array{
 *         revenue_usd: string,
 *         margin_usd: string,
 *         margin_percent: string|null,
 *         incomplete_products: int,
 *     },
 *     kg_today: array{kg: string, pieces: int},
 *     inventory: array{
 *         normalized_usd: string|null,
 *         normalized: bool,
 *         active_batches: int,
 *         value_by_currency: array<string, string>,
 *     },
 *     series: list<SeriesDay>,
 *     margin_rows: list<MarginRow>,
 *     margin_totals: array{
 *         products: int,
 *         quantity: string,
 *         revenue_usd: string,
 *         revenue_ves: string,
 *         cost_usd: string,
 *         margin_usd: string,
 *         margin_percent: string|null,
 *         incomplete_products: int,
 *     },
 *     payments_today: array{methods: list<PaymentRow>, total_ves: string, total_usd: string},
 *     butchers: array{
 *         threshold_percent: string,
 *         rows: list<ButcherRow>,
 *         totals: array{
 *             orders: int,
 *             input_kg: string,
 *             actual_yield_percent: string|null,
 *             expected_yield_percent: string|null,
 *             deviation_points: string|null,
 *             alert_cuts: int,
 *         },
 *     },
 *     alerts: list<AlertRow>,
 * }
 */
final class DashboardSummaryQuery
{
    /** Grupo de alerta: lotes vencidos y por vencer (M4 / BR-14). */
    public const ALERT_INVENTORY = 'inventory';

    /** Grupo de alerta: despieces con cortes sobre el umbral (BR-11). */
    public const ALERT_BUTCHERY = 'butchery';

    /** Grupo de alerta: recepciones con diferencia de peso (BR-06). */
    public const ALERT_PURCHASES = 'purchases';

    /** Grupo de alerta: ventas con ajuste pendiente o discrepancia offline (BR-26). */
    public const ALERT_SALES = 'sales';

    /** Filas de la tabla resumida de margen por corte (d-dashboard.html). */
    private const MARGIN_ROWS = 5;

    public function __construct(
        private readonly SalesReportQuery $sales,
        private readonly CutMarginReportQuery $cutMargin,
        private readonly ButcheryYieldReportQuery $butchery,
        private readonly ValuedInventoryReportQuery $inventory,
        private readonly StockBalance $stock,
        private readonly InventoryOverview $overview,
    ) {}

    /**
     * Resumen completo del Inicio: KPIs, serie de 14 días, margen de 7 días, cobrado de hoy,
     * rendimiento de 30 días y bandeja de alertas.
     *
     * @return DashboardSummary
     */
    public function execute(): array
    {
        $today = DateRange::forPeriod(ReportPeriod::Today);
        $last7 = DateRange::forPeriod(ReportPeriod::Last7Days);
        $series = $this->trailingRange(13);
        $last30 = $this->trailingRange(29);

        $todayReport = $this->sales->execute($today);
        $seriesReport = $this->sales->execute($series);
        $margin = $this->cutMargin->execute($last7, null);
        $inventory = $this->inventory->execute($today);
        $butchery = $this->butchery->execute($last30);

        $marginTotals = $margin['totals'];
        $butcherTotals = $butchery['butcher']['totals'];

        return [
            'ranges' => [
                'today' => $todayReport['range'],
                'last_7_days' => $margin['range'],
                'series' => $seriesReport['range'],
                'last_30_days' => $butchery['range'],
            ],
            'sales_today' => [
                'tickets' => $todayReport['sales']['tickets'],
                'usd' => $todayReport['sales']['gross_usd'],
                'ves' => $todayReport['sales']['gross_ves'],
            ],
            'margin_7d' => [
                'revenue_usd' => $marginTotals['revenue_usd'],
                'margin_usd' => $marginTotals['margin_usd'],
                'margin_percent' => $marginTotals['margin_percent'],
                'incomplete_products' => $marginTotals['incomplete_products'],
            ],
            'kg_today' => [
                'kg' => $todayReport['sales']['kg'],
                'pieces' => $todayReport['sales']['pieces'],
            ],
            'inventory' => [
                'normalized_usd' => $inventory['totals']['normalized_usd'],
                'normalized' => $inventory['totals']['normalized'],
                'active_batches' => $inventory['totals']['active_batches'],
                'value_by_currency' => $inventory['totals']['value_by_currency'],
            ],
            'series' => $this->seriesDays($seriesReport['daily']),
            'margin_rows' => array_slice($margin['rows'], 0, self::MARGIN_ROWS),
            'margin_totals' => $marginTotals,
            'payments_today' => $todayReport['payments'],
            'butchers' => [
                'threshold_percent' => $butchery['threshold_percent'],
                'rows' => $this->butcherRows($butchery['butcher']['rows']),
                'totals' => [
                    'orders' => $butcherTotals['orders'],
                    'input_kg' => $butcherTotals['input_kg'],
                    'actual_yield_percent' => $butcherTotals['actual_yield_percent'],
                    'expected_yield_percent' => $butcherTotals['expected_yield_percent'],
                    'deviation_points' => $butcherTotals['deviation_points'],
                    'alert_cuts' => $butcherTotals['alert_cuts'],
                ],
            ],
            'alerts' => [
                ...$this->expiryAlerts(),
                ...$this->butcheryAlerts($last7, $butchery['threshold_percent']),
                ...$this->purchaseAlerts($last7),
                ...$this->saleAlerts($last7),
            ],
        ];
    }

    /**
     * Rango local de los últimos `$daysBack + 1` días hasta hoy inclusive (C13).
     */
    private function trailingRange(int $daysBack): DateRange
    {
        $today = CarbonImmutable::now()->setTimezone(DisplayTimezone::CARACAS)->startOfDay();

        return DateRange::forLocalDates(
            $today->subDays($daysBack)->format('Y-m-d'),
            $today->format('Y-m-d'),
        );
    }

    /**
     * Serie de la tendencia diaria con los nombres de la pantalla; los días sin ventas ya llegan en
     * cero desde el reporte de ventas (C13).
     *
     * @param  list<array{date: string, label: string, ticket_count: int, total_ves: string, total_usd: string, kg: string, pieces: int}>  $daily
     * @return list<SeriesDay>
     */
    private function seriesDays(array $daily): array
    {
        $days = [];

        foreach ($daily as $day) {
            $days[] = [
                'date' => $day['date'],
                'label' => $day['label'],
                'usd' => $day['total_usd'],
                'ves' => $day['total_ves'],
                'kg' => $day['kg'],
                'tickets' => $day['ticket_count'],
            ];
        }

        return $days;
    }

    /**
     * Rendimiento por carnicero ponderado por kg de entrada (DEC-02): la consulta de rendimiento ya
     * devuelve la métrica y la desviación en puntos; aquí solo se eligen los campos de la pantalla.
     *
     * @param  list<array{key: int, label: string, orders: int, input_kg: string, output_kg: string, expected_kg: string, shrinkage_kg: string, shrinkage_percent: string|null, actual_yield_percent: string|null, expected_yield_percent: string|null, deviation_points: string|null, alert_orders: int, alert_cuts: int, over_threshold: bool, cuts: list<array<string, mixed>>}>  $rows
     * @return list<ButcherRow>
     */
    private function butcherRows(array $rows): array
    {
        $butchers = [];

        foreach ($rows as $row) {
            $butchers[] = [
                'butcher_name' => $row['label'],
                'orders' => $row['orders'],
                'input_kg' => $row['input_kg'],
                'actual_yield_percent' => $row['actual_yield_percent'],
                'expected_yield_percent' => $row['expected_yield_percent'],
                'deviation_points' => $row['deviation_points'],
                'alert_cuts' => $row['alert_cuts'],
            ];
        }

        return $butchers;
    }

    /**
     * Lotes vencidos y por vencer con saldo (M4): el umbral de «por vencer» es el configurado en
     * `InventoryOverview::expiryAlertDays()`, nunca un valor fijo (C6).
     *
     * @return list<AlertRow>
     */
    private function expiryAlerts(): array
    {
        $alertDays = $this->overview->expiryAlertDays();
        // Hoy es el día calendario de Caracas, no el de UTC (C13): si no, entre las 20:00 y las
        // 24:00 el lote que vence hoy figuraría vencido.
        $today = $this->stock->todayUtc();

        $expired = $this->stock->batchesWithTotals()
            ->where('balances.balance', '>', 0)
            ->whereNotNull('batches.expires_at')
            ->whereRaw('CAST(batches.expires_at AS date) < ?', [$today->toDateString()])
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.expires_at')
            ->orderBy('batches.id')
            ->get();

        $expiring = $this->stock->expiringWithin($this->stock->batchesWithTotals(), $alertDays)
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->orderBy('batches.expires_at')
            ->orderBy('batches.id')
            ->get();

        $alerts = [];

        foreach ($expired as $batch) {
            $expiry = CarbonImmutable::parse($batch->expires_at)->setTimezone('UTC')->startOfDay();
            $days = (int) $today->diff($expiry)->days;

            $alerts[] = [
                'group' => self::ALERT_INVENTORY,
                'title' => '«'.$this->productName($batch->product?->name).'» venció hace '.$this->daysLabel($days),
                'detail' => $this->lotDetail($batch->code, (string) $batch->getAttribute('balance'), (string) $batch->unit),
                'tone' => 'danger',
            ];
        }

        foreach ($expiring as $batch) {
            $expiry = CarbonImmutable::parse($batch->expires_at)->setTimezone('UTC')->startOfDay();
            $days = (int) $today->diff($expiry)->days;

            $alerts[] = [
                'group' => self::ALERT_INVENTORY,
                'title' => '«'.$this->productName($batch->product?->name).'» '
                    .($days === 0 ? 'vence hoy' : 'vence en '.$this->daysLabel($days)),
                'detail' => $this->lotDetail($batch->code, (string) $batch->getAttribute('balance'), (string) $batch->unit),
                'tone' => 'warning',
            ];
        }

        return $alerts;
    }

    /**
     * Despieces cerrados del período con cortes que superan el umbral configurado (BR-11). Una alerta
     * por orden, con el corte de mayor desviación absoluta.
     *
     * @return list<AlertRow>
     */
    private function butcheryAlerts(DateRange $range, string $threshold): array
    {
        $rows = DB::table('butchery_orders as orders')
            ->join('butchery_order_lines as lines', 'lines.order_id', '=', 'orders.id')
            ->join('products as cuts', 'cuts.id', '=', 'lines.cut_product_id')
            ->where('orders.status', 'closed')
            ->where('orders.closed_at', '>=', $range->fromUtc)
            ->where('orders.closed_at', '<', $range->toExclusiveUtc)
            ->whereNotNull('lines.deviation_percent')
            ->whereRaw('ABS(lines.deviation_percent) > ?', [$threshold])
            ->selectRaw('orders.id AS order_id')
            ->selectRaw('orders.code AS code')
            ->selectRaw('cuts.name AS cut_name')
            ->selectRaw('lines.deviation_percent AS deviation_percent')
            ->orderByDesc('orders.closed_at')
            ->orderBy('lines.id')
            ->get();

        /** @var array<int, array{code: string, cut: string, deviation: string, cuts: int}> $byOrder */
        $byOrder = [];

        foreach ($rows as $row) {
            $orderId = (int) $row->order_id;
            $deviation = $this->decimal($row->deviation_percent);
            $entry = $byOrder[$orderId] ?? [
                'code' => $this->text($row->code),
                'cut' => $this->text($row->cut_name),
                'deviation' => $deviation,
                'cuts' => 0,
            ];

            $entry['cuts']++;

            if ($this->absolute($deviation)->compare($this->absolute($entry['deviation'])) > 0) {
                $entry['cut'] = $this->text($row->cut_name);
                $entry['deviation'] = $deviation;
            }

            $byOrder[$orderId] = $entry;
        }

        $alerts = [];

        foreach ($byOrder as $entry) {
            $alerts[] = [
                'group' => self::ALERT_BUTCHERY,
                'title' => 'Despiece '.$entry['code'].': '
                    .($entry['cuts'] === 1 ? '1 corte fuera del umbral' : $entry['cuts'].' cortes fuera del umbral'),
                'detail' => '«'.$entry['cut'].'» '.$this->pointsLabel($entry['deviation'])
                    .' pts · umbral '.$this->decimalLabel($threshold, 2).' pts',
                'tone' => 'warning',
            ];
        }

        return $alerts;
    }

    /**
     * Recepciones del período con diferencia de peso entre lo pesado y lo facturado (BR-06).
     *
     * @return list<AlertRow>
     */
    private function purchaseAlerts(DateRange $range): array
    {
        $rows = DB::table('purchases')
            ->join('purchase_lines as lines', 'lines.purchase_id', '=', 'purchases.id')
            ->join('products', 'products.id', '=', 'lines.product_id')
            ->where('purchases.status', 'received')
            ->where('purchases.received_at', '>=', $range->fromUtc)
            ->where('purchases.received_at', '<', $range->toExclusiveUtc)
            ->whereNotNull('lines.weight_difference_kg')
            ->where('lines.weight_difference_kg', '<>', 0)
            ->selectRaw('purchases.supplier_invoice_number AS invoice')
            ->selectRaw('products.name AS product_name')
            ->selectRaw('lines.weight_difference_kg AS difference_kg')
            ->orderByDesc('purchases.received_at')
            ->orderBy('lines.id')
            ->get();

        $alerts = [];

        foreach ($rows as $row) {
            $difference = $this->decimal($row->difference_kg);

            $alerts[] = [
                'group' => self::ALERT_PURCHASES,
                'title' => 'Recepción con diferencia de peso · factura '.$this->text($row->invoice),
                'detail' => '«'.$this->productName($this->text($row->product_name)).'» '
                    .$this->signedWeightLabel($difference).' pesado vs facturado',
                'tone' => 'warning',
            ];
        }

        return $alerts;
    }

    /**
     * Ventas confirmadas del período con ajuste de stock pendiente o diferencia de sincronización
     * (BR-26): son las que el dueño debe revisar.
     *
     * @return list<AlertRow>
     */
    private function saleAlerts(DateRange $range): array
    {
        $sales = Sale::query()
            ->where('status', SaleStatus::Confirmed->value)
            ->where('sold_at', '>=', $range->fromUtc)
            ->where('sold_at', '<', $range->toExclusiveUtc)
            ->where(function ($query): void {
                $query->where('needs_inventory_adjustment', true)
                    ->orWhere('has_sync_discrepancy', true);
            })
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->get(['id', 'code', 'sold_at', 'total_usd', 'needs_inventory_adjustment', 'has_sync_discrepancy']);

        $alerts = [];

        foreach ($sales as $sale) {
            $adjustment = (bool) $sale->needs_inventory_adjustment;
            $discrepancy = (bool) $sale->has_sync_discrepancy;

            $reason = match (true) {
                $adjustment && $discrepancy => 'con ajuste de stock pendiente y diferencia de sincronización',
                $adjustment => 'con ajuste de stock pendiente',
                default => 'con diferencia de sincronización',
            };

            $alerts[] = [
                'group' => self::ALERT_SALES,
                'title' => 'Venta '.$sale->code.' '.$reason,
                'detail' => 'Vendida el '.$sale->sold_at->setTimezone(DisplayTimezone::CARACAS)->format('d/m/Y H:i')
                    .' · '.Money::display((string) $sale->total_usd, 'USD'),
                'tone' => $adjustment ? 'warning' : 'danger',
            ];
        }

        return $alerts;
    }

    /**
     * Detalle de un lote en la bandeja: código, cantidad y unidad (kg con 3 decimales, BR-01).
     */
    private function lotDetail(string $code, string $balance, string $unit): string
    {
        return $code.' · '.$this->quantityLabel($balance, $unit);
    }

    /**
     * Cantidad con su unidad: los kg se muestran con 3 decimales y las piezas como entero.
     */
    private function quantityLabel(string $quantity, string $unit): string
    {
        if (trim($unit) === 'kg') {
            return Weight::fromString($quantity)->toDisplayString().' kg';
        }

        return $this->decimalLabel($quantity, 0).' piezas';
    }

    /**
     * Diferencia de peso con su signo («−1,800 kg»).
     */
    private function signedWeightLabel(string $difference): string
    {
        $sign = str_starts_with($difference, '-') ? '−' : '+';

        return $sign.Weight::fromString(ltrim($difference, '-'))->toDisplayString().' kg';
    }

    /**
     * Puntos de desviación con signo y 2 decimales («-3,00»).
     */
    private function pointsLabel(string $deviation): string
    {
        return $this->decimalLabel($deviation, 2);
    }

    /**
     * Texto de un decimal con la escala pedida y formato es-VE (coma decimal).
     */
    private function decimalLabel(string $value, int $scale): string
    {
        $rounded = (string) DecimalScale::round($value, $scale);

        return $scale === 3
            ? EsVeNumberFormatter::formatKg($rounded)
            : EsVeNumberFormatter::format($rounded, $scale);
    }

    /**
     * «1 día» / «N días» para las alertas de vencimiento.
     */
    private function daysLabel(int $days): string
    {
        return $days === 1 ? '1 día' : $days.' días';
    }

    /**
     * Nombre del producto sin inventarlo: un producto ausente queda como «Producto sin nombre».
     */
    private function productName(?string $name): string
    {
        $trimmed = trim((string) $name);

        return $trimmed === '' ? 'Producto sin nombre' : $trimmed;
    }

    /**
     * Valor absoluto exacto de un decimal (C9, sin `abs()` de PHP sobre flotantes).
     */
    private function absolute(string $value): Number
    {
        $number = DecimalScale::parse($value);

        return $number->compare(new Number('0')) < 0 ? new Number('0') - $number : $number;
    }

    /**
     * Texto decimal exacto de un valor de la base.
     */
    private function decimal(mixed $value): string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return '0';
    }

    /**
     * Texto de la base con valor vacío si viene nulo.
     */
    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
