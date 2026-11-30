<?php

declare(strict_types=1);

namespace App\Domain\Sales\Services;

use App\Domain\Sales\Data\ParsedScaleBarcode;
use App\Support\ValueObjects\DecimalScale;
use BcMath\Number;
use InvalidArgumentException;

/**
 * BR-18 (DEC-02 A): decodificador de etiquetas EAN-13 de balanza por peso.
 * Formato estándar: PP CCCCC WWWWW D (2 prefijo + 5 PLU + 5 gramos + 1 dígito verificador).
 */
class ScaleBarcodeParser
{
    public function parse(string $rawBarcode, string $configuredPrefix = '20'): ParsedScaleBarcode
    {
        $barcode = trim($rawBarcode);
        $prefix = trim($configuredPrefix);

        if (preg_match('/^\d{2}\z/', $prefix) !== 1) {
            throw new InvalidArgumentException('El prefijo EAN-13 configurado debe tener 2 dígitos.');
        }

        if (preg_match('/^\d{13}\z/', $barcode) !== 1) {
            throw new InvalidArgumentException('La etiqueta EAN-13 debe tener exactamente 13 dígitos numéricos.');
        }

        $barcodePrefix = substr($barcode, 0, 2);

        if ($barcodePrefix !== $prefix) {
            throw new InvalidArgumentException("El prefijo de la etiqueta ({$barcodePrefix}) no coincide con el prefijo configurado ({$prefix}).");
        }

        $expectedCheckDigit = self::computeCheckDigit(substr($barcode, 0, 12));

        if ((int) $barcode[12] !== $expectedCheckDigit) {
            throw new InvalidArgumentException('El dígito verificador de la etiqueta EAN-13 es inválido.');
        }

        $pluCode = substr($barcode, 2, 5);
        $grams = (int) substr($barcode, 7, 5);

        if ($grams <= 0) {
            throw new InvalidArgumentException('El peso de la etiqueta EAN-13 debe ser mayor a cero.');
        }

        $weightKg = (string) DecimalScale::exact((new Number((string) $grams))->div(new Number('1000'), 3), 3);

        return new ParsedScaleBarcode(
            barcode: $barcode,
            prefix: $barcodePrefix,
            pluCode: $pluCode,
            weightKg: $weightKg,
        );
    }

    /**
     * Genera una etiqueta EAN-13 válida (útil para pruebas y verificación de balanza).
     */
    public static function generate(string $prefix, string $pluCode, string $weightKg): string
    {
        $cleanPrefix = str_pad(preg_replace('/\D/', '', $prefix) ?? '', 2, '0', STR_PAD_LEFT);
        $cleanPlu = str_pad(preg_replace('/\D/', '', $pluCode) ?? '', 5, '0', STR_PAD_LEFT);
        $grams = (string) DecimalScale::round(DecimalScale::exact($weightKg, 3) * new Number('1000'), 0);
        $cleanGrams = str_pad($grams, 5, '0', STR_PAD_LEFT);
        $body = substr($cleanPrefix, 0, 2).substr($cleanPlu, -5).substr($cleanGrams, -5);

        return $body.(string) self::computeCheckDigit($body);
    }

    public static function computeCheckDigit(string $firstTwelveDigits): int
    {
        $sum = 0;

        for ($i = 0; $i < 12; $i++) {
            $digit = (int) $firstTwelveDigits[$i];
            $sum += $i % 2 === 0 ? $digit : $digit * 3;
        }

        return (10 - ($sum % 10)) % 10;
    }
}
