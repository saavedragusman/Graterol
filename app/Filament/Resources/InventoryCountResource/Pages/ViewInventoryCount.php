<?php

declare(strict_types=1);

namespace App\Filament\Resources\InventoryCountResource\Pages;

use App\Domain\Inventory\Actions\CancelInventoryCountAction;
use App\Domain\Inventory\Actions\ConfirmInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterCountedWeightAction;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryCountLine;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Filament\Resources\InventoryCountResource;
use App\Support\Formatting\EsVeNumberFormatter;
use BcMath\Number;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-16/DEC-07 (4.5.3): detalle de una sesión de conteo. En borrador se pesa cada línea (con su
 * responsable, DEC-05), se confirma o se descarta; confirmada o descartada es de solo lectura (C12).
 * Toda regla vive en las Actions de Inventory (C3); aquí solo se orquesta y se muestran sus mensajes.
 */
class ViewInventoryCount extends ViewRecord implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = InventoryCountResource::class;

    public function getTitle(): string
    {
        return 'Conteo '.$this->count()->code;
    }

    /** Resumen de la sesión y, debajo, la tabla de líneas por lote. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getInfolistContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirm')
                ->label('Confirmar conteo')
                ->icon('heroicon-o-check-circle')
                ->color('accent')
                ->visible(fn (): bool => $this->isDraft())
                ->authorize(fn (): bool => Gate::allows('confirm', $this->count()))
                ->disabled(fn (): bool => $this->hasUnweighedLines())
                ->tooltip(fn (): ?string => $this->hasUnweighedLines() ? 'Pese todos los lotes antes de confirmar el conteo.' : null)
                ->requiresConfirmation()
                ->modalHeading('Confirmar conteo')
                ->modalDescription(fn (): string => $this->confirmationSummary())
                ->modalSubmitActionLabel('Confirmar conteo')
                ->action(function (Action $action): void {
                    try {
                        app(ConfirmInventoryCountAction::class)->execute($this->count()->id, (int) auth()->id());
                    } catch (InvalidArgumentException|RuntimeException|ModelNotFoundException $e) {
                        Notification::make()->title('No se pudo confirmar el conteo')->body($e->getMessage())->danger()->send();
                        $action->halt();

                        return;
                    }

                    $this->count()->refresh();
                    Notification::make()->title('Conteo confirmado')->success()->send();
                }),
            Action::make('cancel')
                ->label('Descartar')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->outlined()
                ->visible(fn (): bool => $this->isDraft())
                ->authorize(fn (): bool => Gate::allows('cancel', $this->count()))
                ->requiresConfirmation()
                ->modalHeading('Descartar conteo')
                ->modalDescription('El borrador se descarta sin escribir ningún movimiento en el inventario. Esta acción no se puede deshacer.')
                ->modalSubmitActionLabel('Descartar')
                ->action(function (Action $action): void {
                    try {
                        app(CancelInventoryCountAction::class)->execute($this->count()->id);
                    } catch (InvalidArgumentException|RuntimeException|ModelNotFoundException $e) {
                        Notification::make()->title('No se pudo descartar el conteo')->body($e->getMessage())->danger()->send();
                        $action->halt();

                        return;
                    }

                    $this->count()->refresh();
                    Notification::make()->title('Conteo descartado')->success()->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => InventoryCountLine::query()
                ->where('count_id', $this->count()->id)
                ->with(['batch.product', 'responsible'])
                ->select('inventory_count_lines.*')
                // Saldo actual del lote en una sola consulta (sin N+1) para las líneas aún sin pesar.
                ->selectSub(
                    InventoryMovement::query()
                        ->selectRaw('COALESCE(SUM(quantity), 0)')
                        ->whereColumn('inventory_movements.batch_id', 'inventory_count_lines.batch_id'),
                    'current_balance',
                )
                ->orderBy('inventory_count_lines.batch_id'))
            ->columns([
                TextColumn::make('batch.code')->label('Lote')->weight('bold'),
                TextColumn::make('batch.product.name')->label('Producto'),
                TextColumn::make('system')
                    ->label('Saldo del sistema (kg)')
                    ->alignEnd()
                    ->state(fn (InventoryCountLine $record): string => $this->kg((string) ($record->getRawOriginal('system_quantity_kg') ?? $record->getAttribute('current_balance')))),
                TextColumn::make('counted_weight_kg')
                    ->label('Peso contado (kg)')
                    ->alignEnd()
                    ->state(fn (InventoryCountLine $record): string => $record->counted_weight_kg === null ? 'Sin pesar' : $this->kg((string) $record->getRawOriginal('counted_weight_kg')))
                    ->color(fn (InventoryCountLine $record): string => $record->counted_weight_kg === null ? 'gray' : 'primary'),
                // DeviationIndicator de design.md §3: `success` si es 0 y `warning` si no; flecha por signo.
                TextColumn::make('difference_kg')
                    ->label('Diferencia (kg)')
                    ->alignEnd()
                    ->badge()
                    ->state(fn (InventoryCountLine $record): string => $this->differenceLabel($record))
                    ->color(fn (InventoryCountLine $record): string => match (true) {
                        $record->difference_kg === null => 'gray',
                        $this->differenceSign($record) === 0 => 'success',
                        default => 'warning',
                    })
                    ->icon(fn (InventoryCountLine $record): ?string => match ($this->differenceSign($record)) {
                        1 => 'heroicon-m-arrow-up',
                        -1 => 'heroicon-m-arrow-down',
                        default => null,
                    }),
                TextColumn::make('responsible.name')->label('Responsable')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('weigh')
                    ->label('Pesar')
                    ->icon('heroicon-o-scale')
                    ->visible(fn (): bool => $this->isDraft())
                    ->authorize(fn (): bool => Gate::allows('registerWeight', $this->count()))
                    ->modalHeading(fn (InventoryCountLine $record): string => "Pesar lote {$record->batch->code}")
                    ->modalSubmitActionLabel('Registrar peso')
                    ->fillForm(fn (InventoryCountLine $record): array => [
                        'counted_kg' => $record->counted_weight_kg === null ? null : (string) $record->getRawOriginal('counted_weight_kg'),
                        'responsible_user_id' => $record->responsible_user_id ?? auth()->id(),
                    ])
                    ->schema([
                        TextInput::make('counted_kg')
                            ->label('Peso contado (kg)')
                            ->required()
                            ->inputMode('decimal')
                            ->suffix('kg')
                            ->placeholder('0,000')
                            ->rule('regex:/^\d+([.,]\d{1,3})?$/')
                            ->validationMessages(['regex' => 'Escriba el peso con coma o punto, hasta 3 decimales y sin signo (por ejemplo 95,500). Cero es válido.']),
                        Select::make('responsible_user_id')
                            ->label('Responsable')
                            ->required()
                            ->searchable()
                            ->options(fn (): array => InventoryCountResource::activeUserOptions()),
                    ])
                    ->action(function (array $data, InventoryCountLine $record, Action $action): void {
                        try {
                            app(RegisterCountedWeightAction::class)->execute(
                                lineId: $record->id,
                                countedKg: str_replace(',', '.', trim((string) $data['counted_kg'])),
                                responsibleUserId: (int) $data['responsible_user_id'],
                                userId: (int) auth()->id(),
                            );
                        } catch (InvalidArgumentException|RuntimeException|ModelNotFoundException $e) {
                            Notification::make()->title('No se pudo registrar el peso')->body($e->getMessage())->danger()->send();
                            $action->halt();

                            return;
                        }

                        Notification::make()->title('Peso registrado')->success()->send();
                    }),
            ])
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    private function count(): InventoryCount
    {
        /** @var InventoryCount $record */
        $record = $this->getRecord();

        return $record;
    }

    private function isDraft(): bool
    {
        return $this->count()->status === 'draft';
    }

    private function hasUnweighedLines(): bool
    {
        return $this->count()->lines()->whereNull('difference_kg')->exists();
    }

    /** Kg con 3 decimales y formato es-VE. */
    private function kg(string $value): string
    {
        return EsVeNumberFormatter::formatKg((string) (new Number($value))->round(3));
    }

    private function differenceSign(InventoryCountLine $line): ?int
    {
        return $line->difference_kg === null
            ? null
            : (new Number((string) $line->getRawOriginal('difference_kg')))->compare(new Number('0'));
    }

    /** `Sin pesar`, `0,000`, `+1,250` o `-4,500`. */
    private function differenceLabel(InventoryCountLine $line): string
    {
        $sign = $this->differenceSign($line);

        if ($sign === null) {
            return 'Sin pesar';
        }

        $text = $this->kg((string) $line->getRawOriginal('difference_kg'));

        return $sign > 0 ? "+{$text}" : $text;
    }

    /** Texto del modal de confirmación: cuántos ajustes se escribirán y su total neto en kg (4.5.3). */
    private function confirmationSummary(): string
    {
        $lines = $this->count()->lines()->get();
        $unweighed = $lines->filter(fn (InventoryCountLine $line): bool => $line->difference_kg === null)->count();

        if ($unweighed > 0) {
            return $unweighed === 1
                ? 'Falta 1 lote por pesar: no se puede confirmar hasta pesar todos los lotes.'
                : "Faltan {$unweighed} lotes por pesar: no se puede confirmar hasta pesar todos los lotes.";
        }

        $zero = new Number('0');
        $adjustments = $lines->filter(fn (InventoryCountLine $line): bool => (new Number((string) $line->getRawOriginal('difference_kg')))->compare($zero) !== 0);

        if ($adjustments->isEmpty()) {
            return 'No hay diferencias: no se escribirá ningún ajuste. La sesión quedará confirmada y ya no se podrá editar.';
        }

        $net = $adjustments->reduce(
            fn (Number $carry, InventoryCountLine $line): Number => $carry + new Number((string) $line->getRawOriginal('difference_kg')),
            $zero,
        );

        $count = $adjustments->count();
        $netText = $this->kg((string) $net);
        $netText = $net->compare($zero) > 0 ? "+{$netText}" : $netText;
        $noun = $count === 1 ? 'Se escribirá 1 ajuste de inventario' : "Se escribirán {$count} ajustes de inventario";

        return "{$noun} (neto {$netText} kg). La sesión quedará confirmada y ya no se podrá editar.";
    }
}
