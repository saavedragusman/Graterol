<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use InvalidArgumentException;
use UnitEnum;

/**
 * M5 (BR-23): gestión de clientes desde oficina (consumidor final con cédula o contribuyente con RIF y razón social).
 * Toda creación o actualización delega en UpsertCustomerAction (C3).
 * Autorización: CustomerPolicy (customers.manage / pos.sell para consulta y alta rápida).
 */
class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?string $modelLabel = 'cliente';

    protected static ?string $pluralModelLabel = 'clientes';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Clientes';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return [
            CustomerType::FinalConsumer->value => CustomerType::FinalConsumer->label(),
            CustomerType::Taxpayer->value => CustomerType::Taxpayer->label(),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Datos del cliente')
                ->columns(2)
                ->schema([
                    Select::make('type')
                        ->label('Tipo de cliente')
                        ->options(self::typeOptions())
                        ->default(CustomerType::FinalConsumer->value)
                        ->required()
                        ->live(),
                    TextInput::make('document_id')
                        ->label(fn (Get $get): string => self::resolveType($get('type')) === CustomerType::Taxpayer ? 'RIF' : 'Cédula')
                        ->placeholder(fn (Get $get): string => self::resolveType($get('type')) === CustomerType::Taxpayer ? 'J-12345678-9' : 'V-12345678')
                        ->helperText('Consumidor final: cédula (V-12345678). Contribuyente: RIF (J-12345678-9).')
                        ->required()
                        ->maxLength(30)
                        ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $type = self::resolveType($get('type'));

                            if ($type === null || ! is_string($value)) {
                                $fail('Documento inválido.');

                                return;
                            }

                            try {
                                UpsertCustomerAction::normalizeDocument($type, $value);
                            } catch (InvalidArgumentException $e) {
                                $fail($e->getMessage());
                            }
                        }),
                    TextInput::make('name')
                        ->label(fn (Get $get): string => self::resolveType($get('type')) === CustomerType::Taxpayer ? 'Razón social' : 'Nombre completo')
                        ->required()
                        ->maxLength(180)
                        ->columnSpanFull(),
                    TextInput::make('phone')
                        ->label('Teléfono')
                        ->tel()
                        ->maxLength(50),
                    Toggle::make('is_active')
                        ->label('Activo')
                        ->default(true),
                    Textarea::make('address')
                        ->label('Dirección')
                        ->rows(2)
                        ->maxLength(500)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('document_id')
                    ->label('Cédula / RIF')
                    ->searchable()
                    ->sortable()
                    ->extraAttributes(['class' => 'tabular-nums font-semibold']),
                TextColumn::make('name')
                    ->label('Nombre / Razón social')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (CustomerType $state): string => $state->label())
                    ->color(fn (CustomerType $state): string => $state === CustomerType::Taxpayer ? 'info' : 'gray'),
                TextColumn::make('phone')
                    ->label('Teléfono')
                    ->placeholder('—'),
                IconColumn::make('is_active')->label('Activo')->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')->label('Tipo')->options(self::typeOptions()),
                TernaryFilter::make('is_active')->label('Activo'),
            ])
            ->defaultSort('name', 'asc')
            ->recordActions([
                EditAction::make()->visible(fn (Customer $record): bool => static::canEdit($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }

    private static function resolveType(mixed $value): ?CustomerType
    {
        if ($value instanceof CustomerType) {
            return $value;
        }

        return is_string($value) ? CustomerType::tryFrom($value) : null;
    }
}
