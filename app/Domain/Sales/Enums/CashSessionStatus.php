<?php

declare(strict_types=1);

namespace App\Domain\Sales\Enums;

/**
 * BR-21 / C12: estados de sesión de caja; al cerrar no se edita.
 */
enum CashSessionStatus: string
{
    case Open = 'open';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Abierta',
            self::Closed => 'Cerrada',
        };
    }
}
