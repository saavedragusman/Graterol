<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentMethodResource\Pages;

use App\Domain\Settings\Actions\SavePaymentMethodAction;
use App\Domain\Settings\Models\PaymentMethod;
use App\Filament\Resources\PaymentMethodResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class EditPaymentMethod extends EditRecord
{
    protected static string $resource = PaymentMethodResource::class;

    /**
     * C3/C15: delega la actualización y auditoría en SavePaymentMethodAction.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var PaymentMethod $record */
        $authId = Auth::id();

        try {
            return app(SavePaymentMethodAction::class)->execute(
                data: [
                    'name' => (string) ($data['name'] ?? ''),
                    'code' => isset($data['code']) ? (string) $data['code'] : $record->code,
                    'currency' => (string) ($data['currency'] ?? ''),
                    'is_cash' => (bool) ($data['is_cash'] ?? false),
                    'requires_reference' => (bool) ($data['requires_reference'] ?? false),
                    'applies_igtf' => (bool) ($data['applies_igtf'] ?? false),
                    'icon' => $record->icon,
                    'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ],
                existing: $record,
                userId: is_int($authId) ? $authId : null,
            );
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->title('No se pudo actualizar el método de pago')
                ->body($e->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
