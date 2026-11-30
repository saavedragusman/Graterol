<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * BR-25 (registered / voided) y base para estados de Fase 2 BR-27.
 */
enum FiscalDocumentStatus: string
{
    case Registered = 'registered';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Registrada',
            self::Voided => 'Anulada',
        };
    }
}
