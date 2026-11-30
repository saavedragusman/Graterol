<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Filament\Resources\CustomerResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    /**
     * C3 / BR-23: delega validación de cédula/RIF y actualización en UpsertCustomerAction.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Customer $record */
        $rawType = $data['type'] ?? $record->type->value;
        $type = $rawType instanceof CustomerType ? $rawType->value : (string) $rawType;

        try {
            return app(UpsertCustomerAction::class)->execute(
                data: [
                    'type' => $type,
                    'document_id' => (string) ($data['document_id'] ?? ''),
                    'name' => (string) ($data['name'] ?? ''),
                    'phone' => isset($data['phone']) ? (string) $data['phone'] : null,
                    'address' => isset($data['address']) ? (string) $data['address'] : null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ],
                existing: $record,
            );
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->title('No se pudo actualizar el cliente')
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
