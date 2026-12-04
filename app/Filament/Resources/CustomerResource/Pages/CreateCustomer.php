<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Filament\Resources\CustomerResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    /**
     * C3 / BR-23 / BR-29: delega validación y persistencia en UpsertCustomerAction.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $rawType = $data['type'] ?? '';
        $type = $rawType instanceof CustomerType ? $rawType->value : (string) $rawType;

        $payload = [
            'type' => $type,
            'document_id' => (string) ($data['document_id'] ?? ''),
            'name' => (string) ($data['name'] ?? ''),
            'phone' => isset($data['phone']) ? (string) $data['phone'] : null,
            'address' => isset($data['address']) ? (string) $data['address'] : null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if (CustomerResource::canManageCredit()) {
            $rawLimit = $data['credit_limit_usd'] ?? null;
            $payload['credit_authorized'] = (bool) ($data['credit_authorized'] ?? false);
            $payload['credit_limit_usd'] = $rawLimit !== null && trim((string) $rawLimit) !== ''
                ? str_replace(',', '.', trim((string) $rawLimit))
                : null;
            $payload['credit_term_days'] = (int) ($data['credit_term_days'] ?? 0);
        }

        try {
            return app(UpsertCustomerAction::class)->execute(
                data: $payload,
                existing: null,
                actorUserId: (int) Auth::id(),
            );
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->title('No se pudo registrar el cliente')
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
