<?php

declare(strict_types=1);

namespace App\Domain\Sales\Enums;

/**
 * BR-23: consumidor final con cédula; contribuyente con RIF y razón social.
 */
enum CustomerType: string
{
    case FinalConsumer = 'final_consumer';
    case Taxpayer = 'taxpayer';

    public function label(): string
    {
        return match ($this) {
            self::FinalConsumer => 'Consumidor final',
            self::Taxpayer => 'Contribuyente',
        };
    }
}
