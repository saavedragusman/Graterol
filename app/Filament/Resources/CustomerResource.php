<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\PermissionKey;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomerStatement;
use App\Models\User;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use UnitEnum;

/**
 * M5 / M5b (BR-23, BR-29, BR-32, BR-35): gestión de clientes desde oficina,
 * autorización opcional de crédito con límite en USD opcional y enlace al estado de cuenta.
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

    public static function canManageCredit(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission(PermissionKey::CustomersManage->value);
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

            Section::make('Crédito')
                ->columns(2)
                ->visible(fn (): bool => self::canManageCredit())
                ->schema([
                    Toggle::make('credit_authorized')
                        ->label('Autorizado para comprar a crédito')
                        ->live()
                        ->columnSpanFull(),
                    TextInput::make('credit_limit_usd')
                        ->label('Límite de crédito (USD)')
                        ->placeholder('Sin límite')
                        ->helperText('Opcional. Si se deja vacío, el cliente puede acumular facturas sin tope por monto.')
                        ->inputMode('decimal')
                        ->prefix('$')
                        ->visible(fn (Get $get): bool => (bool) $get('credit_authorized'))
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if ($value === null || trim((string) $value) === '') {
                                return;
                            }

                            $normalized = str_replace(',', '.', trim((string) $value));
                            if (preg_match('/^\d+(?:\.\d{1,2})?\z/', $normalized) !== 1) {
                                $fail('Escriba el límite en USD con hasta 2 decimales.');

                                return;
                            }

                            if (Money::fromString($normalized)->compareTo(Money::zero()) <= 0) {
                                $fail('Si fija un límite de crédito en USD, debe ser mayor a cero.');
                            }
                        }),
                    TextInput::make('credit_term_days')
                        ->label('Días de plazo')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(3650)
                        ->default(15)
                        ->required(fn (Get $get): bool => (bool) $get('credit_authorized'))
                        ->visible(fn (Get $get): bool => (bool) $get('credit_authorized'))
                        ->suffix('días'),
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
                TextColumn::make('credit_limit_usd')
                    ->label('Límite')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->formatStateUsing(function (mixed $state, Customer $record): string {
                        if (! $record->credit_authorized) {
                            return 'Sin crédito';
                        }

                        return $record->credit_limit_usd !== null
                            ? Money::display((string) $record->credit_limit_usd, 'USD')
                            : 'Sin límite';
                    }),
                TextColumn::make('credit_balance')
                    ->label('Saldo pendiente')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums font-semibold'])
                    ->state(function (Customer $record): string {
                        $summary = self::customerSummary($record);

                        return Money::display($summary['balance_usd'], 'USD');
                    }),
                TextColumn::make('credit_status')
                    ->label('Estado crédito')
                    ->badge()
                    ->state(function (Customer $record): string {
                        if (! $record->credit_authorized) {
                            return 'Contado';
                        }

                        $summary = self::customerSummary($record);

                        if ($summary['overdue_count'] > 0) {
                            return 'Vencido';
                        }

                        return Money::fromString($summary['balance_usd'])->compareTo(Money::zero()) > 0
                            ? 'Al día'
                            : 'Sin saldo';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Vencido' => 'warning',
                        'Al día' => 'success',
                        default => 'gray',
                    }),
                IconColumn::make('is_active')->label('Activo')->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')->label('Tipo')->options(self::typeOptions()),
                TernaryFilter::make('credit_authorized')->label('Crédito autorizado'),
                TernaryFilter::make('is_active')->label('Activo'),
            ])
            ->defaultSort('name', 'asc')
            ->recordActions([
                Action::make('statement')
                    ->label('Estado de cuenta')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (Customer $record): string => static::getUrl('statement', ['record' => $record]))
                    ->visible(fn (): bool => Gate::allows('viewAny', CustomerPayment::class)),
                EditAction::make()->visible(fn (Customer $record): bool => static::canEdit($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'edit' => EditCustomer::route('/{record}/edit'),
            'statement' => ViewCustomerStatement::route('/{record}/estado-de-cuenta'),
        ];
    }

    /**
     * @return array{balance_usd: string, overdue_usd: string, overdue_count: int}
     */
    private static function customerSummary(Customer $record): array
    {
        $summary = app(CustomerReceivablesQuery::class)->summaryForCustomers([$record->id]);

        return $summary[$record->id] ?? [
            'balance_usd' => '0.00',
            'overdue_usd' => '0.00',
            'overdue_count' => 0,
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
