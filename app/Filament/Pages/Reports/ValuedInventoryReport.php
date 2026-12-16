<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Queries\ValuedInventoryReportQuery;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;

/**
 * DEC-06 / BR-14 / BR-15 / BR-17 / DEC-04 (A) / C5 / C9 / C14: reporte de inventario valorizado
 * (`/admin/reportes/inventario-valorizado`, d-inventario.html y la sección de inventario de
 * d-dashboard.html).
 *
 * Solo lectura: la vista dibuja lo que calcula `ValuedInventoryReportQuery` (C5, C9) y la
 * autorización sale de `ReportPage` (C14). El segmentado de tipo de producto filtra el detalle;
 * el período elegido afecta solo las mermas, porque la valorización es a la fecha de consulta. El
 * CSV exporta el detalle de la vista activa más una fila de totales (DEC-04 A).
 *
 * @phpstan-import-type CurrencyLine from ValuedInventoryReportQuery
 * @phpstan-import-type ProductRow from ValuedInventoryReportQuery
 * @phpstan-import-type TypeGroup from ValuedInventoryReportQuery
 * @phpstan-import-type ShrinkageRow from ValuedInventoryReportQuery
 * @phpstan-import-type NegativeBalance from ValuedInventoryReportQuery
 * @phpstan-import-type ValuedReport from ValuedInventoryReportQuery
 *
 * @phpstan-type ProductGroup array{type: string, label: string, rows: list<ProductRow>}
 */
class ValuedInventoryReport extends ReportPage
{
    protected string $view = 'filament.pages.reports.valued-inventory-report';

    protected static ?string $slug = 'reportes/inventario-valorizado';

    protected static ?string $navigationLabel = 'Inventario valorizado';

    protected static ?string $title = 'Inventario valorizado';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    /** Filtro de tipo de producto: todos (por defecto), materia prima, derivado o reventa. */
    public string $tab = 'all';

    public function getSubheading(): string|Htmlable|null
    {
        return 'Inventario al costo de los lotes vivos, en su moneda y normalizado a USD, con vencimientos y mermas';
    }

    /**
     * Tipos de producto del segmentado (docs/design.md §3 SegmentedControl).
     *
     * @return list<array{value: string, label: string}>
     */
    public function tabs(): array
    {
        return [
            ['value' => 'all', 'label' => 'Todos'],
            ['value' => 'raw_material', 'label' => 'Materia prima'],
            ['value' => 'derived', 'label' => 'Derivado'],
            ['value' => 'resale', 'label' => 'Reventa'],
        ];
    }

    /**
     * Filtro activo saneado: un valor desconocido vuelve a «Todos».
     */
    public function activeTab(): string
    {
        return in_array($this->tab, ['all', 'raw_material', 'derived', 'resale'], true) ? $this->tab : 'all';
    }

    /**
     * Rótulo del filtro activo para el título del detalle.
     */
    public function activeTabLabel(): string
    {
        $active = $this->activeTab();

        foreach ($this->tabs() as $tab) {
            if ($tab['value'] === $active) {
                return $tab['label'];
            }
        }

        return 'Todos';
    }

    /**
     * @return ValuedReport
     */
    public function report(): array
    {
        return app(ValuedInventoryReportQuery::class)->execute($this->dateRange());
    }

    /**
     * Detalle por producto agrupado por tipo (materia prima, derivado y reventa), filtrado por el
     * segmentado de la pantalla.
     *
     * @param  ValuedReport  $report
     * @return list<ProductGroup>
     */
    public function productGroups(array $report): array
    {
        $active = $this->activeTab();
        $groups = [];

        foreach ($report['types'] as $type) {
            if ($active !== 'all' && $active !== $type['type']) {
                continue;
            }

            $groups[] = [
                'type' => $type['type'],
                'label' => $type['label'],
                'rows' => array_values(array_filter(
                    $report['rows'],
                    fn (array $row): bool => $row['product_type'] === $type['type'],
                )),
            ];
        }

        return $groups;
    }

    /**
     * KPIs del inventario (docs/design.md §3 KpiCard): el valor normalizado es el principal y va en
     * «warning» cuando algún lote no se pudo normalizar (para no mostrar un total completo que no lo es).
     *
     * @param  ValuedReport  $report
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(array $report): array
    {
        $totals = $report['totals'];
        $batches = $totals['active_batches'];
        $expiring = $totals['expiring_batches'];
        $expired = $totals['expired_batches'];
        $shrinkage = $report['shrinkage']['total'];

        $valueLines = [
            Money::display($totals['normalized_usd'], 'USD'),
            'Por moneda: '.$this->moneyLabel($totals['value_by_currency']['USD'] ?? null, 'USD')
                .' · '.$this->moneyLabel($totals['value_by_currency']['VES'] ?? null, 'VES'),
        ];

        if (! $totals['normalized']) {
            $missing = $totals['unnormalized_products'];
            $valueLines[] = $missing === 1
                ? '1 producto sin tasa: se informa en su moneda'
                : $missing.' productos sin tasa: se informan en su moneda';
        }

        return [
            [
                'label' => 'Valor normalizado',
                'lines' => $valueLines,
                'tone' => $totals['normalized'] ? 'hero' : 'warning',
            ],
            [
                'label' => 'Lotes activos',
                'lines' => [
                    $batches === 1 ? '1 lote' : $batches.' lotes',
                    'Stock: '.$this->stockLabel($totals['stock_by_unit']),
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Por vencer y vencidos',
                'lines' => [
                    $expiring === 1 ? '1 por vencer' : $expiring.' por vencer',
                    $expired === 1 ? '1 vencido' : $expired.' vencidos',
                ],
                'tone' => $expired > 0 ? 'warning' : 'default',
            ],
            [
                'label' => 'Mermas del período',
                'lines' => [
                    $this->weightLabel($shrinkage['kg']).' kg',
                    Money::display($shrinkage['normalized_usd'], 'USD'),
                ],
                'tone' => $shrinkage['normalized'] ? 'default' : 'warning',
            ],
        ];
    }

    /**
     * Stock de los lotes vivos con su unidad («110,000 kg · 4,000 piezas»); los kg y las piezas
     * nunca se suman entre sí.
     *
     * @param  array<string, string>  $stockByUnit
     */
    public function stockLabel(array $stockByUnit): string
    {
        if ($stockByUnit === []) {
            return '—';
        }

        $parts = [];

        foreach ($stockByUnit as $unit => $stock) {
            $parts[] = $this->weightLabel($stock).' '.$this->unitLabel((string) $unit);
        }

        return implode(' · ', $parts);
    }

    /**
     * Valor del inventario en una moneda («$ 60,00», «Bs 600,00» o «—» si no hay lotes en ella).
     */
    public function moneyLabel(?string $amount, string $currency): string
    {
        return Money::display($amount, $currency);
    }

    /**
     * Valor unitario (costo promedio por kg o por pieza) con 4 decimales (BR-01).
     */
    public function unitCostLabel(?string $amount): string
    {
        return $amount === null ? '—' : $this->decimalLabel($amount, 4);
    }

    /**
     * Kg o piezas con 3 decimales (BR-01).
     */
    public function weightLabel(string $kg): string
    {
        return $this->decimalLabel($kg, 3);
    }

    /**
     * Unidad del producto en el idioma de la pantalla.
     */
    public function unitLabel(string $unit): string
    {
        return match ($unit) {
            'kg' => 'kg',
            'piece' => 'piezas',
            default => $unit,
        };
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
     * Exportación CSV del detalle de la vista activa (DEC-04 A): una fila por producto y moneda del
     * lote y, al final, la fila de totales del inventario. Cada fila repite el contexto del producto
     * para poder leerla sola en la hoja de cálculo.
     *
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    protected function exportData(): array
    {
        $report = $this->report();
        $rows = [];

        foreach ($this->productGroups($report) as $group) {
            foreach ($group['rows'] as $row) {
                foreach ($row['currency_breakdown'] as $line) {
                    $rows[] = [
                        $row['name'],
                        $row['product_type_label'],
                        $this->unitLabel($row['unit']),
                        $line['currency'],
                        ExportReportToCsvAction::decimal((string) $line['active_batches']),
                        ExportReportToCsvAction::decimal($line['stock'], 3),
                        ExportReportToCsvAction::decimal($line['avg_cost'], 4),
                        ExportReportToCsvAction::decimal($line['value']),
                        ExportReportToCsvAction::decimal($line['value_usd']),
                        $line['normalized'] ? 'Sí' : 'No',
                        ExportReportToCsvAction::decimal($row['avg_cost_usd'], 4),
                        ExportReportToCsvAction::decimal($row['normalized_usd']),
                        (string) $row['expiring_batches'],
                        (string) $row['expired_batches'],
                    ];
                }
            }
        }

        $totals = $report['totals'];

        $rows[] = [
            'Total del inventario',
            '',
            '',
            'USD y VES',
            (string) $totals['active_batches'],
            $this->stockLabel($totals['stock_by_unit']),
            '',
            $this->moneyByCurrencyLabel($totals['value_by_currency']),
            ExportReportToCsvAction::decimal($totals['normalized_usd']),
            $totals['normalized'] ? 'Sí' : 'No',
            '',
            '',
            (string) $totals['expiring_batches'],
            (string) $totals['expired_batches'],
        ];

        return [
            'headers' => [
                'Producto',
                'Tipo',
                'Unidad',
                'Moneda del lote',
                'Lotes activos',
                'Stock',
                'Costo promedio en su moneda',
                'Valor en su moneda',
                'Valor normalizado USD de la línea',
                'Normalizado',
                'Costo promedio USD del producto',
                'Valor normalizado USD del producto',
                'Lotes por vencer',
                'Lotes vencidos',
            ],
            'rows' => $rows,
        ];
    }

    protected function exportPrefix(): string
    {
        return 'inventario-valorizado';
    }

    /**
     * @param  array<string, string>  $values
     */
    private function moneyByCurrencyLabel(array $values): string
    {
        $parts = [];

        foreach ($values as $currency => $value) {
            $parts[] = trim($this->moneyLabel($value, (string) $currency));
        }

        return implode(' · ', $parts);
    }
}
