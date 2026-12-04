<?php

declare(strict_types=1);

namespace App\Domain\Sales\Services;

use App\Domain\Catalog\Unit;
use App\Domain\Sales\Data\CalculatedSale;
use App\Domain\Sales\Data\CalculatedSaleLine;
use App\Domain\Sales\Data\CalculatedSalePayment;
use App\Domain\Sales\Data\SaleLineInput;
use App\Domain\Sales\Data\SalePaymentInput;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\UnitAmount;
use BcMath\Number;
use InvalidArgumentException;

/**
 * Motor puro de cálculo monetario y tributario de ventas (C5, C9, BR-01, BR-19, BR-20, BR-24).
 *
 * Reglas (DEC-01 B, DEC-05 A, DEC-06 A):
 * - Cierre del documento en Bs: cada línea convierte a Bs y redondea UNA vez (half-up al centavo).
 * - Exento y base gravable son sumas exactas de líneas; el IVA se calcula sobre el subtotal de cada
 *   alícuota, redondeado una vez half-up.
 * - Pagos mixtos en Bs y USD se llevan a equivalente en Bs a la tasa de la venta; Σ pagos ≥ total.
 * - Crédito (C9): `total_usd` es la autoridad; `credit_amount_usd` se deriva de él
 *   (total_usd − Σ equivalente USD de los pagos), así la suma de las partes es exacta y el
 *   residuo del redondeo queda en una sola parte.
 * - IGTF (si está activo) grava solo la porción efectivamente cubierta por métodos sujetos a IGTF,
 *   nunca el excedente entregado como vuelto.
 */
class SaleCalculator
{
    /**
     * @param  list<SaleLineInput>  $lines
     * @param  list<SalePaymentInput>  $payments
     */
    public function calculate(
        string $exchangeRate,
        array $lines,
        array $payments,
        bool $igtfEnabled,
        string $igtfRate,
        ?string $changeCurrency = 'VES',
        ?int $changePaymentMethodId = null,
        bool $validatePayments = true,
        PaymentCondition $paymentCondition = PaymentCondition::Cash,
    ): CalculatedSale {
        if ($lines === []) {
            throw new InvalidArgumentException('La venta debe tener al menos un artículo.');
        }

        $rateNumber = DecimalScale::exact($exchangeRate, 2);

        if ($rateNumber->compare(new Number('0')) <= 0) {
            throw new InvalidArgumentException('La tasa BCV debe ser mayor a cero.');
        }

        $rateStr = (string) $rateNumber;
        $calculatedLines = [];
        $exemptSubtotalVes = Money::zero();
        /** @var array<string, Money> $taxableBuckets */
        $taxableBuckets = [];

        foreach ($lines as $line) {
            $calculatedLine = $this->calculateLine($line, $rateNumber, $rateStr);
            $calculatedLines[] = $calculatedLine;

            if ($calculatedLine->isTaxExempt || DecimalScale::exact($calculatedLine->taxRate, 2)->compare(new Number('0')) === 0) {
                $exemptSubtotalVes = $exemptSubtotalVes->add($calculatedLine->lineSubtotalVes);
            } else {
                $bucketKey = (string) DecimalScale::exact($calculatedLine->taxRate, 2);
                $taxableBuckets[$bucketKey] = ($taxableBuckets[$bucketKey] ?? Money::zero())->add($calculatedLine->lineSubtotalVes);
            }
        }

        ksort($taxableBuckets);

        $taxableSubtotalVes = Money::zero();
        $taxTotalVes = Money::zero();
        $taxBreakdown = [];
        $hundred = new Number('100');

        foreach ($taxableBuckets as $bucketRate => $baseVes) {
            $taxVes = Money::rounded($baseVes->mul($bucketRate)->div($hundred, 10));
            $baseUsd = Money::rounded($baseVes->div($rateStr, 10));
            $taxUsd = Money::rounded($taxVes->div($rateStr, 10));

            $taxableSubtotalVes = $taxableSubtotalVes->add($baseVes);
            $taxTotalVes = $taxTotalVes->add($taxVes);

            $taxBreakdown[] = [
                'rate' => $bucketRate,
                'base_ves' => $baseVes->toInternalString(),
                'tax_ves' => $taxVes->toInternalString(),
                'base_usd' => $baseUsd->toInternalString(),
                'tax_usd' => $taxUsd->toInternalString(),
            ];
        }

        $preIgtfTotalVes = $exemptSubtotalVes->add($taxableSubtotalVes)->add($taxTotalVes);

        $exemptSubtotalUsd = Money::rounded($exemptSubtotalVes->div($rateStr, 10));
        $taxableSubtotalUsd = Money::rounded($taxableSubtotalVes->div($rateStr, 10));
        $taxTotalUsd = Money::rounded($taxTotalVes->div($rateStr, 10));

        // Conversión de pagos recibidos (BR-19, DEC-05 A).
        $calculatedPayments = [];
        $paidTotalVes = Money::zero();
        $rawIgtfPaidVes = Money::zero();
        $nonIgtfPaidVes = Money::zero();

        foreach ($payments as $payment) {
            $calculatedPayment = $this->calculatePayment($payment, $rateStr);
            $calculatedPayments[] = $calculatedPayment;
            $paidTotalVes = $paidTotalVes->add($calculatedPayment->equivalentVes);

            if ($calculatedPayment->appliesIgtf) {
                $rawIgtfPaidVes = $rawIgtfPaidVes->add($calculatedPayment->equivalentVes);
            } else {
                $nonIgtfPaidVes = $nonIgtfPaidVes->add($calculatedPayment->equivalentVes);
            }
        }

        // IGTF (BR-20, DEC-06 A): solo sobre la porción cubierta por métodos sujetos a IGTF.
        $normalizedIgtfRate = $igtfEnabled ? (string) DecimalScale::exact($igtfRate, 2) : '0.00';
        $igtfBaseVes = Money::zero();
        $igtfAmountVes = Money::zero();
        $igtfAmountUsd = Money::zero();

        if ($igtfEnabled && DecimalScale::exact($normalizedIgtfRate, 2)->compare(new Number('0')) > 0) {
            $neededFromIgtfVes = $preIgtfTotalVes->sub($nonIgtfPaidVes);

            if ($neededFromIgtfVes->isNegative()) {
                $neededFromIgtfVes = Money::zero();
            }

            $igtfBaseVes = $rawIgtfPaidVes->compareTo($neededFromIgtfVes) < 0
                ? $rawIgtfPaidVes
                : $neededFromIgtfVes;

            if ($igtfBaseVes->compareTo(Money::zero()) > 0) {
                $igtfAmountVes = Money::rounded($igtfBaseVes->mul($normalizedIgtfRate)->div($hundred, 10));
                $igtfAmountUsd = Money::rounded($igtfAmountVes->div($rateStr, 10));
            }
        }

        $totalVes = $preIgtfTotalVes->add($igtfAmountVes);
        $totalUsd = Money::rounded($totalVes->div($rateStr, 10));

        if ($paymentCondition === PaymentCondition::Credit) {
            if ($paidTotalVes->compareTo($totalVes) >= 0) {
                throw new InvalidArgumentException('Si el pago inicial cubre el total, registre la venta de contado.');
            }

            // C9: `total_usd` es la autoridad y el saldo a crédito es exactamente lo que falta
            // (total_usd − Σ equivalente USD de los pagos). El residuo del redondeo queda en una
            // sola parte —el crédito— y ningún monto se redondea dos veces.
            $paymentsUsd = Money::zero();

            foreach ($calculatedPayments as $calculatedPayment) {
                $paymentsUsd = $paymentsUsd->add($calculatedPayment->equivalentUsd);
            }

            $creditAmountUsd = $totalUsd->sub($paymentsUsd);

            if ($creditAmountUsd->compareTo(Money::zero()) <= 0) {
                throw new InvalidArgumentException('El saldo restante a crédito convertido a USD es menor a $ 0,01; registre la venta de contado.');
            }

            return new CalculatedSale(
                exchangeRate: $rateStr,
                lines: $calculatedLines,
                payments: $calculatedPayments,
                exemptSubtotalVes: $exemptSubtotalVes,
                exemptSubtotalUsd: $exemptSubtotalUsd,
                taxableSubtotalVes: $taxableSubtotalVes,
                taxableSubtotalUsd: $taxableSubtotalUsd,
                taxTotalVes: $taxTotalVes,
                taxTotalUsd: $taxTotalUsd,
                taxBreakdown: $taxBreakdown,
                igtfRate: $normalizedIgtfRate,
                igtfBaseVes: $igtfBaseVes,
                igtfAmountVes: $igtfAmountVes,
                igtfAmountUsd: $igtfAmountUsd,
                totalVes: $totalVes,
                totalUsd: $totalUsd,
                paidTotalVes: $paidTotalVes,
                changeAmount: Money::zero(),
                changeCurrency: null,
                changePaymentMethodId: null,
                changeEquivalentVes: Money::zero(),
                changeEquivalentUsd: Money::zero(),
                creditAmountUsd: $creditAmountUsd,
            );
        }

        if ($validatePayments) {
            if ($calculatedPayments === []) {
                throw new InvalidArgumentException('Debe registrar al menos un método de pago.');
            }

            if ($paidTotalVes->compareTo($totalVes) < 0) {
                $shortfall = $totalVes->sub($paidTotalVes)->toDisplayString();
                throw new InvalidArgumentException("El monto pagado es insuficiente: faltan Bs {$shortfall}.");
            }
        }

        $changeEquivalentVes = $paidTotalVes->compareTo($totalVes) > 0
            ? $paidTotalVes->sub($totalVes)
            : Money::zero();

        $effectiveChangeCurrency = null;
        $effectiveChangeMethodId = null;
        $changeAmount = Money::zero();
        $changeEquivalentUsd = Money::zero();

        if ($changeEquivalentVes->compareTo(Money::zero()) > 0) {
            $effectiveChangeCurrency = strtoupper(trim((string) ($changeCurrency ?? 'VES')));

            if (! in_array($effectiveChangeCurrency, ['VES', 'USD'], true)) {
                throw new InvalidArgumentException('La moneda del vuelto debe ser VES o USD.');
            }

            $effectiveChangeMethodId = $changePaymentMethodId;

            if ($effectiveChangeCurrency === 'VES') {
                $changeAmount = $changeEquivalentVes;
                $changeEquivalentUsd = Money::rounded($changeEquivalentVes->div($rateStr, 10));
            } else {
                $changeAmount = Money::rounded($changeEquivalentVes->div($rateStr, 10));
                $changeEquivalentUsd = $changeAmount;
            }
        }

        return new CalculatedSale(
            exchangeRate: $rateStr,
            lines: $calculatedLines,
            payments: $calculatedPayments,
            exemptSubtotalVes: $exemptSubtotalVes,
            exemptSubtotalUsd: $exemptSubtotalUsd,
            taxableSubtotalVes: $taxableSubtotalVes,
            taxableSubtotalUsd: $taxableSubtotalUsd,
            taxTotalVes: $taxTotalVes,
            taxTotalUsd: $taxTotalUsd,
            taxBreakdown: $taxBreakdown,
            igtfRate: $normalizedIgtfRate,
            igtfBaseVes: $igtfBaseVes,
            igtfAmountVes: $igtfAmountVes,
            igtfAmountUsd: $igtfAmountUsd,
            totalVes: $totalVes,
            totalUsd: $totalUsd,
            paidTotalVes: $paidTotalVes,
            changeAmount: $changeAmount,
            changeCurrency: $effectiveChangeCurrency,
            changePaymentMethodId: $effectiveChangeMethodId,
            changeEquivalentVes: $changeEquivalentVes,
            changeEquivalentUsd: $changeEquivalentUsd,
            creditAmountUsd: Money::zero(),
        );
    }

    private function calculateLine(SaleLineInput $line, Number $rateNumber, string $rateStr): CalculatedSaleLine
    {
        $qty = DecimalScale::exact($line->quantity, 3);

        if ($qty->compare(new Number('0')) <= 0) {
            throw new InvalidArgumentException("La cantidad de {$line->productName} debe ser mayor a cero.");
        }

        if ($line->unit === Unit::Piece && ! str_ends_with((string) $qty, '.000')) {
            throw new InvalidArgumentException("La cantidad por pieza de {$line->productName} debe ser entera.");
        }

        $priceCurrency = strtoupper(trim($line->priceCurrency));

        if (! in_array($priceCurrency, ['USD', 'VES'], true)) {
            throw new InvalidArgumentException("Moneda de precio inválida para {$line->productName}.");
        }

        $unitPrice = UnitAmount::fromString($line->unitPrice);

        if ($unitPrice->toNumber()->compare(new Number('0')) <= 0) {
            throw new InvalidArgumentException("El precio de {$line->productName} debe ser mayor a cero.");
        }

        if ($priceCurrency === 'USD') {
            $unitPriceUsd = $unitPrice;
            $unitPriceVes = UnitAmount::rounded($unitPriceUsd->toNumber() * $rateNumber);
            // BR-24 (DEC-01 B): cantidad × precio USD × tasa, redondeado una vez half-up al centavo.
            $lineSubtotalVes = Money::rounded($qty * $unitPriceUsd->toNumber() * $rateNumber);
            $lineSubtotalUsd = Money::rounded($qty * $unitPriceUsd->toNumber());
        } else {
            $unitPriceVes = $unitPrice;
            $unitPriceUsd = UnitAmount::rounded($unitPriceVes->toNumber()->div($rateNumber, 10));
            $lineSubtotalVes = Money::rounded($qty * $unitPriceVes->toNumber());
            $lineSubtotalUsd = Money::rounded($lineSubtotalVes->div($rateStr, 10));
        }

        $taxRate = (string) DecimalScale::exact($line->isTaxExempt ? '0.00' : $line->taxRate, 2);

        return new CalculatedSaleLine(
            productId: $line->productId,
            productName: $line->productName,
            unit: $line->unit,
            quantity: (string) $qty,
            unitPriceUsd: $unitPriceUsd,
            unitPriceVes: $unitPriceVes,
            taxRate: $taxRate,
            isTaxExempt: $line->isTaxExempt,
            lineSubtotalVes: $lineSubtotalVes,
            lineSubtotalUsd: $lineSubtotalUsd,
            scaleBarcode: $line->scaleBarcode,
        );
    }

    private function calculatePayment(SalePaymentInput $payment, string $rateStr): CalculatedSalePayment
    {
        $currency = strtoupper(trim($payment->currency));

        if (! in_array($currency, ['VES', 'USD'], true)) {
            throw new InvalidArgumentException('La moneda del pago debe ser VES o USD.');
        }

        $amount = Money::fromString($payment->amount);

        if ($amount->compareTo(Money::zero()) <= 0) {
            throw new InvalidArgumentException('El monto de cada pago debe ser mayor a cero.');
        }

        if ($currency === 'VES') {
            $equivalentVes = $amount;
            $equivalentUsd = Money::rounded($amount->div($rateStr, 10));
        } else {
            $equivalentUsd = $amount;
            $equivalentVes = Money::rounded($amount->mul($rateStr));
        }

        $reference = $payment->reference !== null && trim($payment->reference) !== ''
            ? trim($payment->reference)
            : null;

        return new CalculatedSalePayment(
            paymentMethodId: $payment->paymentMethodId,
            currency: $currency,
            amount: $amount,
            equivalentVes: $equivalentVes,
            equivalentUsd: $equivalentUsd,
            appliesIgtf: $payment->appliesIgtf,
            reference: $reference,
        );
    }
}
