<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Sales\Actions\RegisterCustomerPaymentAction;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Support\DisplayTimezone;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

/**
 * Formulario y ejecución compartidos para registrar abonos desde oficina (Filament).
 * Evita duplicar la lógica del modal entre el estado de cuenta y el reporte de antigüedad.
 */
final class CustomerPaymentModal
{
    /**
     * @return list<Component>
     */
    public static function schema(int $customerId): array
    {
        return [
            Select::make('payment_method_id')
                ->label('Método de pago')
                ->options(fn (): array => PaymentMethod::active()
                    ->get()
                    ->mapWithKeys(fn (PaymentMethod $method): array => [
                        $method->id => "{$method->name} ({$method->currency})",
                    ])
                    ->all())
                ->required()
                ->live()
                ->searchable(),
            TextInput::make('amount')
                ->label(function (Get $get): string {
                    $method = self::resolveMethod($get('payment_method_id'));

                    return $method !== null ? "Monto ({$method->currency})" : 'Monto';
                })
                ->required()
                ->inputMode('decimal')
                ->placeholder('0,00')
                ->live(onBlur: true)
                ->helperText(fn (Get $get): string => self::conversionHelper($get('payment_method_id'), $get('amount')))
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $normalized = self::normalizeAmountInput((string) $value);
                    if (preg_match('/^\d+(?:\.\d{1,2})?\z/', $normalized) !== 1) {
                        $fail('Escriba el monto con coma o punto y hasta 2 decimales.');

                        return;
                    }

                    if (Money::fromString($normalized)->compareTo(Money::zero()) <= 0) {
                        $fail('El monto del abono debe ser mayor a cero.');
                    }
                }),
            TextInput::make('reference')
                ->label('Referencia')
                ->maxLength(60)
                ->required(fn (Get $get): bool => self::resolveMethod($get('payment_method_id'))->requires_reference ?? false)
                ->placeholder('Número de confirmación o lote'),
            Select::make('target_sale_id')
                ->label('Aplicar a')
                ->placeholder('Automático (venta más antigua primero)')
                ->options(fn (): array => self::openSaleOptions($customerId)),
            DateTimePicker::make('paid_at')
                ->label('Fecha y hora del abono')
                ->default(fn (): CarbonImmutable => CarbonImmutable::now(DisplayTimezone::CARACAS))
                ->timezone(DisplayTimezone::CARACAS)
                ->required(),
            Textarea::make('notes')
                ->label('Observaciones')
                ->rows(2)
                ->maxLength(500),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function submit(int $customerId, array $data): bool
    {
        try {
            // C13: el DateTimePicker de Filament ya convirtió la hora de Caracas al instante en
            // la zona de la app (UTC). Aquí solo se hace explícito ese instante para que la Action
            // no lo reinterprete como hora de pared de Caracas: una sola conversión, en el picker.
            $paidAtRaw = $data['paid_at'] ?? null;
            $paidAt = match (true) {
                $paidAtRaw instanceof \DateTimeInterface => CarbonImmutable::instance($paidAtRaw),
                is_string($paidAtRaw) && trim($paidAtRaw) !== '' => CarbonImmutable::parse(trim($paidAtRaw), (string) config('app.timezone')),
                default => null,
            };

            $payment = app(RegisterCustomerPaymentAction::class)->execute([
                'customer_id' => $customerId,
                'payment_method_id' => (int) ($data['payment_method_id'] ?? 0),
                'amount' => self::normalizeAmountInput((string) ($data['amount'] ?? '0')),
                'reference' => isset($data['reference']) ? (string) $data['reference'] : null,
                'target_sale_id' => isset($data['target_sale_id']) && $data['target_sale_id'] !== ''
                    ? (int) $data['target_sale_id']
                    : null,
                'paid_at' => $paidAt,
                'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
            ], (int) Auth::id());
        } catch (InvalidArgumentException|RuntimeException $e) {
            Notification::make()
                ->title('No se pudo registrar el abono')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title("Abono {$payment->code} registrado")
            ->body('Aplicado '.Money::display((string) $payment->amount_usd, 'USD').' al saldo del cliente.')
            ->success()
            ->send();

        return true;
    }

    public static function normalizeAmountInput(string $raw): string
    {
        return str_replace(',', '.', trim($raw));
    }

    /**
     * @return array<int, string>
     */
    private static function openSaleOptions(int $customerId): array
    {
        return app(CustomerReceivablesQuery::class)
            ->openCreditSalesForCustomer($customerId)
            ->mapWithKeys(function (array $row): array {
                $pending = Money::display($row['pending_usd'], 'USD');
                $due = $row['due_at'] !== null ? ' · vence '.$row['due_at']->format('d/m/Y') : '';
                $overdue = $row['is_overdue'] ? " · vencida {$row['days_overdue']} d" : '';

                return [(int) $row['sale_id'] => "{$row['code']} · pendiente {$pending}{$due}{$overdue}"];
            })
            ->all();
    }

    private static function resolveMethod(mixed $methodId): ?PaymentMethod
    {
        if (blank($methodId)) {
            return null;
        }

        return PaymentMethod::query()->find((int) $methodId);
    }

    private static function conversionHelper(mixed $methodId, mixed $rawAmount): string
    {
        $method = self::resolveMethod($methodId);
        $rate = ExchangeRate::current();

        if ($rate === null) {
            return 'No hay tasa BCV registrada.';
        }

        $rateLabel = EsVeNumberFormatter::format((string) $rate->rate, 2);

        if ($method === null) {
            return "Tasa BCV vigente: Bs {$rateLabel}.";
        }

        $normalized = self::normalizeAmountInput((string) ($rawAmount ?? ''));
        if (preg_match('/^\d+(?:\.\d{1,2})?\z/', $normalized) !== 1) {
            return "Tasa BCV vigente: Bs {$rateLabel}.";
        }

        $amount = Money::fromString($normalized);
        if ($amount->compareTo(Money::zero()) <= 0) {
            return "Tasa BCV vigente: Bs {$rateLabel}.";
        }

        if ($method->currency === 'VES') {
            $usd = Money::rounded($amount->div((string) $rate->rate, 10));

            return "Equivale a {$usd->toDisplayString()} USD (tasa Bs {$rateLabel}).";
        }

        $ves = Money::rounded($amount->mul((string) $rate->rate));

        return "Equivale a Bs {$ves->toDisplayString()} (tasa Bs {$rateLabel}).";
    }
}
