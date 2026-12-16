<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Queries\ButcheryYieldReportQuery;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\DecimalScale;
use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;

/**
 * BR-28 / BR-08 / BR-11 / DEC-02 / DEC-04 (A) / C5 / C9 / C14: reporte de rendimiento de despiece
 * (`/admin/reportes/rendimiento`, sección «Rendimiento» de d-dashboard.html).
 *
 * Tres vistas: por orden, por materia prima y por carnicero, cada una con su desglose por corte
 * (DEC-02). Todo se calcula en el servidor (`ButcheryYieldReportQuery`, C5/C9): la vista solo
 * formatea y la autorización sale de `ReportPage` (C14). El CSV exporta la vista activa (DEC-04 A).
 *
 * @phpstan-import-type CutRow from ButcheryYieldReportQuery
 * @phpstan-import-type OrderRow from ButcheryYieldReportQuery
 * @phpstan-import-type GroupRow from ButcheryYieldReportQuery
 * @phpstan-import-type YieldTotals from ButcheryYieldReportQuery
 *
 * @phpstan-type YieldReport array{
 *     range: array{from: string, to: string, label: string},
 *     threshold_percent: string,
 *     order: array{rows: list<OrderRow>, totals: YieldTotals},
 *     raw_material: array{rows: list<GroupRow>, totals: YieldTotals},
 *     butcher: array{rows: list<GroupRow>, totals: YieldTotals},
 * }
 */
class ButcheryYieldReport extends ReportPage
{
    protected string $view = 'filament.pages.reports.butchery-yield-report';

    protected static ?string $slug = 'reportes/rendimiento';

    protected static ?string $navigationLabel = 'Rendimiento de despiece';

    protected static ?string $title = 'Rendimiento de despiece';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    /** Vista activa: por orden (por defecto), por materia prima o por carnicero. */
    public string $tab = ButcheryYieldReportQuery::VIEW_ORDER;

    /**
     * Grupos con el desglose por corte desplegado, por clave («order:1», «raw_material:2»,
     * «butcher:3»). Se guarda como mapa para que Livewire conserve la selección al cambiar de vista.
     *
     * @var array<string, bool>
     */
    public array $expanded = [];

    public function getSubheading(): string|Htmlable|null
    {
        return 'Rendimiento real del despiece contra la plantilla, por orden, materia prima y carnicero';
    }

    /**
     * Vistas del reporte (docs/design.md §3 SegmentedControl).
     *
     * @return list<array{value: string, label: string}>
     */
    public function tabs(): array
    {
        return [
            ['value' => ButcheryYieldReportQuery::VIEW_ORDER, 'label' => 'Por orden'],
            ['value' => ButcheryYieldReportQuery::VIEW_RAW_MATERIAL, 'label' => 'Por materia prima'],
            ['value' => ButcheryYieldReportQuery::VIEW_BUTCHER, 'label' => 'Por carnicero'],
        ];
    }

    /**
     * Vista activa saneada: un valor desconocido vuelve a «Por orden».
     */
    public function activeTab(): string
    {
        $views = array_column($this->tabs(), 'value');

        return in_array($this->tab, $views, true) ? $this->tab : ButcheryYieldReportQuery::VIEW_ORDER;
    }

    /**
     * Reporte completo del período elegido.
     *
     * @return YieldReport
     */
    public function report(): array
    {
        return app(ButcheryYieldReportQuery::class)->execute($this->dateRange());
    }

    /**
     * Clave del arreglo del reporte que corresponde a la vista activa.
     */
    public function viewKey(): string
    {
        return match ($this->activeTab()) {
            ButcheryYieldReportQuery::VIEW_RAW_MATERIAL => 'raw_material',
            ButcheryYieldReportQuery::VIEW_BUTCHER => 'butcher',
            default => 'order',
        };
    }

    /**
     * Cabecera de la primera columna de la tabla según la vista.
     */
    public function groupColumnLabel(): string
    {
        return match ($this->activeTab()) {
            ButcheryYieldReportQuery::VIEW_RAW_MATERIAL => 'Materia prima',
            ButcheryYieldReportQuery::VIEW_BUTCHER => 'Carnicero',
            default => 'Orden',
        };
    }

    /**
     * Clave de despliegue de una fila de la vista activa.
     *
     * @param  array<string, mixed>  $row
     */
    public function rowKey(array $row): string
    {
        $prefix = match ($this->activeTab()) {
            ButcheryYieldReportQuery::VIEW_RAW_MATERIAL => 'raw_material',
            ButcheryYieldReportQuery::VIEW_BUTCHER => 'butcher',
            default => 'order',
        };

        return $prefix.':'.(string) ($row['key'] ?? $row['id'] ?? '');
    }

    public function toggleExpanded(string $key): void
    {
        $this->expanded[$key] = ! ($this->expanded[$key] ?? false);
    }

    public function isExpanded(string $key): bool
    {
        return $this->expanded[$key] ?? false;
    }

    /**
     * KPIs de la vista activa: el rendimiento va en variante «hero» cuando alcanza la plantilla y en
     * «warning» cuando queda por debajo (docs/design.md §3 KpiCard y DeviationIndicator).
     *
     * @param  YieldTotals  $totals
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(array $totals, string $thresholdPercent): array
    {
        $deviation = $totals['deviation_points'];
        $alerts = $totals['alert_cuts'];
        $orders = $totals['orders'];

        return [
            [
                'label' => 'Rendimiento real',
                'lines' => [
                    $this->percentCell($totals['actual_yield_percent']),
                    'Plantilla '.$this->percentCell($totals['expected_yield_percent'])
                        .' · desviación '.$this->pointsCell($deviation),
                ],
                'tone' => $deviation !== null && DecimalScale::parse($deviation)->compare(DecimalScale::parse('0')) < 0
                    ? 'warning'
                    : 'hero',
            ],
            [
                'label' => 'Kg despiezados',
                'lines' => [
                    $this->weightLabel($totals['input_kg']),
                    $this->weightLabel($totals['output_kg']).' de salida',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Merma real',
                'lines' => [
                    $this->weightLabel($totals['shrinkage_kg']),
                    $this->percentCell($totals['shrinkage_percent']).' de la entrada',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Cortes fuera del umbral',
                'lines' => [
                    $alerts === 1 ? '1 corte' : $alerts.' cortes',
                    ($orders === 1 ? '1 orden' : $orders.' órdenes').' · umbral '.$this->decimalLabel($thresholdPercent, 2).' pts',
                ],
                'tone' => $alerts > 0 ? 'warning' : 'default',
            ],
        ];
    }

    /**
     * Porcentaje de pantalla con 2 decimales y su signo, o «—» cuando no se puede calcular.
     */
    public function percentCell(?string $percent): string
    {
        return $percent === null ? '—' : $this->decimalLabel($percent, 2).' %';
    }

    /**
     * Desviación en puntos con su signo explícito («+4,00 pts», «−2,33 pts», «0,00 pts»).
     */
    public function pointsCell(?string $points): string
    {
        if ($points === null) {
            return '—';
        }

        $isNegative = DecimalScale::parse($points)->compare(DecimalScale::parse('0')) < 0;
        $label = $this->decimalLabel($points, 2);

        return ($isNegative || $label === '0,00' ? '' : '+').$label.' pts';
    }

    /**
     * Peso con 3 decimales y su unidad (BR-01: los kg van con 3 decimales).
     */
    public function weightLabel(string $kg): string
    {
        return $this->decimalLabel($kg, 3).' kg';
    }

    /**
     * Costo asignado del corte con 2 decimales (BR-12; un monto nunca lleva 4).
     */
    public function moneyLabel(string $amount): string
    {
        return '$ '.$this->decimalLabel($amount, 2);
    }

    /**
     * Decimal de pantalla con la escala pedida y formato es-VE (coma decimal).
     */
    public function decimalLabel(string $value, int $scale): string
    {
        $rounded = (string) DecimalScale::round($value, $scale);

        return $scale === 3
            ? EsVeNumberFormatter::formatKg($rounded)
            : EsVeNumberFormatter::format($rounded, $scale);
    }

    /**
     * Exportación CSV de la vista activa (DEC-04 A): una fila por agrupación y, debajo, una fila por
     * corte del desglose consolidado, repitiendo el contexto del grupo para que cada fila se lea sola.
     *
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    protected function exportData(): array
    {
        $report = $this->report();
        $view = $report[$this->viewKey()];

        $rows = [];

        foreach ($view['rows'] as $row) {
            $label = $this->exportRowLabel($row);

            $rows[] = [
                $label,
                'Todos los cortes',
                (string) ($row['orders'] ?? 1),
                ExportReportToCsvAction::decimal($row['input_kg'], 3),
                ExportReportToCsvAction::decimal($row['output_kg'], 3),
                ExportReportToCsvAction::decimal($row['expected_kg'], 3),
                ExportReportToCsvAction::decimal($row['shrinkage_kg'], 3),
                ExportReportToCsvAction::decimal($row['shrinkage_percent'], 2),
                ExportReportToCsvAction::decimal($row['actual_yield_percent'], 2),
                ExportReportToCsvAction::decimal($row['expected_yield_percent'], 2),
                ExportReportToCsvAction::decimal($row['deviation_points'], 2),
                $row['over_threshold'] ? 'Sí' : 'No',
                '100,00',
                ExportReportToCsvAction::decimal($this->allocatedTotal($row), 2),
            ];

            foreach ($row['cuts'] as $cut) {
                $rows[] = [
                    $label,
                    $cut['cut_name'],
                    (string) ($row['orders'] ?? 1),
                    ExportReportToCsvAction::decimal($row['input_kg'], 3),
                    ExportReportToCsvAction::decimal($row['output_kg'], 3),
                    ExportReportToCsvAction::decimal($cut['expected_weight_kg'], 3),
                    ExportReportToCsvAction::decimal($row['shrinkage_kg'], 3),
                    ExportReportToCsvAction::decimal($row['shrinkage_percent'], 2),
                    ExportReportToCsvAction::decimal($cut['actual_yield_percent'], 2),
                    ExportReportToCsvAction::decimal($cut['expected_yield_percent'], 2),
                    ExportReportToCsvAction::decimal($cut['deviation_percent'], 2),
                    $cut['over_threshold'] ? 'Sí' : 'No',
                    ExportReportToCsvAction::decimal($cut['share_percent'], 2),
                    ExportReportToCsvAction::decimal($cut['allocated_cost'], 2),
                ];
            }
        }

        return [
            'headers' => [
                $this->groupColumnLabel().' / agrupación',
                'Corte',
                'Órdenes',
                'Kg de entrada',
                'Kg de salida',
                'Kg esperados',
                'Merma kg',
                'Merma %',
                'Rendimiento real %',
                'Rendimiento plantilla %',
                'Desviación pts',
                'Sobre el umbral ('.ExportReportToCsvAction::decimal($report['threshold_percent'], 2).' pts)',
                'Participación %',
                'Costo asignado USD',
            ],
            'rows' => $rows,
        ];
    }

    protected function exportPrefix(): string
    {
        return 'rendimiento';
    }

    /**
     * Nombre de la agrupación exportada. En la vista por orden lleva el mismo contexto que la
     * primera celda de la tabla (código, cierre, materia prima y carnicero), para que la fila se
     * lea sola en la hoja de cálculo.
     *
     * @param  OrderRow|GroupRow  $row
     */
    private function exportRowLabel(array $row): string
    {
        if (array_key_exists('code', $row)) {
            return implode(' · ', [$row['code'], $row['closed_at_local'], $row['raw_material_name'], $row['butcher_name']]);
        }

        return (string) $row['label'];
    }

    /**
     * Costo asignado del grupo: la suma del desglose por corte (BR-12).
     *
     * @param  OrderRow|GroupRow  $row
     */
    private function allocatedTotal(array $row): string
    {
        $total = DecimalScale::parse('0');

        foreach ($row['cuts'] as $cut) {
            $total = $total->add(DecimalScale::parse($cut['allocated_cost']));
        }

        return (string) DecimalScale::round($total, 2);
    }
}
