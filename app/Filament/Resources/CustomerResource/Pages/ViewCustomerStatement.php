<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Domain\Sales\Actions\VoidCustomerPaymentAction;
use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Filament\Pages\ReceivablesAgingReport;
use App\Filament\Resources\CustomerResource;
use App\Filament\Support\CustomerPaymentModal;
use App\Support\DisplayTimezone;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-30 a BR-35 / C14 / C15: estado de cuenta por cliente en oficina (Filament),
 * con registro de abonos multimoneda y anulación auditada.
 */
class ViewCustomerStatement extends Page
{
    use InteractsWithRecord;

    protected static string $resource = CustomerResource::class;

    protected string $view = 'filament.sales.customer-statement';

    protected static ?string $title = 'Estado de cuenta';

    public static function authorizeResourceAccess(): void
    {
        Gate::authorize('viewAny', CustomerPayment::class);
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getHeading(): string|Htmlable
    {
        return 'Estado de cuenta · '.$this->customer()->name;
    }

    public function getSubheading(): string|Htmlable|null
    {
        $customer = $this->customer();
        $term = $customer->credit_authorized
            ? "Plazo: {$customer->credit_term_days} días"
            : 'Sin crédito autorizado';

        return "{$customer->document_id} · {$term}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('registerPayment')
                ->label('Registrar abono')
                ->icon('heroicon-o-banknotes')
                ->color('primary')
                ->visible(fn (): bool => Gate::allows('create', CustomerPayment::class)
                    && Money::fromString($this->statement()['balance_usd'])->compareTo(Money::zero()) > 0)
                ->modalHeading(fn (): string => 'Registrar abono · '.$this->customer()->name)
                ->modalSubmitActionLabel('Confirmar abono')
                ->modalWidth('lg')
                ->schema(fn (): array => CustomerPaymentModal::schema($this->customer()->id))
                ->action(function (array $data, Action $action): void {
                    Gate::authorize('create', CustomerPayment::class);

                    if (! CustomerPaymentModal::submit($this->customer()->id, $data)) {
                        $action->halt();
                    }
                }),
            Action::make('agingReport')
                ->label('Cuentas por cobrar')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => ReceivablesAgingReport::getUrl()),
            Action::make('editCustomer')
                ->label('Editar cliente')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->outlined()
                ->visible(fn (): bool => CustomerResource::canEdit($this->customer()))
                ->url(fn (): string => CustomerResource::getUrl('edit', ['record' => $this->customer()])),
        ];
    }

    public function voidPaymentAction(): Action
    {
        return Action::make('voidPayment')
            ->label('Anular abono')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Anular abono registrado')
            ->modalDescription('La anulación libera el monto aplicado y reabre el saldo pendiente de las ventas correspondientes.')
            ->schema([
                Textarea::make('reason')
                    ->label('Motivo de anulación')
                    ->required()
                    ->rule('regex:/\S/')
                    ->maxLength(500),
            ])
            ->action(function (array $data, array $arguments): void {
                $paymentId = (int) ($arguments['paymentId'] ?? 0);
                $payment = CustomerPayment::query()
                    ->where('customer_id', $this->customer()->id)
                    ->findOrFail($paymentId);

                Gate::authorize('void', $payment);

                try {
                    app(VoidCustomerPaymentAction::class)->execute(
                        payment: $payment,
                        userId: (int) Auth::id(),
                        reason: trim((string) ($data['reason'] ?? '')),
                    );
                } catch (InvalidArgumentException|RuntimeException $e) {
                    Notification::make()
                        ->title('No se pudo anular el abono')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title("Abono {$payment->code} anulado")
                    ->success()
                    ->send();
            });
    }

    /**
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(): array
    {
        $customer = $this->customer();
        $statement = $this->statement();

        $limitLine = ! $customer->credit_authorized
            ? 'Sin crédito'
            : ($customer->credit_limit_usd !== null
                ? Money::display((string) $customer->credit_limit_usd, 'USD')
                : 'Sin límite');

        $availableLine = ! $customer->credit_authorized
            ? '—'
            : ($statement['available_usd'] !== null
                ? Money::display($statement['available_usd'], 'USD')
                : 'Sin límite');

        $hasOverdue = Money::fromString($statement['overdue_usd'])->compareTo(Money::zero()) > 0;

        return [
            [
                'label' => 'Saldo pendiente',
                'lines' => [Money::display($statement['balance_usd'], 'USD')],
                'tone' => 'default',
            ],
            [
                'label' => 'Límite de crédito',
                'lines' => [$limitLine],
                'tone' => 'default',
            ],
            [
                'label' => 'Crédito disponible',
                'lines' => [$availableLine],
                'tone' => 'default',
            ],
            [
                'label' => 'Monto vencido',
                'lines' => [Money::display($statement['overdue_usd'], 'USD')],
                'tone' => $hasOverdue ? 'warning' : 'default',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function statement(): array
    {
        return app(CustomerReceivablesQuery::class)->statementForCustomer($this->customer()->id);
    }

    public function canVoidPayment(CustomerPayment $payment): bool
    {
        return $payment->status === CustomerPaymentStatus::Confirmed
            && Gate::allows('void', $payment);
    }

    public function formatCaracas(\DateTimeInterface $at): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone(DisplayTimezone::CARACAS);

        return $local->format('d/m/Y g:i').' '.($local->format('A') === 'AM' ? 'a. m.' : 'p. m.');
    }

    public function formatRate(string $rate): string
    {
        return EsVeNumberFormatter::format($rate, 2);
    }

    public function customer(): Customer
    {
        /** @var Customer $record */
        $record = $this->getRecord();

        return $record;
    }
}
