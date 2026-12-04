<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Settings\Models\PaymentMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * BR-30 / BR-31 / BR-34 (DEC-02): abono de cliente registrado en oficina, fuera de caja POS.
 *
 * @property CustomerPaymentStatus $status
 * @property CarbonImmutable $exchange_rate_date
 * @property CarbonImmutable $paid_at
 * @property ?CarbonImmutable $voided_at
 */
class CustomerPayment extends Model
{
    protected $fillable = [
        'code',
        'customer_id',
        'payment_method_id',
        'user_id',
        'status',
        'currency',
        'amount',
        'exchange_rate',
        'exchange_rate_date',
        'amount_usd',
        'amount_ves',
        'reference',
        'notes',
        'paid_at',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => CustomerPaymentStatus::class,
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:2',
            'exchange_rate_date' => 'immutable_date',
            'amount_usd' => 'decimal:2',
            'amount_ves' => 'decimal:2',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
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

    /** @return HasMany<CustomerPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerPaymentAllocation::class);
    }
}
