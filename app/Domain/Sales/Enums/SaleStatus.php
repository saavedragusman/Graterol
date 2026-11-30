<?php

declare(strict_types=1);

namespace App\Domain\Sales\Enums;

/**
 * C12: una venta confirmada no se edita; solo se anula (`voided`).
 */
enum SaleStatus: string
{
    case Confirmed = 'confirmed';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmada',
            self::Voided => 'Anulada',
        };
    }
}
