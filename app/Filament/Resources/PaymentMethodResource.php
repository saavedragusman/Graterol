<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\PaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\CreatePaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * M5 (BR-19, BR-20, BR-21, DEC-03): catálogo configurable de métodos de pago.
 * Creación y edición delegan en SavePaymentMethodAction (C3, C15).
 * Autorización: PaymentMethodPolicy (settings.manage / pos.sell para consulta).
 */
class PaymentMethodResource extends Resource
{
    protected static ?string $model = PaymentMethod::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?string $modelLabel = 'método de pago';

    protected static ?string $pluralModelLabel = 'métodos de pago';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Métodos de pago';

    protected static ?string $recordTitleAttribute = 'name';

    /** @var array<string, string> */
    public const CURRENCY_LABELS = [
        'VES' => 'Bolívares (Bs)',
        'USD' => 'Dólares (USD)',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Método de pago')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nombre')
                        ->required()
                        ->maxLength(100),
                    TextInput::make('code')
                        ->label('Código')
                        ->maxLength(40)
                        ->regex('/^[a-zA-Z0-9_-]{2,40}\z/')
                        ->unique(ignoreRecord: true)
                        ->helperText('Identificador único. Si se deja vacío al crear, se genera a partir del nombre.'),
                    Select::make('currency')
                        ->label('Moneda')
                        ->options(self::CURRENCY_LABELS)
                        ->required()
                        ->in(CompanySettings::CURRENCIES),
                    TextInput::make('sort_order')
                        ->label('Orden de visualización')
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    Toggle::make('is_cash')
                        ->label('Es efectivo')
                        ->helperText('Permite fondo inicial y entrega de vuelto en este método.')
                        ->default(false),
                    Toggle::make('requires_reference')
                        ->label('Exige referencia')
                        ->helperText('Solicita número de referencia o confirmación al cobrar en el POS.')
                        ->default(false),
                    Toggle::make('applies_igtf')
                        ->label('Aplica IGTF')
                        ->helperText('Sujeto a IGTF cuando el impuesto está activado en configuración (BR-20).')
                        ->default(false),
                    Toggle::make('is_active')
                        ->label('Activo')
                        ->default(true),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('code')
                    ->label('Código')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('currency')
                    ->label('Moneda')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'USD' ? '$ (USD)' : 'Bs (VES)')
                    ->color(fn (string $state): string => $state === 'USD' ? 'success' : 'info'),
                IconColumn::make('is_cash')->label('Efectivo')->boolean(),
                IconColumn::make('requires_reference')->label('Referencia')->boolean(),
                IconColumn::make('applies_igtf')->label('IGTF')->boolean(),
                TextColumn::make('sort_order')
                    ->label('Orden')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                IconColumn::make('is_active')->label('Activo')->boolean(),
            ])
            ->filters([
                SelectFilter::make('currency')->label('Moneda')->options(self::CURRENCY_LABELS),
                TernaryFilter::make('is_active')->label('Activo'),
            ])
            ->defaultSort('sort_order', 'asc')
            ->recordActions([
                EditAction::make()->visible(fn (PaymentMethod $record): bool => static::canEdit($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentMethods::route('/'),
            'create' => CreatePaymentMethod::route('/create'),
            'edit' => EditPaymentMethod::route('/{record}/edit'),
        ];
    }
}
