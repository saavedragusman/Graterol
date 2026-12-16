<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Reports\Actions\ExportReportToCsvAction;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Reports\Data\ReportPeriod;
use App\Domain\Reports\Report;
use App\Support\DisplayTimezone;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Base de los reportes de oficina de M6 (C14, C13, DEC-04): resuelve el período
 * elegido en America/Caracas, expone el rango en UTC y entrega la exportación
 * CSV. Cada reporte define su vista, sus datos y su exportación.
 */
abstract class ReportPage extends Page
{
    protected static string|UnitEnum|null $navigationGroup = 'Reportes';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    public string $period = 'this-month';

    public ?string $customFrom = null;

    public ?string $customTo = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Report::class);
    }

    public function mount(): void
    {
        $today = CarbonImmutable::now()->setTimezone(DisplayTimezone::CARACAS)->format('Y-m-d');

        $this->customFrom ??= $today;
        $this->customTo ??= $today;
    }

    public function setPeriod(string $period): void
    {
        if (ReportPeriod::tryFrom($period) === null) {
            return;
        }

        $this->period = $period;
    }

    public function selectedPeriod(): ReportPeriod
    {
        return ReportPeriod::tryFrom($this->period) ?? ReportPeriod::ThisMonth;
    }

    /**
     * Rango resuelto del reporte. Un rango personalizado incompleto o inválido
     * no rompe la pantalla: se cae al mes en curso.
     */
    public function dateRange(): DateRange
    {
        $period = $this->selectedPeriod();

        if ($period === ReportPeriod::Custom) {
            try {
                return DateRange::forPeriod($period, customFrom: $this->customFrom, customTo: $this->customTo);
            } catch (InvalidArgumentException) {
                return DateRange::forPeriod(ReportPeriod::ThisMonth);
            }
        }

        return DateRange::forPeriod($period);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function periodOptions(): array
    {
        return array_map(
            fn (ReportPeriod $period): array => ['value' => $period->value, 'label' => $period->label()],
            ReportPeriod::presets(),
        );
    }

    public function exportCsvAction(): Action
    {
        return Action::make('exportCsv')
            ->label('Exportar CSV')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(fn (): StreamedResponse => $this->downloadCsv());
    }

    public function downloadCsv(): StreamedResponse
    {
        $data = $this->exportData();
        $csv = app(ExportReportToCsvAction::class)->execute($data['headers'], $data['rows']);

        return response()->streamDownload(
            function () use ($csv): void {
                echo $csv;
            },
            ExportReportToCsvAction::filename($this->exportPrefix(), $this->dateRange()),
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    abstract protected function exportData(): array;

    /** Prefijo del archivo exportado («ventas», «margen-por-corte», …). */
    abstract protected function exportPrefix(): string;

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [$this->exportCsvAction()];
    }
}
