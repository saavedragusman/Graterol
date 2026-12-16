<?php

declare(strict_types=1);

namespace App\Domain\Reports\Data;

/**
 * Presets de período de los reportes (DEC-05). Todos se resuelven en
 * America/Caracas: «hoy» es el día local de la oficina, no el día UTC.
 */
enum ReportPeriod: string
{
    case Today = 'today';
    case Last7Days = 'last-7-days';
    case ThisMonth = 'this-month';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::Today => 'Hoy',
            self::Last7Days => 'Últimos 7 días',
            self::ThisMonth => 'Este mes',
            self::Custom => 'Rango personalizado',
        };
    }

    /**
     * @return list<self>
     */
    public static function presets(): array
    {
        return [self::Today, self::Last7Days, self::ThisMonth, self::Custom];
    }
}
