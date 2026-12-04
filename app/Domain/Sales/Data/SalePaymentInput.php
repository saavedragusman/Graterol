<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

/**
 * Datos de entrada de un pago recibido en mostrador (BR-19, BR-20).
 */
final readonly class SalePaymentInput
{
    public function __construct(
        public int $paymentMethodId,
        public string $currency,
        public string $amount,
        public bool $appliesIgtf,
        public ?string $reference = null,
    ) {}
}
