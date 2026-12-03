<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProductResource\Pages;

use App\Domain\Catalog\Actions\ExportProductsToCsvAction;
use App\Domain\Catalog\Actions\ImportProductsFromCsvAction;
use App\Domain\Catalog\Exceptions\CsvImportValidationException;
use App\Domain\Catalog\Models\Product;
use App\Filament\Resources\ProductResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadCsvTemplate')
                ->label('Plantilla CSV')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('viewAny', Product::class) ?? false)
                ->action(function (): StreamedResponse {
                    abort_unless(auth()->user()?->can('viewAny', Product::class), 403);

                    $csv = app(ExportProductsToCsvAction::class)->emptyTemplate();

                    return response()->streamDownload(
                        static function () use ($csv): void {
                            echo $csv;
                        },
                        'productos-plantilla.csv',
                        ['Content-Type' => 'text/csv; charset=UTF-8'],
                    );
                }),
            Action::make('exportCsv')
                ->label('Exportar CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('viewAny', Product::class) ?? false)
                ->action(function (): StreamedResponse {
                    abort_unless(auth()->user()?->can('viewAny', Product::class), 403);

                    $csv = app(ExportProductsToCsvAction::class)->execute();
                    $filename = 'productos-'.now()->format('Y-m-d').'.csv';

                    return response()->streamDownload(
                        static function () use ($csv): void {
                            echo $csv;
                        },
                        $filename,
                        ['Content-Type' => 'text/csv; charset=UTF-8'],
                    );
                }),
            Action::make('importCsv')
                ->label('Importar CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('create', Product::class) ?? false)
                ->modalHeading('Importar productos desde CSV')
                ->modalDescription('Columnas: id, name, plu_code, product_type, unit, product_category, price_currency, detail_price, wholesale_price. Si alguna fila tiene error, no se aplicará ningún cambio.')
                ->modalSubmitActionLabel('Importar')
                ->schema([
                    FileUpload::make('csv_file')
                        ->label('Archivo CSV')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                        ->storeFiles(false)
                        ->required(),
                    Checkbox::make('update_existing')
                        ->label('Actualizar existentes')
                        ->helperText('Permite actualizar solo nombre y precios de productos encontrados por ID o PLU. Las filas sin ID ni PLU crean productos nuevos; un ID inexistente bloquea toda la carga.')
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    abort_unless(auth()->user()?->can('create', Product::class), 403);

                    $file = $data['csv_file'] ?? null;
                    if (! $file instanceof TemporaryUploadedFile) {
                        Notification::make()
                            ->title('No se pudo leer el archivo CSV')
                            ->danger()
                            ->send();

                        return;
                    }

                    $content = $file->get();
                    if (! is_string($content)) {
                        Notification::make()
                            ->title('No se pudo leer el contenido del archivo CSV')
                            ->danger()
                            ->send();

                        return;
                    }

                    $updateExisting = (bool) ($data['update_existing'] ?? false);

                    try {
                        $result = app(ImportProductsFromCsvAction::class)->execute($content, $updateExisting);
                    } catch (CsvImportValidationException $e) {
                        $preview = array_slice($e->errors, 0, 10);
                        $remaining = count($e->errors) - count($preview);
                        $body = implode("\n", $preview);
                        if ($remaining > 0) {
                            $body .= "\n… y {$remaining} error(es) más.";
                        }

                        Notification::make()
                            ->title('No se importó ningún producto')
                            ->body($body)
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    $title = match (true) {
                        $result->created > 0 && $result->updated > 0 => "Importación completada: {$result->created} creados, {$result->updated} actualizados",
                        $result->updated > 0 => $result->updated === 1 ? 'Se actualizó 1 producto' : "Se actualizaron {$result->updated} productos",
                        default => $result->created === 1 ? 'Se importó 1 producto' : "Se importaron {$result->created} productos",
                    };

                    Notification::make()
                        ->title($title)
                        ->success()
                        ->send();
                }),
            CreateAction::make(),
        ];
    }
}
