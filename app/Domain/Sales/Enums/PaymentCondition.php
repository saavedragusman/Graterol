<?php

declare(strict_types=1);

namespace App\Domain\Sales\Enums;

/**
 * BR-29: condición de pago de una venta (contado o crédito).
 */
enum PaymentCondition: string
{
    case Cash = 'cash';
    case Credit = 'credit';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Contado',
            self::Credit => 'Crédito',
        };
    }
}
