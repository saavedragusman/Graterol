<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Settings\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BR-19: pago individual recibido en una venta mixta, con su moneda, tasa y equivalentes.
 */
class SalePayment extends Model
{
    protected $fillable = [
        'sale_id',
        'payment_method_id',
        'currency',
        'amount',
        'exchange_rate',
        'equivalent_ves',
        'equivalent_usd',
        'applies_igtf',
        'reference',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:2',
            'equivalent_ves' => 'decimal:2',
            'equivalent_usd' => 'decimal:2',
            'applies_igtf' => 'boolean',
        ];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }
}
