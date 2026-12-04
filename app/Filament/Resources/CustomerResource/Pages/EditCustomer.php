<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Filament\Resources\CustomerResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('statement')
                ->label('Estado de cuenta')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->url(fn (): string => CustomerResource::getUrl('statement', ['record' => $this->getRecord()]))
                ->visible(fn (): bool => Gate::allows('viewAny', CustomerPayment::class)),
        ];
    }

    /**
     * C3 / BR-23 / BR-29 / C15: delega validación y auditoría de crédito en UpsertCustomerAction.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Customer $record */
        $rawType = $data['type'] ?? $record->type->value;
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
                existing: $record,
                actorUserId: (int) Auth::id(),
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
