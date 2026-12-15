<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Catalog\Actions\DeleteProductAction;
use App\Domain\Catalog\Actions\OptimizeProductImageAction;
use App\Domain\Catalog\Guards\ProductHistory;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\ExchangeRate;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use UnitEnum;

/**
 * M1 (BR-04, BR-05): pantalla del catálogo de productos. La creación pasa por
 * CreateProductAction y los precios por SetProductPriceAction; el IVA lo decide
 * la categoría, no el formulario. Tipo, unidad y categoría no se editan después
 * de crear: cambiarlos alteraría el IVA y el historial de lotes.
 * Autorización: ProductPolicy (catalog.manage).
 */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static string|UnitEnum|null $navigationGroup = 'Catálogo';

    protected static ?string $modelLabel = 'producto';

    protected static ?string $pluralModelLabel = 'productos';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Productos';

    protected static ?string $recordTitleAttribute = 'name';

    /** @var array<string, string> */
    public const TYPE_LABELS = [
        'raw_material' => 'Materia prima',
        'derived' => 'Derivado (corte)',
        'resale' => 'Reventa',
    ];

    /** @var array<string, string> */
    public const UNIT_LABELS = ['kg' => 'Kilogramo', 'piece' => 'Pieza'];

    /** @var array<string, string> */
    public const CATEGORY_LABELS = [
        'natural_meat' => 'Carne natural (exenta de IVA)',
        'charcuteria' => 'Charcutería',
        'other' => 'Otro',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Producto')->columns(2)->schema([
                TextInput::make('name')->label('Nombre')->required()->maxLength(255),
                TextInput::make('plu_code')
                    ->label('Código PLU (balanza)')
                    ->maxLength(20)
                    ->unique(ignoreRecord: true)
                    ->validationMessages([
                        'unique' => 'Este código PLU ya está asignado a otro producto.',
                    ])
                    ->placeholder('00105')
                    ->helperText('Opcional: código de 5 dígitos para etiquetas EAN-13 de balanza.'),
                Select::make('product_type')->label('Tipo')
                    ->options(self::TYPE_LABELS)
                    ->required()
                    ->disabledOn('edit')
                    ->helperText('Los cortes del despiece son de tipo «Derivado».'),
                Select::make('unit')->label('Unidad')
                    ->options(self::UNIT_LABELS)
                    ->default(Unit::Kilogram->value)
                    ->required()
                    ->disabledOn('edit'),
                Select::make('product_category')->label('Categoría')
                    ->options(self::CATEGORY_LABELS)
                    ->required()
                    ->disabledOn('edit')
                    ->helperText('La categoría define el IVA: carnes naturales exentas; el resto, a la tasa configurada.'),
                FileUpload::make('image_path')
                    ->label('Imagen de referencia (POS)')
                    ->image()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                    ->disk('public')
                    ->directory(Product::IMAGE_DIRECTORY)
                    ->visibility('public')
                    ->maxSize(2560)
                    ->automaticallyResizeImagesMode('cover')
                    ->automaticallyResizeImagesToWidth((string) OptimizeProductImageAction::TARGET_SIZE)
                    ->automaticallyResizeImagesToHeight((string) OptimizeProductImageAction::TARGET_SIZE)
                    ->saveUploadedFileUsing(
                        static fn (BaseFileUpload $component, TemporaryUploadedFile $file): string => (new OptimizeProductImageAction)->execute(
                            $file,
                            $component->getDiskName(),
                            $component->getDirectory() ?? Product::IMAGE_DIRECTORY,
                        ),
                    )
                    ->columnSpanFull()
                    ->helperText('Opcional: foto del producto (máx. 2,5 MB). Se optimiza automáticamente a 600×600 en WebP.'),
                Toggle::make('active')->label('Activo')->default(true)->visibleOn('edit'),
            ]),
            Section::make('Precios')
                ->description('Los precios se ingresan sin IVA (base imponible). El precio detal es el que usa el costeo del despiece. Se puede dejar vacío y configurarlo después.')
                ->columns(3)
                ->schema([
                    Select::make('price_currency')->label('Moneda')
                        ->options(['USD' => '$ (USD)', 'VES' => 'Bs (VES)'])
                        ->default(fn (): string => app(CompanySettings::class)->defaultCurrency()),
                    TextInput::make('detail_price')->label('Precio detal (sin IVA)')->numeric()->minValue(0)->step('0.0001'),
                    TextInput::make('wholesale_price')->label('Precio mayor (sin IVA)')->numeric()->minValue(0)->step('0.0001'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        // Los precios del catálogo no congelan tasa: se usa la tasa BCV vigente hoy (BR-02).
        $rate = ExchangeRate::current()?->rate;
        $rate = $rate === null ? null : (string) $rate;
        $dual = fn (Product $record): array => Money::dualLines(
            $record->priceFor(PriceList::Detail->value)?->getRawOriginal('amount'),
            (string) $record->priceFor(PriceList::Detail->value)?->currency,
            $rate,
        );

        return $table
            ->columns([
                ImageColumn::make('image_path')
                    ->label('')
                    ->disk('public')
                    ->imageSize(40)
                    ->square()
                    ->extraImgAttributes(['class' => 'rounded-lg object-cover']),
                TextColumn::make('name')->label('Nombre')->searchable()->sortable(),
                TextColumn::make('plu_code')
                    ->label('PLU')
                    ->searchable()
                    ->placeholder('—')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('product_type')->label('Tipo')
                    ->formatStateUsing(fn (ProductType $state): string => self::TYPE_LABELS[$state->value]),
                TextColumn::make('product_category')->label('Categoría')
                    ->formatStateUsing(fn (ProductCategory $state): string => self::CATEGORY_LABELS[$state->value]),
                TextColumn::make('unit')->label('Unidad')
                    ->formatStateUsing(fn (Unit $state): string => self::UNIT_LABELS[$state->value]),
                // TaxBadge de docs/design.md §3: (E) Exento en success; IVA según la alícuota en info (BR-05).
                TextColumn::make('is_tax_exempt')
                    ->label('Impuesto')
                    ->badge()
                    ->formatStateUsing(function (bool $state, Product $record): string {
                        if ($state) {
                            return '(E) Exento';
                        }

                        $rate = (string) $record->tax_rate;
                        $formatted = str_ends_with($rate, '.00')
                            ? substr($rate, 0, -3)
                            : EsVeNumberFormatter::format($rate, 2);

                        return "IVA {$formatted} %";
                    })
                    ->color(fn (bool $state): string => $state ? 'success' : 'info'),
                TextColumn::make('detail_price')->label('Precio detal')
                    ->alignEnd()
                    ->state(fn (Product $record): ?string => $record->priceFor(PriceList::Detail->value)?->getRawOriginal('amount'))
                    ->placeholder('Sin precio')
                    ->formatStateUsing(fn (?string $state, Product $record): string => $dual($record)['main'] ?? '—')
                    ->description(fn (Product $record): ?string => $dual($record)['secondary']),
                IconColumn::make('active')->label('Activo')->boolean(),
            ])
            ->filters([
                SelectFilter::make('product_type')->label('Tipo')->options(self::TYPE_LABELS),
                TernaryFilter::make('active')->label('Activo'),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()->visible(fn (Product $record): bool => static::canEdit($record)),
                // C12: solo se puede eliminar un producto sin historial; si no, se desactiva.
                DeleteAction::make()
                    ->visible(fn (Product $record): bool => static::canDelete($record))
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
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
