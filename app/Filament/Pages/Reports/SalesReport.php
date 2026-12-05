<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Queries\SalesReportQuery;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\Weight;
use BackedEnum;
use BcMath\Number;
use Illuminate\Contracts\Support\Htmlable;

/**
 * BR-19 / BR-21 / BR-24 / DEC-05 / DEC-08: Reporte de ventas de la oficina
 * (`/admin/reportes/ventas`, d-dashboard.html + m-inicio.html). Muestra los KPIs del
 * período, la tendencia diaria en barras, el cobrado neto por método de pago y la tabla
 * de ventas confirmadas. Todo se calcula en el servidor (C5, C9): la vista solo dibuja.
 *
 * @phpstan-type DailyRow array{date: string, label: string, ticket_count: int, total_ves: string, total_usd: string, kg: string, pieces: int}
 * @phpstan-type PaymentRow array{payment_method_id: int, code: string, name: string, currency: string, is_cash: bool, payments_in: string, change_out: string, net_native: string, net_ves: string, net_usd: string}
 * @phpstan-type SalesRow array{id: int, code: string, sold_at_local: string, customer_name: string, payment_condition: string, total_ves: string, total_usd: string}
 * @phpstan-type ReportData array{
 *     range: array{from: string, to: string, label: string},
 *     sales: array{tickets: int, voided_count: int, gross_ves: string, gross_usd: string, kg: string, pieces: int},
 *     tax: array{exempt_ves: string, exempt_usd: string, taxable_ves: string, taxable_usd: string, tax_ves: string, tax_usd: string, igtf_ves: string, igtf_usd: string, rates: list<array{rate: string, base_ves: string, base_usd: string, tax_ves: string, tax_usd: string}>},
 *     returns: array{period: array{count: int, total_ves: string, total_usd: string}, previous: array{count: int, total_ves: string, total_usd: string}, total: array{count: int, total_ves: string, total_usd: string}},
 *     net: array{ves: string, usd: string},
 *     payments: array{methods: list<PaymentRow>, total_ves: string, total_usd: string},
 *     daily: list<DailyRow>,
 *     sales_rows: list<SalesRow>,
 * }
 */
class SalesReport extends ReportPage
{
    protected string $view = 'filament.pages.reports.sales-report';

    protected static ?string $slug = 'reportes/ventas';

    protected static ?string $navigationLabel = 'Reporte de ventas';

    protected static ?string $title = 'Reporte de ventas';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    /** Métrica de la tendencia diaria: USD, Bs o kg (SegmentedControl de docs/design.md §3). */
    public string $chartMetric = 'usd';

    public function getSubheading(): string|Htmlable|null
    {
        return 'Ventas confirmadas del período, con devoluciones y cobrado neto por método de pago';
    }

    /**
     * @return ReportData
     */
    public function report(): array
    {
        return app(SalesReportQuery::class)->execute($this->dateRange());
    }

    /**
     * KPIs del período. El principal va en variante «hero» (docs/design.md §3).
     *
     * @param  ReportData  $report
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(array $report): array
    {
        $netUsd = Money::fromString($report['net']['usd']);
        $periodReturns = $report['returns']['period'];
        $previousReturns = $report['returns']['previous'];

        $tickets = (string) $report['sales']['tickets'];
        $voided = $report['sales']['voided_count'];

        return [
            [
                'label' => 'Ventas netas del período',
                'lines' => [
                    Money::display($report['net']['usd'], 'USD'),
                    Money::display($report['net']['ves'], 'VES'),
                ],
                'tone' => $netUsd->isNegative() ? 'warning' : 'hero',
            ],
            [
                'label' => 'Ventas brutas',
                'lines' => [
                    Money::display($report['sales']['gross_usd'], 'USD'),
                    Money::display($report['sales']['gross_ves'], 'VES'),
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Tickets',
                'lines' => [
                    $tickets === '1' ? '1 venta' : $tickets.' ventas',
                    $voided === 1 ? '1 anulada' : $voided.' anuladas',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Vendido',
                'lines' => [
                    Weight::fromString($report['sales']['kg'])->toDisplayString().' kg',
                    $report['sales']['pieces'] === 1 ? '1 pieza' : $report['sales']['pieces'].' piezas',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Devoluciones del período',
                'lines' => [
                    Money::display($periodReturns['total_usd'], 'USD'),
                    Money::display($periodReturns['total_ves'], 'VES'),
                ],
                'tone' => Money::fromString($periodReturns['total_usd'])->compareTo(Money::zero()) > 0 ? 'warning' : 'default',
            ],
            [
                'label' => 'Devoluciones de períodos anteriores',
                'lines' => [
                    Money::display($previousReturns['total_usd'], 'USD'),
                    Money::display($previousReturns['total_ves'], 'VES'),
                ],
                'tone' => Money::fromString($previousReturns['total_usd'])->compareTo(Money::zero()) > 0 ? 'warning' : 'default',
            ],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function chartMetricOptions(): array
    {
        return [
            ['value' => 'usd', 'label' => 'Dólares'],
            ['value' => 'ves', 'label' => 'Bolívares'],
            ['value' => 'kg', 'label' => 'Kilos'],
        ];
    }

    public function setChartMetric(string $metric): void
    {
        if (! in_array($metric, ['usd', 'ves', 'kg'], true)) {
            return;
        }

        $this->chartMetric = $metric;
    }

    /**
     * Barras de la tendencia diaria. El porcentaje se calcula aquí, en el servidor, con
     * BcMath (C5, C9): la vista solo dibuja lo que recibe.
     *
     * @param  ReportData|null  $report
     * @return list<array{label: string, percent: int, display: string, muted: bool}>
     */
    public function chartBars(?array $report = null): array
    {
        $report ??= $this->report();
        $metric = $this->chartMetric;
        $zero = new Number('0');
        $hundred = new Number('100');
        $max = $zero;

        /** @var array<string, Number> $values */
        $values = [];

        foreach ($report['daily'] as $index => $row) {
            $value = match ($metric) {
                'ves' => DecimalScale::parse($row['total_ves']),
                'kg' => DecimalScale::parse($row['kg']),
                default => DecimalScale::parse($row['total_usd']),
            };

            $values[(string) $index] = $value;

            if ($value->compare($max) > 0) {
                $max = $value;
            }
        }

        $bars = [];

        foreach ($report['daily'] as $index => $row) {
            $value = $values[(string) $index] ?? $zero;
            $percent = 0;

            if ($max->compare($zero) > 0 && $value->compare($zero) > 0) {
                $percent = (int) (string) DecimalScale::round($value->div($max, 10) * $hundred, 0);

                // Una venta mínima nunca desaparece del gráfico.
                if ($percent === 0) {
                    $percent = 1;
                }
            }

            $bars[] = [
                'label' => $row['label'],
                'percent' => $percent,
                'display' => $this->chartValueDisplay($metric, $row),
                'muted' => $value->compare($zero) === 0,
            ];
        }

        return $bars;
    }

    /**
     * Texto accesible del valor de una barra (tooltip del gráfico).
     *
     * @param  DailyRow  $row
     */
    private function chartValueDisplay(string $metric, array $row): string
    {
        return match ($metric) {
            'ves' => Money::display($row['total_ves'], 'VES'),
            'kg' => Weight::fromString($row['kg'])->toDisplayString().' kg',
            default => Money::display($row['total_usd'], 'USD'),
        };
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    protected function exportData(): array
    {
        $report = $this->report();

        $rows = [];

        foreach ($report['sales_rows'] as $row) {
            $rows[] = [
                $row['code'],
                $row['sold_at_local'],
                $row['customer_name'],
                $row['payment_condition'],
                ExportReportToCsvAction::decimal($row['total_usd']),
                ExportReportToCsvAction::decimal($row['total_ves']),
            ];
        }

        return [
            'headers' => ['Venta', 'Fecha (Caracas)', 'Cliente', 'Condición', 'Total USD', 'Total Bs'],
            'rows' => $rows,
        ];
    }

    protected function exportPrefix(): string
    {
        return 'ventas';
    }
}
