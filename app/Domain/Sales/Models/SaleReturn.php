<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * DEC-09 (A): documento de devolución parcial o total de una venta (sales.return, C15).
 *
 * @property CarbonImmutable $returned_at
 */
class SaleReturn extends Model
{
    protected $fillable = [
        'sale_id',
        'user_id',
        'reason',
        'total_ves',
        'total_usd',
        'exchange_rate',
        'returned_at',
    ];

    protected function casts(): array
    {
        return [
            'total_ves' => 'decimal:2',
            'total_usd' => 'decimal:2',
            'exchange_rate' => 'decimal:2',
            'returned_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<SaleReturnLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class);
    }
}
