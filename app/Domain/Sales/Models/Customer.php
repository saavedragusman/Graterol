<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Sales\Enums\CustomerType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * BR-23 / BR-29 (DEC-06 A): clientes con datos fiscales y autorización opcional de crédito.
 *
 * @property CustomerType $type
 * @property bool $credit_authorized
 * @property ?string $credit_limit_usd
 * @property int $credit_term_days
 */
class Customer extends Model
{
    protected $fillable = [
        'type',
        'document_id',
        'name',
        'phone',
        'address',
        'is_active',
        'credit_authorized',
        'credit_limit_usd',
        'credit_term_days',
    ];

    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'is_active' => 'boolean',
            'credit_authorized' => 'boolean',
            'credit_limit_usd' => 'decimal:2',
            'credit_term_days' => 'integer',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /** @return HasMany<CustomerPayment, $this> */
    public function customerPayments(): HasMany
    {
        return $this->hasMany(CustomerPayment::class);
    }
}
