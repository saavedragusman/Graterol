<?php

declare(strict_types=1);

namespace App\Support\Formatting;

final class EsVeNumberFormatter
{
    public static function format(string $decimalValue, int $scale, ?int $minScale = null): string
    {
        $negative = str_starts_with($decimalValue, '-');
        $unsigned = ltrim($decimalValue, '-');

        [$integer, $decimals] = array_pad(explode('.', $unsigned, 2), 2, '');
        $decimals = str_pad(substr($decimals, 0, $scale), $scale, '0');
        $effectiveMin = $minScale === null ? $scale : max(0, min($minScale, $scale));

        while (strlen($decimals) > $effectiveMin && str_ends_with($decimals, '0')) {
            $decimals = substr($decimals, 0, -1);
        }

        $integer = ltrim($integer, '0') ?: '0';
        $groupedInteger = strrev(implode('.', str_split(strrev($integer), 3)));
        $isZero = $integer === '0' && (int) $decimals === 0;

        return ($negative && ! $isZero ? '-' : '').$groupedInteger.($decimals !== '' ? ','.$decimals : '');
    }

    /**
     * Presentación de pesos en kg: 2 decimales cuando el tercero es 0; 3 cuando no lo es.
     */
    public static function formatKg(string $decimalValue): string
    {
        return self::format($decimalValue, 3, 2);
    }
}
