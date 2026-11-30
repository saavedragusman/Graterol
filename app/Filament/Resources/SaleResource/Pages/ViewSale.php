<?php

declare(strict_types=1);

namespace App\Filament\Resources\SaleResource\Pages;

use App\Domain\Catalog\Unit;
use App\Domain\Fiscal\Actions\RegisterManualInvoiceAction;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Actions\VoidSaleAction;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleReturnLine;
use App\Filament\Resources\SaleResource;
use App\Support\Formatting\EsVeNumberFormatter;
use BcMath\Number;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;

class ViewSale extends ViewRecord
{
    protected static string $resource = SaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // BR-25 (DEC-07 A): adjuntar factura de talonario manual sin editar la venta (C12).
            Action::make('registerManualInvoice')
                ->label('Registrar factura manual')
                ->icon('heroicon-o-document-text')
                ->color('primary')
                ->visible(fn (): bool => $this->canRegisterManualInvoice())
                ->modalHeading('Registrar factura de talonario manual')
                ->modalDescription('Registra el número de factura y número de control del talonario manual sin alterar los montos de la venta confirmada.')
                ->schema([
                    TextInput::make('invoice_number')
                        ->label('N.º de factura')
                        ->required()
                        ->maxLength(40),
                    TextInput::make('control_number')
                        ->label('N.º de control')
                        ->required()
                        ->maxLength(40),
                ])
                ->action(function (array $data): void {
                    Gate::authorize('create', FiscalDocument::class);

                    $sale = $this->sale();

                    try {
                        $document = app(RegisterManualInvoiceAction::class)->execute(
                            sale: $sale,
                            invoiceNumber: trim((string) $data['invoice_number']),
                            controlNumber: trim((string) $data['control_number']),
                            userId: (int) Auth::id(),
                        );
                    } catch (InvalidArgumentException|RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo registrar la factura manual')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $sale->unsetRelation('fiscalDocument');
                    $sale->refresh();

                    if ($document->is_duplicate_number) {
                        Notification::make()
                            ->title('Factura manual registrada con alerta')
                            ->body("El n.º de factura {$document->invoice_number} ya fue usado previamente.")
                            ->warning()
                            ->send();
                    } elseif ($document->is_contingency) {
                        Notification::make()
                            ->title('Factura registrada como formato de contingencia')
                            ->body('Posterior al 18-abr-2027 solo aplican formatos de contingencia (BR-25).')
                            ->warning()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Factura manual registrada')
                            ->success()
                            ->send();
                    }
                }),

            // BR-03 / DEC-09 (A) / C15: devolución parcial o total (permiso sales.return).
            Action::make('returnSale')
                ->label('Registrar devolución')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn (): bool => $this->sale()->status === SaleStatus::Confirmed
                    && Gate::allows('return', $this->sale())
                    && $this->returnableLineOptions() !== [])
                ->modalHeading('Registrar devolución de venta')
                ->schema(fn (): array => [
                    Repeater::make('lines')
                        ->label('Productos a devolver')
                        ->schema([
                            Select::make('sale_line_id')
                                ->label('Línea de venta')
                                ->options($this->returnableLineOptions())
                                ->required()
                                ->columnSpan(2),
                            TextInput::make('quantity')
                                ->label('Cantidad')
                                ->required()
                                ->rule('regex:/^\d+(?:[.,]\d{1,3})?\z/')
                                ->placeholder('1.000'),
                            Toggle::make('restock')
                                ->label('Reingresar al lote original')
                                ->default(true)
                                ->columnSpanFull(),
                        ])
                        ->columns(3)
                        ->minItems(1)
                        ->required(),
                    Textarea::make('reason')
                        ->label('Motivo de la devolución')
                        ->required()
                        ->rule('regex:/\S/')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $sale = $this->sale();

                    Gate::authorize('return', $sale);

                    $linesPayload = [];
                    foreach ($data['lines'] ?? [] as $row) {
                        if (! is_array($row)) {
                            continue;
                        }

                        $linesPayload[] = [
                            'sale_line_id' => (int) ($row['sale_line_id'] ?? 0),
                            'quantity' => str_replace(',', '.', trim((string) ($row['quantity'] ?? '0'))),
                            'restock' => (bool) ($row['restock'] ?? true),
                        ];
                    }

                    try {
                        app(ReturnSaleAction::class)->execute(
                            sale: $sale,
                            lines: $linesPayload,
                            userId: (int) Auth::id(),
                            reason: trim((string) ($data['reason'] ?? '')),
                        );
                    } catch (InvalidArgumentException|RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo registrar la devolución')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $sale->unsetRelation('returns');
                    $sale->refresh();

                    Notification::make()
                        ->title('Devolución registrada')
                        ->success()
                        ->send();
                }),

            // BR-03 / C12 / C15: anulación total de la venta (permiso sales.void).
            Action::make('voidSale')
                ->label('Anular venta')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->sale()->status === SaleStatus::Confirmed
                    && $this->sale()->returns()->doesntExist()
                    && Gate::allows('void', $this->sale()))
                ->modalHeading('Anular venta confirmada')
                ->modalDescription('Esta acción revierte el inventario consumido al lote original, anula la factura manual si existe y registra auditoría inmutable.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Motivo de anulación')
                        ->required()
                        ->rule('regex:/\S/')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $sale = $this->sale();

                    Gate::authorize('void', $sale);

                    try {
                        app(VoidSaleAction::class)->execute(
                            sale: $sale,
                            userId: (int) Auth::id(),
                            reason: trim((string) ($data['reason'] ?? '')),
                        );
                    } catch (InvalidArgumentException|RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo anular la venta')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $sale->unsetRelation('fiscalDocument');
                    $sale->unsetRelation('voidedByUser');
                    $sale->refresh();
                    $this->refreshFormData(['status', 'void_reason']);

                    Notification::make()
                        ->title('Venta anulada')
                        ->success()
                        ->send();
                }),
        ];
    }

    private function canRegisterManualInvoice(): bool
    {
        $sale = $this->sale();

        if ($sale->status !== SaleStatus::Confirmed) {
            return false;
        }

        if (! Gate::allows('create', FiscalDocument::class)) {
            return false;
        }

        return ! $sale->fiscalDocuments()
            ->where('status', FiscalDocumentStatus::Registered->value)
            ->exists();
    }

    /**
     * Opciones de líneas con saldo disponible para devolver (sin usar coma flotante, C9).
     *
     * @return array<int, string>
     */
    private function returnableLineOptions(): array
    {
        $sale = $this->sale();
        $sale->loadMissing('lines');

        $lineIds = $sale->lines->pluck('id')->all();

        if ($lineIds === []) {
            return [];
        }

        $alreadyReturned = SaleReturnLine::query()
            ->whereIn('sale_line_id', $lineIds)
            ->get(['sale_line_id', 'quantity']);

        /** @var array<int, Number> $returnedByLine */
        $returnedByLine = [];
        foreach ($alreadyReturned as $row) {
            $id = (int) $row->sale_line_id;
            $returnedByLine[$id] = ($returnedByLine[$id] ?? new Number('0'))
                + new Number((string) $row->quantity);
        }

        $options = [];
        foreach ($sale->lines as $line) {
            /** @var SaleLine $line */
            $available = new Number((string) $line->quantity) - ($returnedByLine[$line->id] ?? new Number('0'));

            if ($available->compare(new Number('0')) <= 0) {
                continue;
            }

            $qtyText = $line->unit === Unit::Piece
                ? EsVeNumberFormatter::format((string) $available, 0).' und'
                : EsVeNumberFormatter::format((string) $available, 3).' kg';

            $options[$line->id] = "{$line->product_name_snapshot} (disponible: {$qtyText})";
        }

        return $options;
    }

    private function sale(): Sale
    {
        /** @var Sale $record */
        $record = $this->getRecord();

        return $record;
    }
}
