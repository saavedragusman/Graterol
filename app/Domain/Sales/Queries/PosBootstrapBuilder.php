<?php

declare(strict_types=1);

namespace App\Domain\Sales\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Inventory\Actions\ConsumeStockFefoAction;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Support\DisplayTimezone;
use Illuminate\Support\Facades\Gate;

/**
 * Construye el snapshot completo que alimenta tanto el render inicial de `/pos`
 * como la caché local en IndexedDB para operar sin conexión (BR-26).
 */
class PosBootstrapBuilder
{
    public function __construct(
        private readonly CompanySettings $settings,
        private readonly StockBalance $stock,
        private readonly CashSessionExpectedCalculator $expectedCalculator,
        private readonly CustomerReceivablesQuery $receivables = new CustomerReceivablesQuery,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $rate = ExchangeRate::current();
        $products = Product::query()
            ->with('prices')
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $catalog = $products->map(function (Product $product): array {
            $detail = $product->prices->firstWhere('price_list', PriceList::Detail->value);
            $wholesale = $product->prices->firstWhere('price_list', PriceList::Wholesale->value);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'plu_code' => $product->plu_code,
                'image_url' => $product->imageUrl(),
                'unit' => $product->unit->value,
                'category' => $product->product_category->value,
                'tax_rate' => (string) $product->tax_rate,
                'is_tax_exempt' => $product->is_tax_exempt,
                'stock' => $this->stock->forProduct($product->id),
                'prices' => [
                    'detail' => $detail !== null ? [
                        'amount' => (string) $detail->amount,
                        'currency' => (string) $detail->currency,
                    ] : null,
                    'wholesale' => $wholesale !== null ? [
                        'amount' => (string) $wholesale->amount,
                        'currency' => (string) $wholesale->currency,
                    ] : null,
                ],
            ];
        })->filter(fn (array $item): bool => $item['prices']['detail'] !== null)->values()->all();

        $paymentMethods = PaymentMethod::active()
            ->get()
            ->map(fn (PaymentMethod $m): array => [
                'id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'currency' => $m->currency,
                'is_cash' => $m->is_cash,
                'requires_reference' => $m->requires_reference,
                'applies_igtf' => $m->applies_igtf,
                'icon' => $m->icon,
            ])
            ->values()
            ->all();

        $customerModels = Customer::active()
            ->orderBy('name')
            ->limit(250)
            ->get();

        $receivableSummaries = $this->receivables->summaryForCustomers(
            $customerModels->pluck('id')->all()
        );

        $customers = $customerModels
            ->map(function (Customer $c) use ($receivableSummaries): array {
                $summary = $receivableSummaries[$c->id] ?? [
                    'balance_usd' => '0.00',
                    'overdue_usd' => '0.00',
                    'overdue_count' => 0,
                ];

                return [
                    'id' => $c->id,
                    'type' => $c->type->value,
                    'document_id' => $c->document_id,
                    'name' => $c->name,
                    'phone' => $c->phone,
                    'address' => $c->address,
                    'credit_authorized' => (bool) $c->credit_authorized,
                    'credit_limit_usd' => $c->credit_limit_usd !== null ? (string) $c->credit_limit_usd : null,
                    'credit_term_days' => (int) $c->credit_term_days,
                    'credit_balance_usd' => $summary['balance_usd'],
                    'overdue_amount_usd' => $summary['overdue_usd'],
                    'overdue_count' => $summary['overdue_count'],
                ];
            })
            ->values()
            ->all();

        $openSession = CashSession::query()
            ->where('user_id', $user->id)
            ->where('status', CashSessionStatus::Open->value)
            ->first();

        $sessionPayload = null;
        $sessionSales = [];

        if ($openSession !== null) {
            $sessionPayload = [
                'id' => $openSession->id,
                'status' => $openSession->status->value,
                'opened_at' => $openSession->opened_at->toIso8601String(),
                'expected' => $this->expectedCalculator->calculate($openSession),
            ];

            $sessionSales = Sale::query()
                ->with(['lines', 'payments.paymentMethod', 'customer', 'fiscalDocument', 'user'])
                ->where('cash_session_id', $openSession->id)
                ->orderByDesc('sold_at')
                ->limit(50)
                ->get()
                ->map(fn (Sale $sale): array => self::serializeSale($sale))
                ->values()
                ->all();
        }

        // BR-25 + BR-26: últimos números usados para advertencia local offline (factura y control).
        $recentFiscalDocs = FiscalDocument::query()
            ->where('status', FiscalDocumentStatus::Registered->value)
            ->orderByDesc('id')
            ->limit(500)
            ->get(['invoice_number', 'control_number']);

        $usedInvoiceNumbers = $recentFiscalDocs
            ->pluck('invoice_number')
            ->unique()
            ->values()
            ->all();

        $usedControlNumbers = $recentFiscalDocs
            ->pluck('control_number')
            ->unique()
            ->values()
            ->all();

        return [
            'snapshot_at' => now()->utc()->toIso8601String(),
            'company' => [
                'name' => $this->settings->name(),
                'rif' => $this->settings->rif(),
                'fiscal_address' => $this->settings->fiscalAddress(),
                'logo_url' => $this->settings->logoUrl(),
            ],
            'settings' => [
                'igtf_enabled' => $this->settings->igtfEnabled(),
                'igtf_rate' => $this->settings->igtfRate(),
                'scale_ean13_prefix' => $this->settings->scaleEan13Prefix(),
                'require_manual_invoice' => $this->settings->requireManualInvoiceOnSale(),
                'allow_sale_without_stock' => strtolower(trim(Setting::valueFor(ConsumeStockFefoAction::ALLOW_SALE_WITHOUT_STOCK, 'false'))) === 'true',
                'default_currency' => $this->settings->defaultCurrency(),
            ],
            'exchange_rate' => $rate !== null ? [
                'rate' => (string) $rate->rate,
                'effective_at' => $rate->effective_at->toIso8601String(),
                'date' => $rate->effective_at->copy()->setTimezone(DisplayTimezone::CARACAS)->toDateString(),
            ] : null,
            'products' => $catalog,
            'payment_methods' => $paymentMethods,
            'customers' => $customers,
            'permissions' => [
                'can_sell_credit' => $user->hasPermission(PermissionKey::SalesCreditSell->value),
                'can_override_credit' => $user->hasPermission(PermissionKey::SalesCreditOverride->value),
                'can_manage_rates' => Gate::forUser($user)->allows('create', ExchangeRate::class),
            ],
            'cash_session' => $sessionPayload,
            'session_sales' => $sessionSales,
            'used_invoice_numbers' => $usedInvoiceNumbers,
            'used_control_numbers' => $usedControlNumbers,
        ];
    }

    /**
     * Serializa una venta lista para recibo visual (BR-22) e historial del turno.
     *
     * @return array<string, mixed>
     */
    public static function serializeSale(Sale $sale): array
    {
        return [
            'id' => $sale->id,
            'code' => $sale->code,
            'client_uuid' => $sale->client_uuid,
            'status' => $sale->status->value,
            'price_list' => $sale->price_list,
            'payment_condition' => $sale->payment_condition->value,
            'credit_amount_usd' => (string) $sale->credit_amount_usd,
            'credit_due_at' => $sale->credit_due_at?->toDateString(),
            'exchange_rate' => (string) $sale->exchange_rate,
            'exchange_rate_date' => $sale->exchange_rate_date?->toDateString(),
            'exempt_subtotal_ves' => (string) $sale->exempt_subtotal_ves,
            'exempt_subtotal_usd' => (string) $sale->exempt_subtotal_usd,
            'taxable_subtotal_ves' => (string) $sale->taxable_subtotal_ves,
            'taxable_subtotal_usd' => (string) $sale->taxable_subtotal_usd,
            'tax_total_ves' => (string) $sale->tax_total_ves,
            'tax_total_usd' => (string) $sale->tax_total_usd,
            'tax_breakdown' => $sale->tax_breakdown ?? [],
            'igtf_rate' => (string) $sale->igtf_rate,
            'igtf_base_ves' => (string) $sale->igtf_base_ves,
            'igtf_amount_ves' => (string) $sale->igtf_amount_ves,
            'igtf_amount_usd' => (string) $sale->igtf_amount_usd,
            'total_ves' => (string) $sale->total_ves,
            'total_usd' => (string) $sale->total_usd,
            'paid_total_ves' => (string) $sale->paid_total_ves,
            'change_amount' => (string) $sale->change_amount,
            'change_currency' => $sale->change_currency,
            'change_equivalent_ves' => (string) $sale->change_equivalent_ves,
            'change_equivalent_usd' => (string) $sale->change_equivalent_usd,
            'created_offline' => $sale->created_offline,
            'has_sync_discrepancy' => $sale->has_sync_discrepancy,
            'sync_discrepancy_details' => $sale->sync_discrepancy_details,
            'needs_inventory_adjustment' => $sale->needs_inventory_adjustment,
            'sold_at' => $sale->sold_at->toIso8601String(),
            'cashier_name' => $sale->user !== null ? $sale->user->name : 'Cajero',
            'customer' => $sale->customer !== null ? [
                'id' => $sale->customer->id,
                'type' => $sale->customer->type->value,
                'document_id' => $sale->customer->document_id,
                'name' => $sale->customer->name,
                'address' => $sale->customer->address,
            ] : null,
            'fiscal_document' => $sale->fiscalDocument !== null ? [
                'id' => $sale->fiscalDocument->id,
                'invoice_number' => $sale->fiscalDocument->invoice_number,
                'control_number' => $sale->fiscalDocument->control_number,
                'is_duplicate_number' => $sale->fiscalDocument->is_duplicate_number,
                'is_contingency' => $sale->fiscalDocument->is_contingency,
                'status' => $sale->fiscalDocument->status->value,
            ] : null,
            'lines' => $sale->lines->map(fn ($line): array => [
                'id' => $line->id,
                'product_id' => $line->product_id,
                'name' => $line->product_name_snapshot,
                'unit' => $line->unit->value,
                'quantity' => (string) $line->quantity,
                'unit_price_usd' => (string) $line->unit_price_usd,
                'unit_price_ves' => (string) $line->unit_price_ves,
                'tax_rate' => (string) $line->tax_rate,
                'is_tax_exempt' => $line->is_tax_exempt,
                'line_subtotal_ves' => (string) $line->line_subtotal_ves,
                'line_subtotal_usd' => (string) $line->line_subtotal_usd,
            ])->values()->all(),
            'payments' => $sale->payments->map(fn ($p): array => [
                'id' => $p->id,
                'payment_method_id' => $p->payment_method_id,
                'payment_method_name' => $p->paymentMethod !== null ? $p->paymentMethod->name : '',
                'currency' => $p->currency,
                'amount' => (string) $p->amount,
                'equivalent_ves' => (string) $p->equivalent_ves,
                'equivalent_usd' => (string) $p->equivalent_usd,
                'reference' => $p->reference,
            ])->values()->all(),
        ];
    }
}
