<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

use App\Domain\Catalog\Unit;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\UnitAmount;

/**
 * Línea de venta calculada con montos exactos en Bs y referencia en USD (BR-01, BR-24).
 */
final readonly class CalculatedSaleLine
{
    public function __construct(
        public int $productId,
        public string $productName,
        public Unit $unit,
        public string $quantity,
        public UnitAmount $unitPriceUsd,
        public UnitAmount $unitPriceVes,
        public string $taxRate,
        public bool $isTaxExempt,
        public Money $lineSubtotalVes,
        public Money $lineSubtotalUsd,
        public ?string $scaleBarcode = null,
    ) {}
}
