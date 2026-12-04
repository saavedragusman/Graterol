<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

/**
 * Etiqueta EAN-13 de balanza decodificada (BR-18, DEC-02 A).
 */
final readonly class ParsedScaleBarcode
{
    public function __construct(
        public string $barcode,
        public string $prefix,
        public string $pluCode,
        public string $weightKg,
    ) {}
}
