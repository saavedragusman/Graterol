<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Queries\CatalogReferenceMarginQuery;
use App\Domain\Reports\Queries\CutMarginReportQuery;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;

/**
 * BR-28 / DEC-01 (C) / DEC-04 (A) / C5 / C9 / C14: reporte de margen por corte
 * (`/admin/reportes/margen-por-corte`, sección «Margen por corte» de d-dashboard.html).
 *
 * Dos pestañas: «Margen realizado» (ventas confirmadas del período, neto de IVA y de devoluciones) y
 * «Referencia de catálogo» (precio detal vigente contra el último costo asignado de despiece). Todo se
 * calcula en el servidor (C5, C9): la vista solo formatea; la autorización sale de `ReportPage` (C14).
 *
 * @phpstan-type RealizedRow array{product_id: int, product_name: string, unit: string, product_type: string, quantity: string, avg_price_usd: string|null, avg_cost_usd: string|null, revenue_usd: string, revenue_ves: string, cost_usd: string, margin_usd: string, margin_percent: string|null, margin_bar: int, has_incomplete_cost: bool}
 * @phpstan-type RealizedReport array{range: array{from: string, to: string, label: string}, product_type: string, rows: list<RealizedRow>, totals: array{products: int, quantity: string, revenue_usd: string, revenue_ves: string, cost_usd: string, margin_usd: string, margin_percent: string|null, incomplete_products: int}}
 * @phpstan-type CatalogRow array{product_id: int, product_name: string, unit: string, product_type: string, price_amount: string|null, price_currency: string|null, price_usd: string|null, cost_usd: string|null, margin_usd: string|null, margin_percent: string|null, margin_bar: int|null, closed_at_local: string|null, missing_price: bool, missing_cost: bool}
 * @phpstan-type CatalogReport array{product_type: string, rows: list<CatalogRow>, totals: array{products: int, with_price: int, with_cost: int, covered: int, coverage_percent: string, margin_percent: string|null}}
 */
class CutMarginReport extends ReportPage
{
    protected string $view = 'filament.pages.reports.cut-margin-report';

    protected static ?string $slug = 'reportes/margen-por-corte';

    protected static ?string $navigationLabel = 'Margen por corte';

    protected static ?string $title = 'Margen por corte';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    /** Pestaña activa: «Margen realizado» (por defecto) o «Referencia de catálogo». */
    public string $tab = 'realized';

    /** Filtro por tipo de producto: derivados (cortes) por defecto o todos. */
    public string $productType = 'derived';

    public function getSubheading(): string|Htmlable|null
    {
        return 'Margen por corte: precio de venta menos costo asignado del despiece';
    }

    /**
     * Pestañas del reporte.
     *
     * @return list<array{value: string, label: string}>
     */
    public function tabs(): array
    {
        return [
            ['value' => 'realized', 'label' => 'Margen realizado'],
            ['value' => 'catalog', 'label' => 'Referencia de catálogo'],
        ];
    }

    /**
     * Pestaña activa, saneada: un valor desconocido vuelve a «Margen realizado».
     */
    public function activeTab(): string
    {
        return in_array($this->tab, ['realized', 'catalog'], true) ? $this->tab : 'realized';
    }

    /**
     * Opciones del segmentado de tipo de producto (docs/design.md §3 SegmentedControl).
     *
     * @return list<array{value: string, label: string}>
     */
    public function productTypeOptions(): array
    {
        return [
            ['value' => 'derived', 'label' => 'Derivados (cortes)'],
            ['value' => 'all', 'label' => 'Todos'],
        ];
    }

    public function setProductType(string $productType): void
    {
        if (! in_array($productType, ['derived', 'all'], true)) {
            return;
        }

        $this->productType = $productType;
    }

    /**
     * Tipo de producto resuelto del filtro: null significa «Todos».
     */
    public function productTypeFilter(): ?ProductType
    {
        return $this->productType === 'all' ? null : ProductType::Derived;
    }

    /**
     * @return RealizedReport
     */
    public function realizedReport(): array
    {
        return app(CutMarginReportQuery::class)->execute($this->dateRange(), $this->productTypeFilter());
    }

    /**
     * @return CatalogReport
     */
    public function catalogReport(): array
    {
        return app(CatalogReferenceMarginQuery::class)->execute($this->productTypeFilter());
    }

    /**
     * KPIs de «Margen realizado»: el margen va en variante «hero» (docs/design.md §3).
     *
     * @param  RealizedReport  $report
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getRealizedKpis(array $report): array
    {
        $totals = $report['totals'];
        $margin = Money::fromString($totals['margin_usd']);
        $incomplete = $totals['incomplete_products'];
        $products = $totals['products'];

        return [
            [
                'label' => 'Margen del período',
                'lines' => [
                    Money::display($totals['margin_usd'], 'USD'),
                    $totals['margin_percent'] === null
                        ? 'Sin ingreso en el período'
                        : $this->percentLabel($totals['margin_percent']).' % del ingreso',
                ],
                'tone' => $margin->isNegative() ? 'warning' : 'hero',
            ],
            [
                'label' => 'Ingreso neto de IVA',
                'lines' => [
                    Money::display($totals['revenue_usd'], 'USD'),
                    Money::display($totals['revenue_ves'], 'VES'),
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Costo asignado del despiece',
                'lines' => [
                    Money::display($totals['cost_usd'], 'USD'),
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Cortes con margen',
                'lines' => [
                    $products === 1 ? '1 producto vendido' : $products.' productos vendidos',
                    $incomplete === 0
                        ? 'Costo completo'
                        : ($incomplete === 1 ? '1 con costo incompleto' : $incomplete.' con costo incompleto'),
                ],
                'tone' => $incomplete === 0 ? 'default' : 'warning',
            ],
        ];
    }

    /**
     * KPIs de «Referencia de catálogo»: la cobertura va en variante «hero» (docs/design.md §3).
     *
     * @param  CatalogReport  $report
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getCatalogKpis(array $report): array
    {
        $totals = $report['totals'];
        $uncovered = $totals['products'] - $totals['covered'];

        return [
            [
                'label' => 'Cobertura de catálogo',
                'lines' => [
                    $this->percentLabel($totals['coverage_percent']).' %',
                    $totals['covered'].' de '.$totals['products'].' productos con precio y costo',
                ],
                'tone' => $uncovered === 0 ? 'hero' : 'default',
            ],
            [
                'label' => 'Precio detal vigente',
                'lines' => [
                    $totals['with_price'] === 1 ? '1 producto' : $totals['with_price'].' productos',
                    'Lista detal configurada',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Último costo de despiece',
                'lines' => [
                    $totals['with_cost'] === 1 ? '1 producto' : $totals['with_cost'].' productos',
                    'Despiece cerrado con peso real',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Margen de referencia',
                'lines' => [
                    $totals['margin_percent'] === null
                        ? '—'
                        : $this->percentLabel($totals['margin_percent']).' %',
                    $uncovered === 0 ? 'Catálogo completo' : $uncovered.' sin precio o sin costo',
                ],
                'tone' => $totals['margin_percent'] !== null && DecimalScale::parse($totals['margin_percent'])->compare(DecimalScale::parse('0')) < 0
                    ? 'warning'
                    : 'default',
            ],
        ];
    }

    /**
     * Etiqueta del tipo de producto para pantalla (AGENTS §6: la interfaz en español).
     */
    public function typeLabel(string $productType): string
    {
        return match ($productType) {
            ProductType::RawMaterial->value => 'Materia prima',
            ProductType::Derived->value => 'Derivado (corte)',
            ProductType::Resale->value => 'Reventa',
            default => $productType,
        };
    }

    /**
     * Etiqueta de la unidad de venta para pantalla.
     */
    public function unitLabel(string $unit): string
    {
        return $unit === Unit::Piece->value ? 'Pieza' : 'Kg';
    }

    /**
     * Valor unitario (4 decimales) con su moneda, o «—» cuando no se puede calcular.
     */
    public function unitAmountLabel(?string $amount): string
    {
        return $amount === null ? '—' : '$ '.$this->decimalLabel($amount, 4);
    }

    /**
     * Porcentaje con 2 decimales, o «—» cuando no se puede calcular.
     */
    public function percentLabel(?string $percent): string
    {
        return $percent === null ? '—' : $this->decimalLabel($percent, 2);
    }

    /**
     * Porcentaje de pantalla con su signo: «21,25 %» o «—» cuando no hay ingreso con el que calcularlo.
     */
    public function percentCell(?string $percent): string
    {
        return $percent === null ? '—' : $this->percentLabel($percent).' %';
    }

    /**
     * Cantidad con 3 decimales y su unidad (BR-01: el peso va con 3 decimales).
     */
    public function quantityLabel(string $quantity, string $unit): string
    {
        return $this->decimalLabel($quantity, 3).' '.strtolower($this->unitLabel($unit));
    }

    /**
     * Exportación CSV de la pestaña activa (DEC-04 A).
     *
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    protected function exportData(): array
    {
        return $this->activeTab() === 'catalog'
            ? $this->catalogExportData()
            : $this->realizedExportData();
    }

    protected function exportPrefix(): string
    {
        return 'margen-por-corte';
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    private function realizedExportData(): array
    {
        $rows = [];

        foreach ($this->realizedReport()['rows'] as $row) {
            $rows[] = [
                $row['product_name'],
                $this->typeLabel($row['product_type']),
                $this->unitLabel($row['unit']),
                ExportReportToCsvAction::decimal($row['quantity'], 3),
                ExportReportToCsvAction::decimal($row['avg_price_usd'], 4),
                ExportReportToCsvAction::decimal($row['avg_cost_usd'], 4),
                ExportReportToCsvAction::decimal($row['revenue_usd']),
                ExportReportToCsvAction::decimal($row['revenue_ves']),
                ExportReportToCsvAction::decimal($row['cost_usd']),
                ExportReportToCsvAction::decimal($row['margin_usd']),
                ExportReportToCsvAction::decimal($row['margin_percent']),
                $row['has_incomplete_cost'] ? 'Sí' : 'No',
            ];
        }

        return [
            'headers' => [
                'Producto',
                'Tipo',
                'Unidad',
                'Cantidad vendida',
                'Precio promedio USD',
                'Costo promedio USD',
                'Ingreso USD',
                'Ingreso Bs',
                'Costo USD',
                'Margen USD',
                'Margen %',
                'Costo incompleto',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    private function catalogExportData(): array
    {
        $rows = [];

        foreach ($this->catalogReport()['rows'] as $row) {
            $rows[] = [
                $row['product_name'],
                $this->typeLabel($row['product_type']),
                $this->unitLabel($row['unit']),
                ExportReportToCsvAction::decimal($row['price_amount'], 4),
                $row['price_currency'] ?? '',
                ExportReportToCsvAction::decimal($row['price_usd'], 4),
                ExportReportToCsvAction::decimal($row['cost_usd'], 4),
                ExportReportToCsvAction::decimal($row['margin_usd'], 4),
                ExportReportToCsvAction::decimal($row['margin_percent']),
                $row['closed_at_local'] ?? '',
            ];
        }

        return [
            'headers' => [
                'Producto',
                'Tipo',
                'Unidad',
                'Precio detal',
                'Moneda',
                'Precio detal USD',
                'Último costo USD',
                'Margen de referencia USD',
                'Margen de referencia %',
                'Cierre del despiece',
            ],
            'rows' => $rows,
        ];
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
}
