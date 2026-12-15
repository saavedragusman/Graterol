<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProductResource\Pages;

use App\Domain\Catalog\Actions\DeleteProductAction;
use App\Domain\Catalog\Actions\UpdateProductAction;
use App\Domain\Catalog\Guards\ProductHistory;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Settings\CompanySettings;
use App\Filament\Resources\ProductResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Volver')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(fn (): string => ProductResource::getUrl('index')),
            DeleteAction::make()
                ->disabled(fn (Product $record): bool => app(ProductHistory::class)->exists($record))
                ->tooltip(fn (Product $record): ?string => app(ProductHistory::class)->exists($record)
                    ? 'Tiene historial: solo se puede desactivar.'
                    : null)
                ->using(function (Product $record): bool {
                    try {
                        app(DeleteProductAction::class)->execute($record);
                    } catch (RuntimeException $e) {
                        Notification::make()->title('No se pudo eliminar el producto')->body($e->getMessage())->danger()->send();

                        throw new Halt;
                    }

                    return true;
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Product $product */
        $product = $this->getRecord();
        $detail = $product->priceFor(PriceList::Detail->value);
        $wholesale = $product->priceFor(PriceList::Wholesale->value);

        $data['detail_price'] = $detail?->amount;
        $data['wholesale_price'] = $wholesale?->amount;
        $data['price_currency'] = $detail->currency ?? $wholesale->currency ?? app(CompanySettings::class)->defaultCurrency();

        return $data;
    }

    /**
     * Solo se editan nombre, estado y precios; tipo, unidad y categoría quedan fijos (BR-05).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Product $record */
        return (new UpdateProductAction)->execute(
            $record,
            (string) $data['name'],
            (bool) ($data['active'] ?? $record->active),
            $data['detail_price'] ?? null,
            $data['wholesale_price'] ?? null,
            filled($data['price_currency'] ?? null) ? (string) $data['price_currency'] : null,
            filled($data['plu_code'] ?? null) ? (string) $data['plu_code'] : null,
            array_key_exists('plu_code', $data),
            filled($data['image_path'] ?? null) ? (string) $data['image_path'] : null,
            array_key_exists('image_path', $data),
            is_int(auth()->id()) ? auth()->id() : null,
        );
    }
}
