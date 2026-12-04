<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Settings\Models\PaymentMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * BR-18 a BR-26 / BR-29 a BR-35: venta confirmada en el POS (inmutable según C12; se corrige por anulación o devolución).
 *
 * @property PaymentCondition $payment_condition
 * @property SaleStatus $status
 * @property ?CarbonImmutable $exchange_rate_date
 * @property ?CarbonImmutable $credit_due_at
 * @property CarbonImmutable $sold_at
 * @property ?CarbonImmutable $synced_at
 * @property ?CarbonImmutable $voided_at
 * @property ?array<int, array<string, mixed>> $tax_breakdown
 * @property ?array<string, mixed> $sync_discrepancy_details
 */
class Sale extends Model
{
    protected $fillable = [
        'code',
        'client_uuid',
        'cash_session_id',
        'user_id',
        'customer_id',
        'price_list',
        'payment_condition',
        'status',
        'currency',
        'exchange_rate',
        'exchange_rate_date',
        'exempt_subtotal_ves',
        'exempt_subtotal_usd',
        'taxable_subtotal_ves',
        'taxable_subtotal_usd',
        'tax_total_ves',
        'tax_total_usd',
        'tax_breakdown',
        'igtf_rate',
        'igtf_base_ves',
        'igtf_amount_ves',
        'igtf_amount_usd',
        'total_ves',
        'total_usd',
        'total_cost',
        'credit_amount_usd',
        'credit_due_at',
        'credit_override_by',
        'credit_override_reason',
        'paid_total_ves',
        'change_amount',
        'change_currency',
        'change_payment_method_id',
        'change_equivalent_ves',
        'change_equivalent_usd',
        'created_offline',
        'sold_at',
        'synced_at',
        'has_sync_discrepancy',
        'sync_discrepancy_details',
        'needs_inventory_adjustment',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'payment_condition' => PaymentCondition::class,
            'status' => SaleStatus::class,
            'exchange_rate' => 'decimal:2',
            'exchange_rate_date' => 'immutable_date',
            'exempt_subtotal_ves' => 'decimal:2',
            'exempt_subtotal_usd' => 'decimal:2',
            'taxable_subtotal_ves' => 'decimal:2',
            'taxable_subtotal_usd' => 'decimal:2',
            'tax_total_ves' => 'decimal:2',
            'tax_total_usd' => 'decimal:2',
            'tax_breakdown' => 'array',
            'igtf_rate' => 'decimal:2',
            'igtf_base_ves' => 'decimal:2',
            'igtf_amount_ves' => 'decimal:2',
            'igtf_amount_usd' => 'decimal:2',
            'total_ves' => 'decimal:2',
            'total_usd' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'credit_amount_usd' => 'decimal:2',
            'credit_due_at' => 'immutable_date',
            'paid_total_ves' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'change_equivalent_ves' => 'decimal:2',
            'change_equivalent_usd' => 'decimal:2',
            'created_offline' => 'boolean',
            'sold_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
            'has_sync_discrepancy' => 'boolean',
            'sync_discrepancy_details' => 'array',
            'needs_inventory_adjustment' => 'boolean',
            'voided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CashSession, $this> */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function voidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creditOverrideByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_override_by');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function changePaymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'change_payment_method_id');
    }

    /** @return HasMany<SaleLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class);
    }

    /** @return HasMany<SalePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    /** @return HasMany<SaleReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    /** @return HasMany<CustomerPaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(CustomerPaymentAllocation::class);
    }

    /** @return HasOne<FiscalDocument, $this> */
    public function fiscalDocument(): HasOne
    {
        return $this->hasOne(FiscalDocument::class)->latestOfMany();
    }

    /** @return HasMany<FiscalDocument, $this> */
    public function fiscalDocuments(): HasMany
    {
        return $this->hasMany(FiscalDocument::class);
    }
}
