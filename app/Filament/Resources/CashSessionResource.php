<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\CashSessionCount;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\PermissionKey;
use App\Filament\Resources\CashSessionResource\Pages\ListCashSessions;
use App\Filament\Resources\CashSessionResource\Pages\ViewCashSession;
use App\Models\User;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * M5 (BR-21, C12, DEC-08): consulta de sesiones de caja y cierre desde oficina.
 * Las sesiones se abren desde el POS; aquí se audita el cuadre por método de pago
 * (fondo inicial + pagos recibidos − vueltos entregados vs contado y diferencia)
 * y, con permiso pos.close-own o pos.close-any, se cierra una sesión abierta.
 * Autorización: CashSessionPolicy.
 */
class CashSessionResource extends Resource
{
    protected static ?string $model = CashSession::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?string $modelLabel = 'sesión de caja';

    protected static ?string $pluralModelLabel = 'sesiones de caja';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Sesiones de caja';

    /** C12: la apertura de caja ocurre en el POS. */
    public static function canCreate(): bool
    {
        return false;
    }

    /** C12: una sesión de caja no se edita directamente; se cierra vía CloseCashSessionAction. */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** C12: una sesión de caja nunca se elimina. */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * C14: cajeros sin sales.view ni pos.close-any solo listan sus propias sesiones.
     *
     * @return Builder<CashSession>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<CashSession> $query */
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (
            $user instanceof User
            && ! $user->hasPermission(PermissionKey::SalesView->value)
            && ! $user->hasPermission(PermissionKey::PosCloseAny->value)
        ) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            ViewEntry::make('detail')
                ->view('filament.sales.cash-session-detail')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'closedByUser'])->withCount('sales'))
            ->columns([
                TextColumn::make('id')
                    ->label('Sesión')
                    ->formatStateUsing(fn (int $state): string => '#'.$state)
                    ->sortable()
                    ->extraAttributes(['class' => 'tabular-nums font-semibold']),
                TextColumn::make('user.name')
                    ->label('Cajero')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('opened_at')
                    ->label('Apertura')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof CarbonInterface ? SaleResource::formatDateTime($state) : '—')
                    ->sortable(),
                TextColumn::make('closed_at')
                    ->label('Cierre')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof CarbonInterface ? SaleResource::formatDateTime($state) : 'En curso')
                    ->sortable(),
                TextColumn::make('sales_count')
                    ->label('Ventas')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (CashSessionStatus $state): string => $state->label())
                    ->color(fn (CashSessionStatus $state): string => $state === CashSessionStatus::Open ? 'accent' : 'success'),
                TextColumn::make('closedByUser.name')
                    ->label('Cerrada por')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        CashSessionStatus::Open->value => CashSessionStatus::Open->label(),
                        CashSessionStatus::Closed->value => CashSessionStatus::Closed->label(),
                    ]),
            ])
            ->defaultSort('opened_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashSessions::route('/'),
            'view' => ViewCashSession::route('/{record}'),
        ];
    }

    /**
     * Datos de presentación del cuadre por método de pago (BR-21, C9, C12).
     *
     * @return array<string, mixed>
     */
    public static function detailViewData(CashSession $session): array
    {
        $session->loadMissing(['user', 'closedByUser', 'counts.paymentMethod']);

        $calculatedRows = app(CashSessionExpectedCalculator::class)->calculate($session);
        /** @var array<int, array<string, mixed>> $calcByMethod */
        $calcByMethod = [];
        foreach ($calculatedRows as $calcRow) {
            $calcByMethod[$calcRow['payment_method_id']] = $calcRow;
        }

        /** @var array<int, CashSessionCount> $persistedByMethod */
        $persistedByMethod = $session->counts->keyBy('payment_method_id')->all();

        $rows = [];
        $hasDifference = false;
        $isClosed = ! $session->isOpen();

        if ($isClosed && $persistedByMethod !== []) {
            foreach ($session->counts as $count) {
                /** @var CashSessionCount $count */
                $currency = (string) $count->currency;
                $calc = $calcByMethod[$count->payment_method_id] ?? null;

                $diffRaw = $count->difference_amount === null ? '0.00' : (string) $count->difference_amount;
                $diffMoney = Money::fromString($diffRaw);
                $diffSign = $diffMoney->compareTo(Money::zero());

                if ($diffSign !== 0) {
                    $hasDifference = true;
                }

                $rows[] = [
                    'methodName' => $count->paymentMethod !== null ? $count->paymentMethod->name : 'Método #'.$count->payment_method_id,
                    'currency' => $currency,
                    'openingFormatted' => Money::display((string) $count->opening_amount, $currency),
                    'paymentsInFormatted' => Money::display((string) ($calc['payments_in'] ?? '0.00'), $currency),
                    'changeOutFormatted' => Money::display((string) ($calc['change_out'] ?? '0.00'), $currency),
                    'expectedFormatted' => Money::display((string) $count->expected_amount, $currency),
                    'countedFormatted' => $count->counted_amount !== null ? Money::display((string) $count->counted_amount, $currency) : '—',
                    'differenceFormatted' => $count->difference_amount !== null ? Money::display($diffRaw, $currency) : '—',
                    'differenceStatus' => $diffSign === 0 ? 'exact' : ($diffSign > 0 ? 'over' : 'short'),
                ];
            }
        } else {
            foreach ($calculatedRows as $calc) {
                $currency = $calc['currency'];
                $rows[] = [
                    'methodName' => $calc['name'],
                    'currency' => $currency,
                    'openingFormatted' => Money::display($calc['opening_amount'], $currency),
                    'paymentsInFormatted' => Money::display($calc['payments_in'], $currency),
                    'changeOutFormatted' => Money::display($calc['change_out'], $currency),
                    'expectedFormatted' => Money::display($calc['expected_amount'], $currency),
                    'countedFormatted' => null,
                    'differenceFormatted' => null,
                    'differenceStatus' => 'pending',
                ];
            }
        }

        $confirmedSalesCount = $session->sales()->where('status', SaleStatus::Confirmed->value)->count();
        $voidedSalesCount = $session->sales()->where('status', SaleStatus::Voided->value)->count();

        return [
            'id' => $session->id,
            'statusValue' => $session->status->value,
            'statusLabel' => $session->status->label(),
            'isClosed' => $isClosed,
            'cashierName' => $session->user !== null ? $session->user->name : '—',
            'openedAt' => SaleResource::formatDateTime($session->opened_at),
            'closedAt' => $session->closed_at !== null ? SaleResource::formatDateTime($session->closed_at) : null,
            'closedByName' => $session->closedByUser?->name,
            'notes' => $session->notes,
            'confirmedSalesCount' => $confirmedSalesCount,
            'voidedSalesCount' => $voidedSalesCount,
            'hasDifference' => $hasDifference,
            'rows' => $rows,
        ];
    }
}
