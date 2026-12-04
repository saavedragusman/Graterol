<?php

declare(strict_types=1);

namespace App\Domain\Sales\Enums;

/**
 * C12: los abonos confirmados no se editan ni eliminan; solo se anulan con auditoría.
 */
enum CustomerPaymentStatus: string
{
    case Confirmed = 'confirmed';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmado',
            self::Voided => 'Anulado',
        };
    }
}
