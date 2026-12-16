<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessionResource\Pages;

use App\Domain\Sales\Actions\CloseCashSessionAction;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Filament\Resources\CashSessionResource;
use App\Support\ValueObjects\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;

class ViewCashSession extends ViewRecord
{
    protected static string $resource = CashSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // BR-21 / C12 / C15 / DEC-08: cerrar sesión abierta (propia con pos.close-own o ajena con pos.close-any).
            Action::make('closeSession')
                ->label('Cerrar caja')
                ->icon('heroicon-o-lock-closed')
                ->color('primary')
                ->visible(fn (): bool => $this->session()->isOpen()
                    && Gate::allows('close', $this->session()))
                ->modalHeading(fn (): string => 'Cerrar sesión de caja #'.$this->session()->id)
                ->modalDescription('Ingresa el monto físico contado por cada método de pago. El esperado incluye fondo inicial más pagos recibidos menos vueltos entregados.')
                ->schema(fn (): array => $this->closeFormSchema())
                ->action(function (array $data): void {
                    $session = $this->session();

                    Gate::authorize('close', $session);

                    /** @var array<int, string> $countedAmounts */
                    $countedAmounts = [];
                    foreach ($data as $key => $rawValue) {
                        if (! is_string($key) || ! str_starts_with($key, 'counted_')) {
                            continue;
                        }

                        $methodId = (int) substr($key, strlen('counted_'));
                        $normalized = str_replace(',', '.', trim((string) $rawValue));
                        $countedAmounts[$methodId] = $normalized === '' ? '0.00' : $normalized;
                    }

                    try {
                        app(CloseCashSessionAction::class)->execute(
                            cashSession: $session,
                            closedByUserId: (int) Auth::id(),
                            countedAmounts: $countedAmounts,
                            notes: isset($data['notes']) ? (string) $data['notes'] : null,
                        );
                    } catch (InvalidArgumentException|RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo cerrar la sesión de caja')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $session->unsetRelation('counts');
                    $session->unsetRelation('closedByUser');
                    $session->refresh();
                    $this->refreshFormData(['status', 'closed_at', 'notes']);

                    Notification::make()
                        ->title('Sesión de caja cerrada')
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Genera un campo de monto contado por cada método con su esperado calculado.
     *
     * @return list<Component>
     */
    private function closeFormSchema(): array
    {
        $rows = app(CashSessionExpectedCalculator::class)->calculate($this->session());
        $fields = [];

        foreach ($rows as $row) {
            $methodId = $row['payment_method_id'];
            $expectedDisplay = Money::display($row['expected_amount'], $row['currency']);
            // BR-19/BR-21: si el vuelto en otra moneda dejó esperado negativo, prellenamos 0.00 (como el POS).
            $defaultCounted = Money::fromString($row['expected_amount'])->isNegative()
                ? '0.00'
                : $row['expected_amount'];

            $fields[] = TextInput::make("counted_{$methodId}")
                ->label("{$row['name']} ({$row['currency']})")
                ->helperText("Esperado: {$expectedDisplay}")
                ->default($defaultCounted)
                ->required()
                ->rule('regex:/^\d+(?:[.,]\d{1,2})?\z/');
        }

        $fields[] = Textarea::make('notes')
            ->label('Observaciones del cierre')
            ->rows(2)
            ->maxLength(500);

        return $fields;
    }

    private function session(): CashSession
    {
        /** @var CashSession $record */
        $record = $this->getRecord();

        return $record;
    }
}
