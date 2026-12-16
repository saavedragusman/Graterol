<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Actions\RegisterShrinkageAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\BatchKardex;
use App\Domain\Inventory\Queries\InventoryOverview;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\CompanySettings;
use App\Filament\Resources\InventoryCountResource;
use App\Models\User;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use BackedEnum;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;
use UnitEnum;

/**
 * BR-14/BR-17/C10 (M4, d-inventario.html): inventario por lote en la oficina.
 * Solo lectura: cuatro KPI (DEC-08 A), tabla de lotes con filtros y alertas de
 * vencimiento (DEC-09 A) y de ajuste pendiente (BR-17). Todo se calcula en el
 * servidor (C5) con StockBalance, en una consulta agregada sobre el kardex.
 * Autorización por BatchPolicy (`inventory.view`; la acción «Registrar merma» exige
 * `inventory.register-shrinkage`, C14). La regla de la merma vive en RegisterShrinkageAction (C3).
 */
class Inventory extends Page implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    protected string $view = 'filament.pages.inventory';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static string|UnitEnum|null $navigationGroup = 'Inventario';

    protected static ?string $navigationLabel = 'Inventario';

    protected static ?string $title = 'Inventario';

    protected static ?string $slug = 'inventario';

    /** Lote cuyo kardex se muestra a la derecha (4.2). */
    public ?int $selectedBatchId = null;

    private ?int $alertDays = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Batch::class);
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
    }

    /**
     * «Conteo físico» lleva a las sesiones (4.5.3) y «Registrar merma» abre el modal (4.5.2).
     *
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('physicalCount')
                ->label('Conteo físico')
                ->icon('heroicon-o-clipboard-document-check')
                ->color('primary')
                ->outlined()
                ->visible(fn (): bool => InventoryCountResource::canViewAny())
                ->url(fn (): string => InventoryCountResource::getUrl('index')),
            $this->registerShrinkageAction(),
        ];
    }

    /** BR-15/C15/DEC-05 1 B: merma tipificada con motivo y responsable; la regla vive en la Action. */
    private function registerShrinkageAction(): Action
    {
        return Action::make('registerShrinkage')
            ->label('Registrar merma')
            ->icon('heroicon-o-minus-circle')
            ->color('primary')
            ->authorize(fn (): bool => Gate::allows('registerShrinkage', Batch::class))
            ->modalHeading('Registrar merma')
            ->modalSubmitActionLabel('Registrar merma')
            ->modalWidth('lg')
            ->fillForm(fn (): array => ['responsible_user_id' => auth()->id()])
            ->schema([
                Select::make('batch_id')
                    ->label('Lote')
                    ->required()
                    ->searchable()
                    ->live()
                    ->getSearchResultsUsing(fn (string $search): array => $this->shrinkageBatchOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->shrinkageBatchLabel((int) $value))
                    ->helperText(fn (Get $get): ?string => $this->shrinkageBalanceHint($get('batch_id'))),
                Select::make('type')
                    ->label('Tipo de merma')
                    ->required()
                    ->options(collect(RegisterShrinkageAction::TYPES)
                        ->mapWithKeys(fn (MovementType $type): array => [$type->value => $type->label()])
                        ->all()),
                TextInput::make('kg')
                    ->label('Peso (kg)')
                    ->required()
                    ->inputMode('decimal')
                    ->suffix('kg')
                    ->placeholder('0,000')
                    ->rules([
                        fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                            $message = $this->shrinkageWeightError((string) $value, $get('batch_id'));

                            if ($message !== null) {
                                $fail($message);
                            }
                        },
                    ]),
                Textarea::make('reason')
                    ->label('Motivo')
                    ->required()
                    ->rule('regex:/\S/')
                    ->validationMessages(['regex' => 'El motivo es obligatorio.'])
                    ->maxLength(500)
                    ->rows(3),
                Select::make('responsible_user_id')
                    ->label('Responsable')
                    ->required()
                    ->searchable()
                    ->options(fn (): array => User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $movement = app(RegisterShrinkageAction::class)->execute(
                        batchId: (int) $data['batch_id'],
                        type: MovementType::from((string) $data['type']),
                        kg: $this->normalizeWeightInput((string) $data['kg']),
                        reason: (string) $data['reason'],
                        responsibleUserId: (int) $data['responsible_user_id'],
                        userId: (int) auth()->id(),
                    );
                } catch (InvalidArgumentException|RuntimeException $e) {
                    // Se conserva el modal con lo digitado para corregirlo.
                    Notification::make()->title('No se pudo registrar la merma')->body($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                // El kardex del lote muestra de inmediato el movimiento nuevo (4.5.2).
                $this->selectedBatchId = $movement->batch_id;

                Notification::make()->title('Merma registrada')->success()->send();
            });
    }

    /**
     * Lotes con saldo > 0 por código o producto (los vencidos entran: así se les da de baja).
     *
     * @return array<int, string>
     */
    private function shrinkageBatchOptions(string $search): array
    {
        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($search))).'%';

        return app(StockBalance::class)->batchesWithTotals()
            ->where('balances.balance', '>', 0)
            ->select('batches.*', 'balances.balance')
            ->with('product')
            ->where(fn (Builder $query) => $query
                ->whereRaw('lower(batches.code) like ?', [$term])
                ->orWhereHas('product', fn (Builder $product) => $product->whereRaw('lower(name) like ?', [$term])))
            ->orderBy('batches.code')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Batch $batch): array => [$batch->id => $this->shrinkageLabel($batch, (string) $batch->getAttribute('balance'))])
            ->all();
    }

    private function shrinkageBatchLabel(int $batchId): ?string
    {
        $batch = Batch::query()->with('product')->find($batchId);

        return $batch === null ? null : $this->shrinkageLabel($batch, app(StockBalance::class)->forBatch($batch->id));
    }

    private function shrinkageLabel(Batch $batch, string $balance): string
    {
        $kg = EsVeNumberFormatter::formatKg((string) (new Number($balance))->round(3));

        return "{$batch->code} · ".data_get($batch, 'product.name', 'Sin producto')." · {$kg} kg";
    }

    private function shrinkageBalanceHint(mixed $batchId): ?string
    {
        if (blank($batchId)) {
            return null;
        }

        $balance = app(StockBalance::class)->forBatch((int) $batchId);

        return 'Saldo del lote: '.EsVeNumberFormatter::formatKg($balance).' kg';
    }

    /** Mensaje bajo el campo de peso: formato (coma o punto), mayor a cero y no mayor al saldo del lote. */
    private function shrinkageWeightError(string $value, mixed $batchId): ?string
    {
        $value = trim($value);

        if (preg_match('/^\d+([.,]\d{1,3})?$/', $value) !== 1) {
            return 'Escriba el peso con coma o punto y hasta 3 decimales (por ejemplo 10,500).';
        }

        $kg = new Number($this->normalizeWeightInput($value));

        if ($kg->compare(new Number('0')) <= 0) {
            return 'El peso debe ser mayor a cero.';
        }

        if (blank($batchId)) {
            return null;
        }

        $balance = new Number(app(StockBalance::class)->forBatch((int) $batchId));

        return $kg->compare($balance) > 0
            ? 'El peso supera el saldo del lote ('.EsVeNumberFormatter::formatKg((string) $balance).' kg).'
            : null;
    }

    /** Normaliza coma decimal es-VE a punto interno sin pasar por float (C9). */
    private function normalizeWeightInput(string $value): string
    {
        return str_replace(',', '.', trim($value));
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Salidas por FEFO (vence primero, sale primero)';
    }

    /**
     * Filtros en píldora (BR-04 por tipo de producto; «Por vencer» según DEC-09).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('Todos'),
            'raw_material' => Tab::make('Materia prima')
                ->modifyQueryUsing(fn (Builder $query) => $this->ofProductType($query, ProductType::RawMaterial)),
            'derived' => Tab::make('Derivado')
                ->modifyQueryUsing(fn (Builder $query) => $this->ofProductType($query, ProductType::Derived)),
            'resale' => Tab::make('Reventa')
                ->modifyQueryUsing(fn (Builder $query) => $this->ofProductType($query, ProductType::Resale)),
            'expiring' => Tab::make('Por vencer')
                ->modifyQueryUsing(fn (Builder $query) => app(StockBalance::class)->expiringWithin($query, $this->alertDays())),
        ];
    }

    /** Umbral global de «por vencer» (DEC-09 A), leído una vez por petición. */
    public function alertDays(): int
    {
        return $this->alertDays ??= app(InventoryOverview::class)->expiryAlertDays();
    }

    /**
     * KPI de DEC-08 A, calculados en el servidor.
     *
     * @return list<array{label: string, lines: list<string>, tone: string}>
     */
    public function getKpis(): array
    {
        $overview = app(InventoryOverview::class);
        $days = $this->alertDays();

        $values = $overview->valueByCurrency();
        $valueLines = $values === []
            ? [Money::display('0.00', app(CompanySettings::class)->defaultCurrency())]
            : array_map(fn (string $currency, string $amount) => Money::display($amount, $currency), array_keys($values), array_values($values));

        $expiring = $overview->expiringCount($days);

        return [
            ['label' => 'Lotes activos', 'lines' => [(string) $overview->activeBatchCount()], 'tone' => 'default'],
            ['label' => 'Valorizado al costo', 'lines' => $valueLines, 'tone' => 'default'],
            [
                'label' => $days === 1 ? 'Vencen en 1 día' : "Vencen en {$days} días",
                'lines' => [$expiring === 1 ? '1 lote' : "{$expiring} lotes"],
                'tone' => 'warning',
            ],
            [
                'label' => 'Mermas del mes',
                'lines' => [EsVeNumberFormatter::formatKg($overview->shrinkageKgThisMonth()).' kg'],
                'tone' => 'default',
            ],
        ];
    }

    /**
     * Kardex del lote seleccionado (BR-14, C10), solo lectura. El id llega del
     * navegador: se relee el lote y se autoriza con BatchPolicy antes de mostrar nada.
     *
     * @return array<string, mixed>|null
     */
    public function getKardex(): ?array
    {
        if ($this->selectedBatchId === null) {
            return null;
        }

        $batch = Batch::query()->with('product')->find($this->selectedBatchId);

        if ($batch === null || ! Gate::allows('view', $batch)) {
            return null;
        }

        return app(BatchKardex::class)->forBatch($batch);
    }

    /** BR-17: lotes con saldo negativo, que esperan un ajuste (conteo o merma). */
    public function negativeBatchCount(): int
    {
        return app(StockBalance::class)->batchesWithTotals()->where('balances.balance', '<', 0)->count();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StockBalance::class)->listedBatches()->with('product'))
            ->modifyQueryUsing($this->modifyQueryWithActiveTab(...))
            ->columns([
                TextColumn::make('code')
                    ->label('Lote')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->color(fn (Batch $record): ?string => $this->selectedBatchId === $record->id ? 'primary' : null)
                    ->extraAttributes(fn (Batch $record): array => $this->selectedBatchId === $record->id
                        ? ['class' => 'text-brand font-bold']
                        : []),
                TextColumn::make('product.name')
                    ->label('Producto')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('product.product_type')
                    ->label('Tipo')
                    ->formatStateUsing(fn (mixed $state): string => match ($state) {
                        ProductType::RawMaterial => 'Materia prima',
                        ProductType::Derived => 'Derivado',
                        ProductType::Resale => 'Reventa',
                        default => '—',
                    })
                    ->color('gray'),
                TextColumn::make('balance')
                    ->label('Stock kg')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('balances.balance', $direction))
                    ->formatStateUsing(fn (mixed $state): string => EsVeNumberFormatter::formatKg(
                        (string) (new Number((string) $state))->round(3),
                    )),
                TextColumn::make('unit_cost')
                    ->label('Costo /kg')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn (mixed $state, Batch $record): string => Money::display((string) $state, $record->currency)),
                TextColumn::make('lot_value')
                    ->label('Valor')
                    ->alignEnd()
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw('(batches.total_cost + balances.value_adjustment) '.($direction === 'desc' ? 'desc' : 'asc')))
                    ->formatStateUsing(fn (mixed $state, Batch $record): string => Money::display((string) $state, $record->currency)),
                TextColumn::make('expires_at')
                    ->label('Vence')
                    ->sortable()
                    ->formatStateUsing(fn (mixed $state, Batch $record): string => $this->expiryDate($record)?->format('d/m/Y') ?? 'Sin fecha')
                    ->description(fn (Batch $record): ?string => $this->expiryDescription($record))
                    ->color(fn (Batch $record): string => $this->expiryState($record) === 'expiring' ? 'warning' : 'gray'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->state(fn (Batch $record): ?array => $this->statusLabels($record) ?: null)
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Vencido' ? 'danger' : 'warning'),
            ])
            ->defaultSort(fn (Builder $query) => $query->orderBy('batches.code'))
            ->recordAction('select')
            ->recordActions([
                Action::make('select')
                    ->label('Ver kardex')
                    ->icon('heroicon-o-queue-list')
                    ->iconButton()
                    ->authorize('view')
                    ->action(function (Batch $record): void {
                        $this->selectedBatchId = $record->id;
                    }),
            ])
            ->recordClasses(fn (Batch $record): array => [
                'ring-2 ring-inset ring-brand' => $record->id === $this->selectedBatchId,
                'bg-brand-soft dark:bg-red-950/40' => $this->expiryState($record) === 'expired',
                'bg-warning-soft dark:bg-amber-950/40' => $this->isNegative($record),
            ])
            ->emptyStateHeading('Sin lotes con existencias')
            ->emptyStateDescription('Cuando se reciba una compra o se cierre un despiece, sus lotes aparecerán aquí.')
            ->emptyStateIcon('heroicon-o-archive-box');
    }

    /**
     * @param  Builder<Batch>  $query
     * @return Builder<Batch>
     */
    private function ofProductType(Builder $query, ProductType $type): Builder
    {
        return $query->whereIn(
            'batches.product_id',
            Product::query()->where('product_type', $type->value)->select('id'),
        );
    }

    /** Fecha de vencimiento como fecha UTC, sin convertir a Caracas (§4.0 del ODD M4). */
    private function expiryDate(Batch $batch): ?CarbonImmutable
    {
        $raw = $batch->getRawOriginal('expires_at');

        return $raw === null ? null : CarbonImmutable::parse((string) $raw, 'UTC')->startOfDay();
    }

    /** `expired` (antes de hoy), `expiring` (hoy hasta N días) o null; «hoy» = día de Caracas (`todayUtc()`, DEC-09 A). */
    private function expiryState(Batch $batch): ?string
    {
        $date = $this->expiryDate($batch);

        if ($date === null) {
            return null;
        }

        $today = app(StockBalance::class)->todayUtc();

        if ($date->lt($today)) {
            return 'expired';
        }

        return $date->lte($today->addDays($this->alertDays())) ? 'expiring' : null;
    }

    /** Días restantes o transcurridos frente a hoy (día de Caracas, `todayUtc()`), como apoyo visual bajo la fecha. */
    private function expiryDescription(Batch $batch): ?string
    {
        $date = $this->expiryDate($batch);

        if ($date === null) {
            return null;
        }

        $today = app(StockBalance::class)->todayUtc();
        $days = (int) (($date->timestamp - $today->timestamp) / 86400);

        return match (true) {
            $days < -1 => 'Venció hace '.abs($days).' días',
            $days === -1 => 'Venció ayer',
            $days === 0 => 'Vence hoy',
            $days === 1 => 'Vence mañana',
            default => "Vence en {$days} días",
        };
    }

    private function isNegative(Batch $batch): bool
    {
        return (new Number((string) $batch->getAttribute('balance')))->compare(new Number('0')) < 0;
    }

    /**
     * Insignias del lote: vencido o por vencer (DEC-09) y ajuste pendiente (BR-17).
     * Un lote con saldo negativo no es «por vencer»: ya no hay nada vendible.
     *
     * @return list<string>
     */
    private function statusLabels(Batch $batch): array
    {
        $labels = [];
        $negative = $this->isNegative($batch);

        match ($this->expiryState($batch)) {
            'expired' => $labels[] = 'Vencido',
            'expiring' => $negative ? null : $labels[] = 'Por vencer',
            default => null,
        };

        if ($negative) {
            $labels[] = 'Ajuste pendiente';
        }

        return $labels;
    }
}
