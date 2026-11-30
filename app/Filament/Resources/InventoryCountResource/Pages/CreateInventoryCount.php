<?php

declare(strict_types=1);

namespace App\Filament\Resources\InventoryCountResource\Pages;

use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Filament\Resources\InventoryCountResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

class CreateInventoryCount extends CreateRecord
{
    protected static string $resource = InventoryCountResource::class;

    protected static ?string $title = 'Abrir conteo físico';

    /**
     * C3/BR-16: la regla vive en OpenInventoryCountAction; aquí solo se orquesta.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(OpenInventoryCountAction::class)->execute(
                batchIds: array_map('intval', (array) ($data['batch_ids'] ?? [])),
                userId: (int) auth()->id(),
                notes: isset($data['notes']) ? (string) $data['notes'] : null,
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            Notification::make()->title('No se pudo abrir el conteo')->body($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
