<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

use App\Support\ValueObjects\Money;

/**
 * Pago calculado con su monto original y equivalentes a la tasa de la venta (BR-19, C13).
 */
final readonly class CalculatedSalePayment
{
    public function __construct(
        public int $paymentMethodId,
        public string $currency,
        public Money $amount,
        public Money $equivalentVes,
        public Money $equivalentUsd,
        public bool $appliesIgtf,
        public ?string $reference = null,
    ) {}
}
