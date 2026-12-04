<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Filament\Resources\CustomerResource;
use App\Filament\Support\CustomerPaymentModal;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * BR-35 / C14 / C13: reporte de cuentas por cobrar agrupado por antigüedad:
 * al día, 1–15, 16–30 y más de 30 días vencidos (evaluado en America/Caracas).
 */
class ReceivablesAgingReport extends Page
{
    protected string $view = 'filament.pages.receivables-aging';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?string $navigationLabel = 'Cuentas por cobrar';

    protected static ?string $title = 'Cuentas por cobrar';

    protected static ?string $slug = 'cuentas-por-cobrar';

    public bool $onlyOverdue = false;

    public string $search = '';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', CustomerPayment::class);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Saldos pendientes agrupados por vencimiento (sin intereses ni recargos por mora)';
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return app(CustomerReceivablesQuery::class)->agingReport(
            onlyOverdue: $this->onlyOverdue,
            search: $this->search,
        );
    }

    /**
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(): array
    {
        $totals = $this->report()['totals'];
        $hasOverdue = Money::fromString($totals['overdue_usd'])->compareTo(Money::zero()) > 0;

        return [
            [
                'label' => 'Total por cobrar',
                'lines' => [Money::display($totals['total_usd'], 'USD')],
                'tone' => 'default',
            ],
            [
                'label' => 'Al día',
                'lines' => [Money::display($totals['current_usd'], 'USD')],
                'tone' => 'default',
            ],
            [
                'label' => 'Saldo vencido',
                'lines' => [Money::display($totals['overdue_usd'], 'USD')],
                'tone' => $hasOverdue ? 'warning' : 'default',
            ],
            [
                'label' => 'Clientes con saldo',
                'lines' => [(string) $totals['customers_count']],
                'tone' => 'default',
            ],
        ];
    }

    public function registerPaymentAction(): Action
    {
        return Action::make('registerPayment')
            ->label('Registrar abono')
            ->icon('heroicon-o-banknotes')
            ->color('primary')
            ->modalHeading(function (array $arguments): string {
                $customer = Customer::query()->find((int) ($arguments['customerId'] ?? 0));

                return $customer !== null
                    ? "Registrar abono · {$customer->name}"
                    : 'Registrar abono';
            })
            ->modalSubmitActionLabel('Confirmar abono')
            ->modalWidth('lg')
            ->schema(fn (array $arguments): array => CustomerPaymentModal::schema((int) ($arguments['customerId'] ?? 0)))
            ->action(function (array $data, array $arguments, Action $action): void {
                Gate::authorize('create', CustomerPayment::class);

                $customerId = (int) ($arguments['customerId'] ?? 0);

                if (! CustomerPaymentModal::submit($customerId, $data)) {
                    $action->halt();
                }
            });
    }

    public function statementUrl(int $customerId): string
    {
        return CustomerResource::getUrl('statement', ['record' => $customerId]);
    }

    public function canCollect(): bool
    {
        return Gate::allows('create', CustomerPayment::class);
    }
}
