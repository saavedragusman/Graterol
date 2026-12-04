<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\Unit;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SalePayment;
use App\Domain\Sales\Models\SaleReturn;
use App\Domain\Sales\Models\SaleReturnLine;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\PermissionKey;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Filament\Resources\SaleResource\Pages\ViewSale;
use App\Models\User;
use App\Support\DisplayTimezone;
use App\Support\Formatting\EsVeNumberFormatter;
use App\Support\ValueObjects\Money;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * M5 (BR-18 a BR-26, C12): consulta de ventas en oficina en modo solo lectura.
 * Las ventas solo se crean desde el POS; en oficina se consulta el desglose fiscal,
 * pagos, vuelto, alertas offline y se ejecutan las Actions de factura manual,
 * devolución (sales.return) y anulación (sales.void).
 * Autorización: SalePolicy (sales.view / pos.sell para ventas propias).
 */
class SaleResource extends Resource
{
    protected static ?string $model = Sale::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?string $modelLabel = 'venta';

    protected static ?string $pluralModelLabel = 'ventas';

    // Filament capitaliza cada palabra del plural; la etiqueta del menú va en español normal.
    protected static ?string $navigationLabel = 'Ventas';

    protected static ?string $recordTitleAttribute = 'code';

    /** C12: las ventas se registran únicamente desde el POS. */
    public static function canCreate(): bool
    {
        return false;
    }

    /** C12: una venta confirmada no se edita. */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** C12: una venta no se elimina; se anula con auditoría. */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * C14: usuarios sin sales.view solo ven sus propias ventas (coherente con SalePolicy::view).
     *
     * @return Builder<Sale>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Sale> $query */
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if ($user instanceof User && ! $user->hasPermission(PermissionKey::SalesView->value)) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            ViewEntry::make('detail')
                ->view('filament.sales.sale-detail')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['customer', 'user', 'fiscalDocument']))
            ->columns([
                TextColumn::make('code')
                    ->label('Código')
                    ->searchable()
                    ->sortable()
                    ->extraAttributes(['class' => 'tabular-nums font-semibold']),
                TextColumn::make('sold_at')
                    ->label('Fecha y hora')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof CarbonInterface ? self::formatDateTime($state) : '—')
                    ->sortable(),
                TextColumn::make('customer.name')
                    ->label('Cliente')
                    ->placeholder('Consumidor final')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label('Cajero')
                    ->sortable(),
                TextColumn::make('total_ves')
                    ->label('Total')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->formatStateUsing(fn (?string $state): string => Money::display($state, 'VES'))
                    ->description(fn (Sale $record): string => Money::display((string) $record->total_usd, 'USD')
                        .' · tasa '.EsVeNumberFormatter::format((string) $record->exchange_rate, 2)),
                TextColumn::make('fiscalDocument.invoice_number')
                    ->label('Factura manual')
                    ->placeholder('Sin factura')
                    ->badge()
                    ->color(fn (Sale $record): string => $record->fiscalDocument?->is_duplicate_number ? 'warning' : 'gray'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (SaleStatus $state): string => $state->label())
                    ->color(fn (SaleStatus $state): string => $state === SaleStatus::Confirmed ? 'success' : 'danger'),
                TextColumn::make('payment_condition')
                    ->label('Condición')
                    ->badge()
                    ->formatStateUsing(fn (PaymentCondition $state): string => $state->label())
                    ->color(fn (PaymentCondition $state): string => $state === PaymentCondition::Credit ? 'warning' : 'gray'),
                TextColumn::make('alerts')
                    ->label('Alertas')
                    ->badge()
                    ->state(function (Sale $record): array {
                        $badges = [];

                        if ($record->has_sync_discrepancy) {
                            $badges[] = 'Diferencia registrada';
                        }

                        if ($record->needs_inventory_adjustment) {
                            $badges[] = 'Ajuste de inventario pendiente';
                        }

                        return $badges;
                    })
                    ->color(fn (string $state): string => $state === 'Diferencia registrada' ? 'warning' : 'danger')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        SaleStatus::Confirmed->value => SaleStatus::Confirmed->label(),
                        SaleStatus::Voided->value => SaleStatus::Voided->label(),
                    ]),
                SelectFilter::make('payment_condition')
                    ->label('Condición de pago')
                    ->options([
                        PaymentCondition::Cash->value => PaymentCondition::Cash->label(),
                        PaymentCondition::Credit->value => PaymentCondition::Credit->label(),
                    ]),
                TernaryFilter::make('has_sync_discrepancy')->label('Diferencia registrada'),
                TernaryFilter::make('needs_inventory_adjustment')->label('Ajuste de inventario pendiente'),
                TernaryFilter::make('created_offline')->label('Creada sin conexión'),
            ])
            ->defaultSort('sold_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSales::route('/'),
            'view' => ViewSale::route('/{record}'),
        ];
    }

    /** Fecha y hora en America/Caracas en formato 12 h («d/m/Y g:i a. m.», C13). */
    public static function formatDateTime(?CarbonInterface $at): string
    {
        if ($at === null) {
            return '—';
        }

        $caracas = $at->copy()->setTimezone(DisplayTimezone::CARACAS);

        return $caracas->format('d/m/Y g:i').' '.($caracas->format('A') === 'AM' ? 'a. m.' : 'p. m.');
    }

    /**
     * Datos de presentación para la vista de detalle de venta (BR-19 a BR-26, C9, C13).
     *
     * @return array<string, mixed>
     */
    public static function detailViewData(Sale $sale): array
    {
        $sale->loadMissing([
            'customer',
            'user',
            'voidedByUser',
            'creditOverrideByUser',
            'cashSession',
            'changePaymentMethod',
            'lines.product',
            'payments.paymentMethod',
            'paymentAllocations.payment',
            'fiscalDocument.registeredByUser',
            'returns.user',
            'returns.lines.product',
            'returns.lines.saleLine',
        ]);

        $lines = [];
        foreach ($sale->lines as $line) {
            /** @var SaleLine $line */
            $isPiece = $line->unit === Unit::Piece;
            $qtyFormatted = $isPiece
                ? EsVeNumberFormatter::format((string) $line->quantity, 0).' und'
                : EsVeNumberFormatter::format((string) $line->quantity, 3).' kg';

            $rateStr = (string) $line->tax_rate;
            $rateShort = str_ends_with($rateStr, '.00')
                ? substr($rateStr, 0, -3)
                : EsVeNumberFormatter::format($rateStr, 2);

            $lines[] = [
                'productName' => (string) $line->product_name_snapshot,
                'quantityFormatted' => $qtyFormatted,
                'isTaxExempt' => $line->is_tax_exempt,
                'taxLabel' => $line->is_tax_exempt ? '(E) Exento' : "IVA {$rateShort} %",
                'unitPriceUsd' => '$ '.EsVeNumberFormatter::format((string) $line->unit_price_usd, 2),
                'unitPriceVes' => 'Bs '.EsVeNumberFormatter::format((string) $line->unit_price_ves, 2),
                'subtotalVes' => Money::display((string) $line->line_subtotal_ves, 'VES'),
                'subtotalUsd' => Money::display((string) $line->line_subtotal_usd, 'USD'),
                'scaleBarcode' => $line->scale_barcode,
            ];
        }

        $taxBreakdown = [];
        foreach ($sale->tax_breakdown ?? [] as $bucket) {
            $bucketRate = (string) ($bucket['rate'] ?? '0.00');
            $rateShort = str_ends_with($bucketRate, '.00')
                ? substr($bucketRate, 0, -3)
                : EsVeNumberFormatter::format($bucketRate, 2);

            $taxBreakdown[] = [
                'rateLabel' => "{$rateShort} %",
                'baseVes' => Money::display((string) ($bucket['base_ves'] ?? '0.00'), 'VES'),
                'baseUsd' => Money::display((string) ($bucket['base_usd'] ?? '0.00'), 'USD'),
                'taxVes' => Money::display((string) ($bucket['tax_ves'] ?? '0.00'), 'VES'),
                'taxUsd' => Money::display((string) ($bucket['tax_usd'] ?? '0.00'), 'USD'),
            ];
        }

        $payments = [];
        foreach ($sale->payments as $payment) {
            /** @var SalePayment $payment */
            $payments[] = [
                'methodName' => $payment->paymentMethod !== null ? $payment->paymentMethod->name : 'Método eliminado',
                'currency' => (string) $payment->currency,
                'amountFormatted' => Money::display((string) $payment->amount, (string) $payment->currency),
                'equivalentVes' => Money::display((string) $payment->equivalent_ves, 'VES'),
                'equivalentUsd' => Money::display((string) $payment->equivalent_usd, 'USD'),
                'appliesIgtf' => $payment->applies_igtf,
                'reference' => $payment->reference,
            ];
        }

        $hasChange = Money::fromString((string) $sale->change_amount)->compareTo(Money::zero()) > 0;
        $hasIgtf = Money::fromString((string) $sale->igtf_amount_ves)->compareTo(Money::zero()) > 0;

        $discrepancyRows = [];
        if ($sale->has_sync_discrepancy && is_array($sale->sync_discrepancy_details)) {
            $details = $sale->sync_discrepancy_details;

            if (isset($details['exchange_rate']) && is_array($details['exchange_rate'])) {
                $discrepancyRows[] = [
                    'label' => 'Tasa BCV',
                    'offline' => EsVeNumberFormatter::format((string) ($details['exchange_rate']['offline'] ?? '0.00'), 2),
                    'server' => EsVeNumberFormatter::format((string) ($details['exchange_rate']['server'] ?? '0.00'), 2),
                ];
            }

            if (isset($details['total_ves']) && is_array($details['total_ves'])) {
                $discrepancyRows[] = [
                    'label' => 'Total en Bs',
                    'offline' => Money::display((string) ($details['total_ves']['offline'] ?? '0.00'), 'VES'),
                    'server' => Money::display((string) ($details['total_ves']['server'] ?? '0.00'), 'VES'),
                ];
            }

            if (isset($details['total_usd']) && is_array($details['total_usd'])) {
                $discrepancyRows[] = [
                    'label' => 'Total en USD',
                    'offline' => Money::display((string) ($details['total_usd']['offline'] ?? '0.00'), 'USD'),
                    'server' => Money::display((string) ($details['total_usd']['server'] ?? '0.00'), 'USD'),
                ];
            }

            if (isset($details['payment_shortfall_ves'])) {
                $discrepancyRows[] = [
                    'label' => 'Diferencia de pago pendiente',
                    'offline' => '—',
                    'server' => Money::display((string) $details['payment_shortfall_ves'], 'VES'),
                ];
            }
        }

        $fiscal = null;
        if ($sale->fiscalDocument !== null) {
            $doc = $sale->fiscalDocument;
            $fiscal = [
                'invoiceNumber' => (string) $doc->invoice_number,
                'controlNumber' => (string) $doc->control_number,
                'typeLabel' => $doc->document_type->label(),
                'statusValue' => $doc->status->value,
                'statusLabel' => $doc->status->label(),
                'isDuplicate' => $doc->is_duplicate_number,
                'isContingency' => $doc->is_contingency,
                'issuedAt' => self::formatDateTime($doc->issued_at),
                'registeredBy' => $doc->registeredByUser !== null ? $doc->registeredByUser->name : '—',
            ];
        }

        $returns = [];
        foreach ($sale->returns as $saleReturn) {
            /** @var SaleReturn $saleReturn */
            $returnLines = [];
            foreach ($saleReturn->lines as $returnLine) {
                /** @var SaleReturnLine $returnLine */
                $unit = $returnLine->saleLine !== null ? $returnLine->saleLine->unit : Unit::Kilogram;
                $qtyLabel = $unit === Unit::Piece
                    ? EsVeNumberFormatter::format((string) $returnLine->quantity, 0).' und'
                    : EsVeNumberFormatter::format((string) $returnLine->quantity, 3).' kg';

                $productName = $returnLine->saleLine !== null
                    ? $returnLine->saleLine->product_name_snapshot
                    : ($returnLine->product !== null ? $returnLine->product->name : '—');

                $returnLines[] = [
                    'productName' => $productName,
                    'quantityFormatted' => $qtyLabel,
                    'restock' => $returnLine->restock,
                    'amountVes' => Money::display((string) $returnLine->amount_ves, 'VES'),
                    'amountUsd' => Money::display((string) $returnLine->amount_usd, 'USD'),
                ];
            }

            $returns[] = [
                'returnedAt' => self::formatDateTime($saleReturn->returned_at),
                'userName' => $saleReturn->user !== null ? $saleReturn->user->name : '—',
                'reason' => (string) $saleReturn->reason,
                'totalVes' => Money::display((string) $saleReturn->total_ves, 'VES'),
                'totalUsd' => Money::display((string) $saleReturn->total_usd, 'USD'),
                'lines' => $returnLines,
            ];
        }

        $igtfRateStr = (string) $sale->igtf_rate;
        $igtfRateShort = str_ends_with($igtfRateStr, '.00')
            ? substr($igtfRateStr, 0, -3)
            : EsVeNumberFormatter::format($igtfRateStr, 2);

        return [
            'code' => (string) $sale->code,
            'statusValue' => $sale->status->value,
            'statusLabel' => $sale->status->label(),
            'soldAt' => self::formatDateTime($sale->sold_at),
            'syncedAt' => $sale->synced_at !== null ? self::formatDateTime($sale->synced_at) : null,
            'createdOffline' => $sale->created_offline,
            'cashierName' => $sale->user !== null ? $sale->user->name : '—',
            'cashSessionId' => $sale->cash_session_id,
            'priceListLabel' => $sale->price_list === PriceList::Wholesale->value ? 'Mayor' : 'Detal',
            'customerName' => $sale->customer !== null ? $sale->customer->name : 'Consumidor final',
            'customerDocument' => $sale->customer?->document_id,
            'customerTypeLabel' => $sale->customer?->type->label(),
            'exchangeRate' => EsVeNumberFormatter::format((string) $sale->exchange_rate, 2),
            'exemptSubtotalVes' => Money::display((string) $sale->exempt_subtotal_ves, 'VES'),
            'exemptSubtotalUsd' => Money::display((string) $sale->exempt_subtotal_usd, 'USD'),
            'taxableSubtotalVes' => Money::display((string) $sale->taxable_subtotal_ves, 'VES'),
            'taxableSubtotalUsd' => Money::display((string) $sale->taxable_subtotal_usd, 'USD'),
            'taxTotalVes' => Money::display((string) $sale->tax_total_ves, 'VES'),
            'taxTotalUsd' => Money::display((string) $sale->tax_total_usd, 'USD'),
            'taxBreakdown' => $taxBreakdown,
            'hasIgtf' => $hasIgtf,
            'igtfRateLabel' => "{$igtfRateShort} %",
            'igtfBaseVes' => Money::display((string) $sale->igtf_base_ves, 'VES'),
            'igtfAmountVes' => Money::display((string) $sale->igtf_amount_ves, 'VES'),
            'igtfAmountUsd' => Money::display((string) $sale->igtf_amount_usd, 'USD'),
            'totalVes' => Money::display((string) $sale->total_ves, 'VES'),
            'totalUsd' => Money::display((string) $sale->total_usd, 'USD'),
            'paidTotalVes' => Money::display((string) $sale->paid_total_ves, 'VES'),
            'hasChange' => $hasChange,
            'changeAmount' => $hasChange ? Money::display((string) $sale->change_amount, (string) ($sale->change_currency ?? 'VES')) : null,
            'changeMethodName' => $sale->changePaymentMethod?->name,
            'changeEquivalentVes' => Money::display((string) $sale->change_equivalent_ves, 'VES'),
            'changeEquivalentUsd' => Money::display((string) $sale->change_equivalent_usd, 'USD'),
            'hasSyncDiscrepancy' => $sale->has_sync_discrepancy,
            'discrepancyRows' => $discrepancyRows,
            'needsInventoryAdjustment' => $sale->needs_inventory_adjustment,
            'voidReason' => $sale->void_reason,
            'voidedAt' => $sale->voided_at !== null ? self::formatDateTime($sale->voided_at) : null,
            'voidedBy' => $sale->voidedByUser?->name,
            'lines' => $lines,
            'payments' => $payments,
            'fiscal' => $fiscal,
            'returns' => $returns,
            'isCredit' => $sale->payment_condition === PaymentCondition::Credit,
            'paymentConditionLabel' => $sale->payment_condition->label(),
            'creditAmountUsd' => Money::display((string) $sale->credit_amount_usd, 'USD'),
            'creditPendingUsd' => $sale->payment_condition === PaymentCondition::Credit
                ? Money::display(app(CustomerReceivablesQuery::class)->pendingForSale($sale)->toInternalString(), 'USD')
                : null,
            'creditDueAt' => $sale->credit_due_at?->format('d/m/Y'),
            'creditOverrideBy' => $sale->creditOverrideByUser?->name,
            'creditOverrideReason' => $sale->credit_override_reason,
            'customerStatementUrl' => $sale->customer_id !== null
                ? CustomerResource::getUrl('statement', ['record' => $sale->customer_id])
                : null,
        ];
    }
}
