<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Queries\StockBalance;
use App\Filament\Resources\InventoryCountResource\Pages\CreateInventoryCount;
use App\Filament\Resources\InventoryCountResource\Pages\ListInventoryCounts;
use App\Filament\Resources\InventoryCountResource\Pages\ViewInventoryCount;
use App\Models\User;
use App\Support\Formatting\EsVeNumberFormatter;
use BackedEnum;
use BcMath\Number;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * BR-16/DEC-07 A (M4, 4.5.3): sesiones de conteo físico en la oficina. Esta clase solo orquesta:
 * la apertura, el pesaje, la confirmación y el descarte viven en las Actions de Inventory (C3).
 * Autorización: InventoryCountPolicy (`inventory.count`, C14). Una sesión confirmada o descartada
 * es de solo lectura (C12). Sin maqueta dibujada: patrones de docs/design.md §3/§4.
 */
class InventoryCountResource extends Resource
{
    protected static ?string $model = InventoryCount::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Inventario';

    protected static ?string $modelLabel = 'conteo físico';

    protected static ?string $pluralModelLabel = 'conteos físicos';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Conteos físicos';

    protected static ?string $slug = 'conteos-fisicos';

    protected static ?string $recordTitleAttribute = 'code';

    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'draft' => 'Borrador',
        'confirmed' => 'Confirmado',
        'cancelled' => 'Descartado',
    ];

    /** Tonos del StatusBadge de design.md §3: `draft` info, `confirmed` success, `cancelled` neutral. */
    public const STATUS_COLORS = [
        'draft' => 'info',
        'confirmed' => 'success',
        'cancelled' => 'gray',
    ];

    /**
     * Usuarios activos para elegir al responsable (DEC-05 1 B).
     *
     * @return array<int, string>
     */
    public static function activeUserOptions(): array
    {
        return User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Lotes con saldo > 0 con su saldo en la etiqueta, en orden de id (el de `activeBatches`).
     *
     * @return array<int, string>
     */
    public static function countableBatchOptions(): array
    {
        return app(StockBalance::class)->activeBatches()
            ->mapWithKeys(fn ($batch): array => [
                $batch->id => "{$batch->code} · ".data_get($batch, 'product.name', 'Sin producto').' · '
                    .EsVeNumberFormatter::format((string) (new Number((string) $batch->getAttribute('balance')))->round(3), 3).' kg',
            ])
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('batch_ids')
                ->label('Lotes a contar')
                ->helperText('Por defecto, todos los lotes con saldo. Quite los que no vaya a pesar.')
                ->multiple()
                ->searchable()
                ->required()
                ->options(fn (): array => self::countableBatchOptions())
                ->default(fn (): array => array_keys(self::countableBatchOptions())),
            Textarea::make('notes')
                ->label('Notas')
                ->maxLength(255)
                ->rows(3),
        ])->columns(1);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Sesión de conteo')->columns(3)->schema([
                TextEntry::make('code')->label('Código'),
                TextEntry::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('createdBy.name')->label('Abierto por'),
                TextEntry::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i'),
                TextEntry::make('confirmed_at')->label('Confirmado')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('notes')->label('Notas')->placeholder('—'),
                ViewEntry::make('progress')
                    ->view('filament.inventory.count-progress')
                    ->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('createdBy'))
            ->columns([
                TextColumn::make('code')->label('Código')->searchable()->sortable()->weight('bold'),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('lines_count')->label('Lotes')->counts('lines')->alignEnd(),
                TextColumn::make('createdBy.name')->label('Abierto por'),
                // C13: se guarda en UTC y Filament muestra en America/Caracas.
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Estado')->options(self::STATUS_LABELS),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make()->label('Abrir'),
            ])
            ->emptyStateHeading('Sin conteos físicos')
            ->emptyStateDescription('Abra una sesión para pesar los lotes y ajustar el inventario por la diferencia.')
            ->emptyStateIcon('heroicon-o-clipboard-document-check');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryCounts::route('/'),
            'create' => CreateInventoryCount::route('/crear'),
            'view' => ViewInventoryCount::route('/{record}'),
        ];
    }
}
