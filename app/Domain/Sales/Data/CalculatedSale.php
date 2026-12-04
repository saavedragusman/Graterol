<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

use App\Support\ValueObjects\Money;

/**
 * Resultado completo del cálculo de una venta en el servidor (C5, BR-19, BR-20, BR-24, BR-29).
 */
final readonly class CalculatedSale
{
    /**
     * @param  list<CalculatedSaleLine>  $lines
     * @param  list<CalculatedSalePayment>  $payments
     * @param  list<array{rate: string, base_ves: string, tax_ves: string, base_usd: string, tax_usd: string}>  $taxBreakdown
     */
    public function __construct(
        public string $exchangeRate,
        public array $lines,
        public array $payments,
        public Money $exemptSubtotalVes,
        public Money $exemptSubtotalUsd,
        public Money $taxableSubtotalVes,
        public Money $taxableSubtotalUsd,
        public Money $taxTotalVes,
        public Money $taxTotalUsd,
        public array $taxBreakdown,
        public string $igtfRate,
        public Money $igtfBaseVes,
        public Money $igtfAmountVes,
        public Money $igtfAmountUsd,
        public Money $totalVes,
        public Money $totalUsd,
        public Money $paidTotalVes,
        public Money $changeAmount,
        public ?string $changeCurrency,
        public ?int $changePaymentMethodId,
        public Money $changeEquivalentVes,
        public Money $changeEquivalentUsd,
        public Money $creditAmountUsd,
    ) {}
}
