<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

use App\Domain\Catalog\Unit;

/**
 * Datos de entrada de una línea de venta para el cálculo monetario y fiscal (BR-01, BR-18, BR-24).
 */
final readonly class SaleLineInput
{
    public function __construct(
        public int $productId,
        public string $productName,
        public Unit $unit,
        public string $quantity,
        public string $unitPrice,
        public string $priceCurrency,
        public string $taxRate,
        public bool $isTaxExempt,
        public ?string $scaleBarcode = null,
    ) {}
}
