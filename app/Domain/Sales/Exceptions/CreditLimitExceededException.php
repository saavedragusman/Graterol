<?php

declare(strict_types=1);

namespace App\Domain\Sales\Exceptions;

use App\Support\ValueObjects\Money;
use RuntimeException;

/**
 * BR-32: se lanza cuando una venta a crédito supera el límite configurado del cliente
 * sin contar con autorización auditada de un usuario con `sales.credit-override`.
 */
class CreditLimitExceededException extends RuntimeException
{
    public function __construct(
        public readonly Money $currentBalanceUsd,
        public readonly Money $creditLimitUsd,
        public readonly Money $projectedBalanceUsd,
        public readonly Money $excessUsd,
    ) {
        parent::__construct(sprintf(
            'La venta excede el límite de crédito del cliente ($ %s). Saldo actual: $ %s, nuevo total: $ %s.',
            $creditLimitUsd->toDisplayString(),
            $currentBalanceUsd->toDisplayString(),
            $projectedBalanceUsd->toDisplayString(),
        ));
    }
}
