<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Settings\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BR-21: saldo inicial, esperado, contado y diferencia por método de pago en una sesión de caja.
 */
class CashSessionCount extends Model
{
    protected $fillable = [
        'cash_session_id',
        'payment_method_id',
        'currency',
        'opening_amount',
        'expected_amount',
        'counted_amount',
        'difference_amount',
    ];

    protected function casts(): array
    {
        return [
            'opening_amount' => 'decimal:2',
            'expected_amount' => 'decimal:2',
            'counted_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<CashSession, $this> */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }
}
