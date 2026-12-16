<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Reports\Queries\DashboardSummaryQuery;
use App\Domain\Reports\Report;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\Sale;
use App\Filament\Pages\Reports\ButcheryYieldReport;
use App\Filament\Pages\Reports\CutMarginReport;
use App\Filament\Pages\Reports\SalesReport;
use App\Filament\Pages\Reports\ValuedInventoryReport;
use App\Filament\Resources\ButcheryOrderResource;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\PurchaseResource;
use App\Filament\Resources\SaleResource;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\HomeGreeting;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\Weight;
use BcMath\Number;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

/**
 * Inicio de la oficina (d-dashboard.html, DEC-03 A): saludo y fecha en Caracas más el resumen
 * ejecutivo de M6. Los bloques con cifras solo se renderizan para quien puede ver reportes
 * (`reports.view`, C14); los demás roles ven el saludo y accesos rápidos a lo que sus propias
 * Policies les permiten. Todo se calcula en el servidor (C5, C9) con `DashboardSummaryQuery`, que
 * compone las consultas de los cuatro reportes; la vista solo dibuja con los tokens del tema.
 *
 * @phpstan-import-type DashboardSummary from DashboardSummaryQuery
 * @phpstan-import-type SeriesDay from DashboardSummaryQuery
 * @phpstan-import-type PaymentRow from DashboardSummaryQuery
 * @phpstan-import-type AlertRow from DashboardSummaryQuery
 *
 * @phpstan-type Kpi array{label: string, lines: list<string>, tone: string}
 * @phpstan-type ChartBar array{label: string, percent: int, display: string, muted: bool}
 * @phpstan-type PaymentShare array{name: string, percent: int, amount: string, equivalent: string, currency: string}
 * @phpstan-type QuickLink array{label: string, description: string, url: string, icon: string, badge?: string|null, featured?: bool}
 */
class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Inicio';

    protected static ?string $navigationLabel = 'Inicio';

    protected string $view = 'filament.pages.dashboard';

    /** Métrica del gráfico de los últimos 14 días: USD, Bs o kg (SegmentedControl de design.md §3). */
    public string $chartMetric = 'usd';

    public function getHeading(): string|Htmlable
    {
        return HomeGreeting::greeting(fullName: auth()->user()?->name);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return HomeGreeting::dateLine();
    }

    /** Sin las tarjetas de cuenta e información de Filament. */
    public function getWidgets(): array
    {
        return [];
    }

    /**
     * @return array{executive: DashboardSummary|null, quickLinks: list<QuickLink>}
     */
    protected function getViewData(): array
    {
        return [
            'executive' => $this->executiveSummary(),
            'quickLinks' => $this->quickLinks(),
        ];
    }

    /**
     * C14: el resumen ejecutivo se autoriza solo por Policy (`reports.view`).
     */
    public function showExecutiveBlocks(): bool
    {
        return Gate::allows('viewAny', Report::class);
    }

    /**
     * Resumen ejecutivo, o null cuando el usuario no tiene permiso de reportes: así la vista no
     * recibe ninguna cifra que no deba mostrar.
     *
     * @return DashboardSummary|null
     */
    public function executiveSummary(): ?array
    {
        if (! $this->showExecutiveBlocks()) {
            return null;
        }

        return app(DashboardSummaryQuery::class)->execute();
    }

    /**
     * KPIs del Inicio (docs/design.md §3 KpiCard); el de ventas de hoy va en variante «hero».
     *
     * @param  DashboardSummary|null  $executive
     * @return list<Kpi>
     */
    public function getKpis(?array $executive): array
    {
        if ($executive === null) {
            return [];
        }

        $sales = $executive['sales_today'];
        $margin = $executive['margin_7d'];
        $weight = $executive['kg_today'];
        $inventory = $executive['inventory'];

        $tickets = $sales['tickets'];

        return [
            [
                'label' => 'Ventas de hoy',
                'lines' => [
                    Money::display($sales['usd'], 'USD'),
                    Money::display($sales['ves'], 'VES').' · '.($tickets === 1 ? '1 ticket' : $tickets.' tickets'),
                ],
                'tone' => 'hero',
            ],
            [
                'label' => 'Margen bruto · últimos 7 días',
                'lines' => [
                    $margin['margin_percent'] === null ? '—' : $this->decimalLabel($margin['margin_percent'], 2).' %',
                    Money::display($margin['margin_usd'], 'USD'),
                ],
                'tone' => $margin['incomplete_products'] > 0 ? 'warning' : 'default',
            ],
            [
                'label' => 'Kg vendidos hoy',
                'lines' => [
                    Weight::fromString($weight['kg'])->toDisplayString().' kg',
                    $weight['pieces'] === 1 ? '1 pieza' : $weight['pieces'].' piezas',
                ],
                'tone' => 'default',
            ],
            [
                'label' => 'Inventario valorizado',
                'lines' => [
                    Money::display($inventory['normalized_usd'], 'USD'),
                    $inventory['active_batches'] === 1 ? '1 lote activo' : $inventory['active_batches'].' lotes activos',
                ],
                'tone' => $inventory['normalized'] ? 'default' : 'warning',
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

    /**
     * Setter validado del selector de métrica: un valor desconocido no cambia la métrica activa.
     */
    public function setChartMetric(string $metric): void
    {
        if (! in_array($metric, ['usd', 'ves', 'kg'], true)) {
            return;
        }

        $this->chartMetric = $metric;
    }

    /**
     * Barras de la tendencia de 14 días. El porcentaje se calcula aquí, en el servidor, con BcMath
     * (C5, C9): la vista solo dibuja lo que recibe.
     *
     * @param  DashboardSummary|null  $executive
     * @return list<ChartBar>
     */
    public function chartBars(?array $executive = null): array
    {
        $executive ??= $this->executiveSummary();

        if ($executive === null) {
            return [];
        }

        $metric = $this->chartMetric;
        $zero = new Number('0');
        $max = $zero;

        /** @var array<string, Number> $values */
        $values = [];

        foreach ($executive['series'] as $index => $day) {
            $value = $this->seriesValue($day, $metric);
            $values[(string) $index] = $value;

            if ($value->compare($max) > 0) {
                $max = $value;
            }
        }

        $bars = [];

        foreach ($executive['series'] as $index => $day) {
            $value = $values[(string) $index] ?? $zero;
            $percent = 0;

            if ($max->compare($zero) > 0 && $value->compare($zero) > 0) {
                $percent = (int) (string) DecimalScale::round($value->div($max, 10)->mul(new Number('100')), 0);

                // Una venta mínima nunca desaparece del gráfico.
                if ($percent === 0) {
                    $percent = 1;
                }
            }

            $bars[] = [
                'label' => $day['label'],
                'percent' => $percent,
                'display' => $this->seriesDisplay($day, $metric),
                'muted' => $value->compare($zero) === 0,
            ];
        }

        return $bars;
    }

    /**
     * Reparto del cobrado por método para la barra apilada (docs/design.md §3 StackedBar). El
     * porcentaje se calcula en el servidor sobre el neto equivalente en Bs de cada método y el
     * último tramo absorbe el redondeo, de modo que la barra siempre suma 100 (C5, C9).
     *
     * @param  array{methods: list<PaymentRow>, total_ves: string, total_usd: string}  $payments
     * @return list<PaymentShare>
     */
    public function paymentShares(array $payments): array
    {
        $methods = $payments['methods'];
        $count = count($methods);
        $total = new Number('0');

        foreach ($methods as $method) {
            $total = $total + $this->absoluteValue($method['net_ves']);
        }

        $shares = [];
        $allocated = 0;

        foreach ($methods as $index => $method) {
            $percent = 0;

            if ($total->compare(new Number('0')) > 0) {
                $percent = $index === $count - 1
                    ? max(0, 100 - $allocated)
                    : (int) (string) DecimalScale::round(
                        $this->absoluteValue($method['net_ves'])->div($total, 12)->mul(new Number('100')),
                        0,
                    );
            }

            $allocated += $percent;

            $shares[] = [
                'name' => $method['name'],
                'percent' => $percent,
                'amount' => Money::display($method['net_native'], $method['currency']),
                'equivalent' => Money::display($method['net_usd'], 'USD'),
                'currency' => $method['currency'],
            ];
        }

        return $shares;
    }

    /**
     * Accesos rápidos a lo que cada usuario puede abrir según su Policy (C14): las páginas y
     * recursos existentes, nunca rutas inventadas. El POS va primero y destacado, porque es la
     * acción que la caja usa todo el día.
     *
     * @return list<QuickLink>
     */
    public function quickLinks(): array
    {
        $links = [];

        // El POS abre la lista: es la acción más frecuente de la caja y va destacada en tono de
        // marca (docs/design.md §2.1). Solo la ve quien puede vender (C14).
        if (Gate::allows('create', Sale::class)) {
            $links[] = [
                'label' => 'Abrir POS',
                'description' => 'Cobrar ventas y manejar la caja',
                'url' => '/pos',
                'icon' => 'heroicon-o-calculator',
                'featured' => true,
            ];
        }

        if ($this->showExecutiveBlocks()) {
            $links[] = [
                'label' => 'Reporte de ventas',
                'description' => 'Ventas, devoluciones y cobrado por método',
                'url' => SalesReport::getUrl(),
                'icon' => 'heroicon-o-banknotes',
            ];
            $links[] = [
                'label' => 'Margen por corte',
                'description' => 'Rentabilidad vendida y referencia de catálogo',
                'url' => CutMarginReport::getUrl(),
                'icon' => 'heroicon-o-chart-pie',
            ];
            $links[] = [
                'label' => 'Rendimiento de despiece',
                'description' => 'Real contra plantilla por orden, materia prima y carnicero',
                'url' => ButcheryYieldReport::getUrl(),
                'icon' => 'heroicon-o-scale',
            ];
            $links[] = [
                'label' => 'Inventario valorizado',
                'description' => 'Valor de los lotes vivos, vencimientos y mermas',
                'url' => ValuedInventoryReport::getUrl(),
                'icon' => 'heroicon-o-archive-box',
            ];
        }

        if (Gate::allows('viewAny', Sale::class)) {
            $links[] = [
                'label' => 'Ver ventas',
                'description' => 'Ventas y sesiones de caja',
                'url' => SaleResource::getUrl(),
                'icon' => 'heroicon-o-receipt-percent',
            ];
        }

        if (Gate::allows('receiveAny', Purchase::class)) {
            $pending = Purchase::where('status', 'draft')->count();
            $links[] = [
                'label' => 'Recepciones pendientes',
                'description' => $pending === 0
                    ? 'No hay compras pendientes de pesar'
                    : ($pending === 1 ? '1 compra lista para pesar' : "{$pending} compras listas para pesar"),
                'url' => '/purchasing/receipts',
                'icon' => 'heroicon-o-truck',
                'badge' => $pending > 0 ? (string) $pending : null,
            ];
        }

        if (Gate::allows('viewAny', Purchase::class)) {
            $links[] = [
                'label' => 'Ver compras',
                'description' => 'Compras y recepciones',
                'url' => PurchaseResource::getUrl(),
                'icon' => 'heroicon-o-truck',
            ];
        }

        if (Gate::allows('viewAny', ButcheryOrder::class)) {
            $links[] = [
                'label' => 'Ver despieces',
                'description' => 'Órdenes y plantillas de despiece',
                'url' => ButcheryOrderResource::getUrl(),
                'icon' => 'heroicon-o-scissors',
            ];
        }

        if (Gate::allows('viewAny', Batch::class)) {
            $links[] = [
                'label' => 'Ver inventario',
                'description' => 'Lotes, kardex y mermas',
                'url' => Inventory::getUrl(),
                'icon' => 'heroicon-o-cube',
            ];
        }

        if (Gate::allows('viewAny', Customer::class)) {
            $links[] = [
                'label' => 'Ver clientes',
                'description' => 'Fichas y saldos de clientes',
                'url' => CustomerResource::getUrl(),
                'icon' => 'heroicon-o-users',
            ];
        }

        if (Gate::allows('viewAny', CustomerPayment::class)) {
            $links[] = [
                'label' => 'Ver cuentas por cobrar',
                'description' => 'Saldos pendientes por antigüedad',
                'url' => ReceivablesAgingReport::getUrl(),
                'icon' => 'heroicon-o-clock',
            ];
        }

        if (Gate::allows('viewAny', Product::class)) {
            $links[] = [
                'label' => 'Ver catálogo',
                'description' => 'Productos y precios de lista',
                'url' => ProductResource::getUrl(),
                'icon' => 'heroicon-o-tag',
            ];
        }

        return $links;
    }

    /**
     * Valor de un día de la serie según la métrica activa.
     *
     * @param  SeriesDay  $day
     */
    private function seriesValue(array $day, string $metric): Number
    {
        return match ($metric) {
            'ves' => DecimalScale::parse($day['ves']),
            'kg' => DecimalScale::parse($day['kg']),
            default => DecimalScale::parse($day['usd']),
        };
    }

    /**
     * Texto accesible del valor de una barra (tooltip del gráfico).
     *
     * @param  SeriesDay  $day
     */
    private function seriesDisplay(array $day, string $metric): string
    {
        return match ($metric) {
            'ves' => Money::display($day['ves'], 'VES'),
            'kg' => Weight::fromString($day['kg'])->toDisplayString().' kg',
            default => Money::display($day['usd'], 'USD'),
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
     * Valor absoluto exacto de un decimal (C9, sin flotantes).
     */
    private function absoluteValue(string $value): Number
    {
        $number = DecimalScale::parse($value);

        return $number->compare(new Number('0')) < 0 ? new Number('0') - $number : $number;
    }
}
