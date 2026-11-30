<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Settings\CompanySettings;
use App\Filament\Resources\ButcheryOrderResource\Pages\ListButcheryOrders;
use App\Filament\Resources\ButcheryOrderResource\Pages\ViewButcheryOrder;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use BackedEnum;
use BcMath\Number;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * BR-09 a BR-12: consulta de órdenes de despiece. La operación (abrir, pesar,
 * cerrar) vive en la PWA; aquí solo se consulta y, con permiso propio, se
 * anula (BR-03) — mismo reparto que Purchasing en M2 (Filament = oficina,
 * PWA = piso). Sin pantalla de referencia dibujada para este recurso.
 * Autorización: ButcheryOrderPolicy (butchery.process / butchery.void).
 */
class ButcheryOrderResource extends Resource
{
    protected static ?string $model = ButcheryOrder::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scissors';

    protected static string|UnitEnum|null $navigationGroup = 'Despiece';

    protected static ?string $modelLabel = 'orden de despiece';

    protected static ?string $pluralModelLabel = 'órdenes de despiece';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Órdenes de despiece';

    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'open' => 'Abierta',
        'closed' => 'Cerrada',
        'voided' => 'Anulada',
    ];

    /** Tonos del StatusBadge de docs/design.md §3. @var array<string, string> */
    public const STATUS_COLORS = [
        'open' => 'accent',
        'closed' => 'success',
        'voided' => 'danger',
    ];

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            ViewEntry::make('detail')
                ->view('filament.butchery.order-detail')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['batch', 'butcher']))
            ->columns([
                TextColumn::make('code')->label('Código')->searchable(),
                TextColumn::make('batch.code')->label('Lote')->searchable(),
                TextColumn::make('butcher.name')->label('Carnicero'),
                TextColumn::make('input_weight_kg')->label('Kg de entrada')
                    ->alignEnd()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : EsVeNumberFormatter::format($state, 3)),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Estado')->options(self::STATUS_LABELS),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListButcheryOrders::route('/'),
            'view' => ViewButcheryOrder::route('/{record}'),
        ];
    }

    /**
     * Datos de presentación para la vista de detalle (m-despiece.html adaptado a escritorio).
     * Todo el cálculo numérico usa BcMath\Number (sin float, C9).
     *
     * @return array{
     *     code: string,
     *     status: string,
     *     statusLabel: string,
     *     batchCode: string,
     *     rawProductName: ?string,
     *     butcherName: string,
     *     inputWeightKg: string,
     *     expectedShrinkagePercent: string,
     *     actualShrinkageKg: ?string,
     *     voidReason: ?string,
     *     inputCostMain: string,
     *     inputCostSecondary: ?string,
     *     inputCostRate: ?string,
     *     thresholdPercent: string,
     *     registeredKg: string,
     *     weighedCount: int,
     *     totalCount: int,
     *     registeredBarPercent: int,
     *     shrinkageBarPercent: int,
     *     progressLabel: string,
     *     lines: list<array{
     *         cutName: string,
     *         expectedWeight: string,
     *         expectedYield: string,
     *         actualWeight: ?string,
     *         deviationFormatted: ?string,
     *         aboveThreshold: bool,
     *         allocatedCostMain: ?string,
     *         allocatedCostSecondary: ?string,
     *     }>,
     * }
     */
    public static function detailViewData(ButcheryOrder $order): array
    {
        $order->loadMissing(['batch.product', 'butcher', 'lines.cutProduct']);

        $batch = $order->batch;
        $currency = (string) $batch->currency;
        $rate = $batch->exchange_rate === null ? null : (string) $batch->exchange_rate;
        $threshold = self::deviationThreshold();

        $inputCost = Money::dualDisplay($order->inputCost()->toInternalString(), $currency, $rate);
        $inputCostMain = $inputCost['usd'] ?? $inputCost['bs'] ?? '—';
        $inputCostSecondary = $inputCost['usd'] !== null ? $inputCost['bs'] : null;

        $inputWeight = new Number((string) $order->input_weight_kg);
        $registeredTotal = new Number('0');
        $weighedCount = 0;
        $lines = [];

        foreach ($order->lines as $line) {
            /** @var ButcheryOrderLine $line */
            $actual = $line->actual_weight_kg === null ? null : (string) $line->actual_weight_kg;
            if ($actual !== null) {
                $registeredTotal = $registeredTotal + new Number($actual);
                $weighedCount++;
            }

            $deviation = $line->deviation_percent === null ? null : (string) $line->deviation_percent;
            $allocated = Money::dualLines(
                $line->allocated_cost === null ? null : (string) $line->allocated_cost,
                $currency,
                $rate,
            );

            $lines[] = [
                'cutName' => (string) data_get($line, 'cutProduct.name', '—'),
                'expectedWeight' => EsVeNumberFormatter::format((string) $line->expected_weight_kg, 3),
                'expectedYield' => EsVeNumberFormatter::format((string) $line->expected_yield_percent, 2),
                'actualWeight' => $actual === null ? null : EsVeNumberFormatter::format($actual, 3),
                'deviationFormatted' => $deviation === null ? null : EsVeNumberFormatter::format($deviation, 2),
                'aboveThreshold' => self::exceedsDeviationThreshold($deviation, $threshold),
                'allocatedCostMain' => $allocated['main'],
                'allocatedCostSecondary' => $allocated['secondary'],
            ];
        }

        $registeredBarPercent = 0;
        if ($inputWeight->compare(new Number('0')) > 0) {
            $pct = ($registeredTotal * new Number('100'))->div($inputWeight, 2)->round(0);
            $registeredBarPercent = max(0, min(100, (int) (string) $pct));
        }

        $expectedShrinkageInt = max(0, min(100, (int) (string) (new Number((string) $order->expected_shrinkage_percent))->round(0)));
        $shrinkageBarPercent = min($expectedShrinkageInt, max(0, 100 - $registeredBarPercent));

        $registeredKg = EsVeNumberFormatter::format((string) $registeredTotal->round(3), 3);
        $inputWeightKg = EsVeNumberFormatter::format((string) $order->input_weight_kg, 3);
        $expectedShrinkagePercent = EsVeNumberFormatter::format((string) $order->expected_shrinkage_percent, 2);

        return [
            'code' => (string) $order->code,
            'status' => (string) $order->status,
            'statusLabel' => self::STATUS_LABELS[(string) $order->status] ?? (string) $order->status,
            'batchCode' => (string) $batch->code,
            'rawProductName' => $batch->product?->name,
            'butcherName' => (string) data_get($order, 'butcher.name', '—'),
            'inputWeightKg' => $inputWeightKg,
            'expectedShrinkagePercent' => $expectedShrinkagePercent,
            'actualShrinkageKg' => $order->actual_shrinkage_kg === null ? null : EsVeNumberFormatter::format((string) $order->actual_shrinkage_kg, 3),
            'voidReason' => $order->void_reason === null ? null : (string) $order->void_reason,
            'inputCostMain' => $inputCostMain,
            'inputCostSecondary' => $inputCostSecondary,
            'inputCostRate' => $inputCost['rate'],
            'thresholdPercent' => EsVeNumberFormatter::format($threshold, 2),
            'registeredKg' => $registeredKg,
            'weighedCount' => $weighedCount,
            'totalCount' => count($lines),
            'registeredBarPercent' => $registeredBarPercent,
            'shrinkageBarPercent' => $shrinkageBarPercent,
            'progressLabel' => "Registrado {$registeredKg} de {$inputWeightKg} kg; {$weighedCount} de ".count($lines)." cortes pesados; merma esperada {$expectedShrinkagePercent} %",
            'lines' => $lines,
        ];
    }

    private static function exceedsDeviationThreshold(?string $deviation, ?string $threshold = null): bool
    {
        return $deviation !== null && bccomp(ltrim($deviation, '-'), $threshold ?? self::deviationThreshold(), 2) > 0;
    }

    /**
     * DEC-05/DEC-06: umbral global configurable, nunca fijo en el código.
     */
    private static function deviationThreshold(): string
    {
        return app(CompanySettings::class)->deviationThresholdPercent();
    }
}
