import type { CurrencyCode, PaymentConditionCode, ProductUnit } from './posTypes';

/**
 * Motor provisional de cálculo de ventas en cliente usando aritmética entera BigInt (C5, C9, BR-26).
 * Replica exactamente las reglas de `App\Domain\Sales\Services\SaleCalculator`:
 * - Conversión a Bs por línea redondeada una sola vez half-up al centavo (BR-24, DEC-01 B).
 * - IVA calculado sobre el subtotal de cada alícuota (BR-24).
 * - IGTF (si está activo) solo sobre la porción efectivamente cubierta por métodos sujetos a IGTF (BR-20).
 * - Sin tasa BCV válida no se cotiza: se devuelve el estado `not_quotable` en vez de inventar una
 *   tasa o un monto. El servidor rechaza la misma entrada (C5, C9).
 * - El servidor sigue siendo la autoridad al confirmar o sincronizar (C5).
 */

export interface ClientSaleLineInput {
    productId: number;
    productName: string;
    unit: ProductUnit;
    quantity: string;
    unitPrice: string;
    priceCurrency: CurrencyCode;
    taxRate: string;
    isTaxExempt: boolean;
    scaleBarcode?: string | null;
}

export interface ClientSalePaymentInput {
    paymentMethodId: number;
    currency: CurrencyCode;
    amount: string;
    appliesIgtf: boolean;
    reference?: string | null;
}

export interface ClientCalculatedLine {
    productId: number;
    productName: string;
    unit: ProductUnit;
    quantity: string;
    unitPriceUsd: string;
    unitPriceVes: string;
    taxRate: string;
    isTaxExempt: boolean;
    lineSubtotalVes: string;
    lineSubtotalUsd: string;
    scaleBarcode: string | null;
}

export interface ClientCalculatedPayment {
    paymentMethodId: number;
    currency: CurrencyCode;
    amount: string;
    equivalentVes: string;
    equivalentUsd: string;
    appliesIgtf: boolean;
    reference: string | null;
}

export interface ClientCalculatedSale {
    exchangeRate: string;
    lines: ClientCalculatedLine[];
    payments: ClientCalculatedPayment[];
    exemptSubtotalVes: string;
    exemptSubtotalUsd: string;
    taxableSubtotalVes: string;
    taxableSubtotalUsd: string;
    taxTotalVes: string;
    taxTotalUsd: string;
    taxBreakdown: Array<{
        rate: string;
        base_ves: string;
        tax_ves: string;
        base_usd: string;
        tax_usd: string;
    }>;
    igtfRate: string;
    igtfBaseVes: string;
    igtfAmountVes: string;
    igtfAmountUsd: string;
    totalVes: string;
    totalUsd: string;
    paidTotalVes: string;
    remainingVes: string;
    remainingUsd: string;
    isCovered: boolean;
    changeAmount: string;
    changeCurrency: CurrencyCode | null;
    changeEquivalentVes: string;
    changeEquivalentUsd: string;
    creditAmountUsd: string;
}

/** Motivo por el que el preview no cotiza; replica la validación del servidor (C5). */
export type ClientSaleNotQuotableReason =
    | 'missing_exchange_rate'
    | 'invalid_line_quantity'
    | 'invalid_payment_amount';

/** Cotización provisional completa: solo existe con tasa BCV válida y entradas aceptables. */
export interface ClientQuotedSale extends ClientCalculatedSale {
    status: 'quoted';
}

/** Estado explícito de "no cotizable": no lleva totales para que nadie los muestre por error. */
export interface ClientSaleNotQuotable {
    status: 'not_quotable';
    /** `false` cuando falta la tasa BCV; `true` cuando el bloqueo viene de otra entrada inválida. */
    hasRate: boolean;
    reason: ClientSaleNotQuotableReason;
    productName: string | null;
}

export type ClientSalePreview = ClientQuotedSale | ClientSaleNotQuotable;

/** Parsea una cadena decimal ('12,34' o '12.34') a BigInt escalado a `scale` decimales (half-up). */
export function parseScaled(raw: string, scale: number): bigint {
    const cleaned = raw.trim().replace(',', '.');
    if (!/^-?\d+(?:\.\d+)?$/.test(cleaned)) {
        return 0n;
    }

    const negative = cleaned.startsWith('-');
    const unsigned = negative ? cleaned.slice(1) : cleaned;
    const [intPart, fracPart = ''] = unsigned.split('.');

    let scaled: bigint;
    if (fracPart.length <= scale) {
        scaled = BigInt(intPart + fracPart.padEnd(scale, '0'));
    } else {
        const keep = BigInt(intPart + fracPart.slice(0, scale));
        const nextDigit = Number(fracPart[scale]);
        scaled = nextDigit >= 5 ? keep + 1n : keep;
    }

    return negative ? -scaled : scaled;
}

/** Divide dos BigInt redondeando half-up a entero (asume denominador > 0). */
export function divRoundHalfUp(numerator: bigint, denominator: bigint): bigint {
    if (denominator === 0n) {
        return 0n;
    }

    const negative = (numerator < 0n) !== (denominator < 0n);
    const absNum = numerator < 0n ? -numerator : numerator;
    const absDen = denominator < 0n ? -denominator : denominator;

    const quotient = absNum / absDen;
    const remainder = absNum % absDen;
    const rounded = remainder * 2n >= absDen ? quotient + 1n : quotient;

    return negative ? -rounded : rounded;
}

/** Divide dos BigInt no negativos redondeando hacia arriba (ceil) a entero. */
export function divRoundUp(numerator: bigint, denominator: bigint): bigint {
    if (denominator <= 0n || numerator <= 0n) {
        return 0n;
    }

    return (numerator + denominator - 1n) / denominator;
}

/** Convierte un BigInt escalado a texto con `scale` decimales exactos ('7.98'). */
export function formatScaled(value: bigint, scale: number): string {
    const negative = value < 0n;
    const abs = negative ? -value : value;
    const digits = abs.toString().padStart(scale + 1, '0');
    const intPart = digits.slice(0, digits.length - scale);
    const fracPart = digits.slice(digits.length - scale);

    return `${negative ? '-' : ''}${intPart}.${fracPart}`;
}

export function calculateProvisionalSale(params: {
    exchangeRate: string;
    lines: ClientSaleLineInput[];
    payments: ClientSalePaymentInput[];
    igtfEnabled: boolean;
    igtfRate: string;
    changeCurrency?: CurrencyCode;
    paymentCondition?: PaymentConditionCode;
    /** `false` para la previsualización del POS: una cantidad o un pago en cero se avisan, no se bloquean (C5). */
    validateInputs?: boolean;
}): ClientSalePreview {
    const rate2 = parseScaled(params.exchangeRate, 2);

    // C5: sin tasa BCV válida no hay cotización posible; el servidor también la rechaza.
    if (rate2 <= 0n) {
        return {
            status: 'not_quotable',
            hasRate: false,
            reason: 'missing_exchange_rate',
            productName: null,
        };
    }

    // C5: el servidor exige cantidad y monto mayores a cero; se valida antes de calcular
    // para no omitir líneas ni pagos del total. La pantalla del POS cotiza igual cuando una entrada
    // queda en cero para no cerrar el formulario, y el servidor la rechaza al confirmar (R4-002).
    const validateInputs = params.validateInputs ?? true;

    for (const line of validateInputs ? params.lines : []) {
        if (parseScaled(line.quantity, 3) <= 0n) {
            return {
                status: 'not_quotable',
                hasRate: true,
                reason: 'invalid_line_quantity',
                productName: line.productName,
            };
        }
    }

    for (const payment of validateInputs ? params.payments : []) {
        if (parseScaled(payment.amount, 2) <= 0n) {
            return {
                status: 'not_quotable',
                hasRate: true,
                reason: 'invalid_payment_amount',
                productName: null,
            };
        }
    }

    const rateStr = formatScaled(rate2, 2);

    const calculatedLines: ClientCalculatedLine[] = [];
    let exemptSubtotalVes2 = 0n;
    const taxableBuckets = new Map<string, bigint>();

    for (const line of params.lines) {
        const qty3 = parseScaled(line.quantity, 3);
        const price4 = parseScaled(line.unitPrice, 4);
        let unitPriceUsd4: bigint;
        let unitPriceVes4: bigint;
        let lineSubtotalVes2: bigint;
        let lineSubtotalUsd2: bigint;

        if (line.priceCurrency === 'USD') {
            unitPriceUsd4 = price4;
            // price4 * rate2 -> scale 6 -> round to scale 4 (/ 100)
            unitPriceVes4 = divRoundHalfUp(price4 * rate2, 100n);
            // qty3 * price4 * rate2 -> scale 9 -> round to scale 2 (/ 10^7)
            lineSubtotalVes2 = divRoundHalfUp(qty3 * price4 * rate2, 10_000_000n);
            // qty3 * price4 -> scale 7 -> round to scale 2 (/ 10^5)
            lineSubtotalUsd2 = divRoundHalfUp(qty3 * price4, 100_000n);
        } else {
            unitPriceVes4 = price4;
            // (price4 / rate2) at scale 4 -> price4 * 100 / rate2
            unitPriceUsd4 = divRoundHalfUp(price4 * 100n, rate2);
            // qty3 * price4 -> scale 7 -> round to scale 2 (/ 10^5)
            lineSubtotalVes2 = divRoundHalfUp(qty3 * price4, 100_000n);
            // lineSubtotalVes2 / rate2 at scale 2 -> lineSubtotalVes2 * 100 / rate2
            lineSubtotalUsd2 = divRoundHalfUp(lineSubtotalVes2 * 100n, rate2);
        }

        const taxRate2 = line.isTaxExempt ? 0n : parseScaled(line.taxRate, 2);
        const normalizedTaxRate = formatScaled(taxRate2, 2);

        calculatedLines.push({
            productId: line.productId,
            productName: line.productName,
            unit: line.unit,
            quantity: formatScaled(qty3, 3),
            unitPriceUsd: formatScaled(unitPriceUsd4, 4),
            unitPriceVes: formatScaled(unitPriceVes4, 4),
            taxRate: normalizedTaxRate,
            isTaxExempt: line.isTaxExempt || taxRate2 === 0n,
            lineSubtotalVes: formatScaled(lineSubtotalVes2, 2),
            lineSubtotalUsd: formatScaled(lineSubtotalUsd2, 2),
            scaleBarcode: line.scaleBarcode ?? null,
        });

        if (line.isTaxExempt || taxRate2 === 0n) {
            exemptSubtotalVes2 += lineSubtotalVes2;
        } else {
            taxableBuckets.set(normalizedTaxRate, (taxableBuckets.get(normalizedTaxRate) ?? 0n) + lineSubtotalVes2);
        }
    }

    const sortedRates = Array.from(taxableBuckets.keys()).sort();
    let taxableSubtotalVes2 = 0n;
    let taxTotalVes2 = 0n;
    const taxBreakdown: ClientCalculatedSale['taxBreakdown'] = [];

    for (const bucketRate of sortedRates) {
        const baseVes2 = taxableBuckets.get(bucketRate) ?? 0n;
        const ratePct2 = parseScaled(bucketRate, 2);
        // baseVes2 * ratePct2 / 10000 (scale 4 / 100% -> scale 2)
        const taxVes2 = divRoundHalfUp(baseVes2 * ratePct2, 10_000n);
        const baseUsd2 = divRoundHalfUp(baseVes2 * 100n, rate2);
        const taxUsd2 = divRoundHalfUp(taxVes2 * 100n, rate2);

        taxableSubtotalVes2 += baseVes2;
        taxTotalVes2 += taxVes2;

        taxBreakdown.push({
            rate: bucketRate,
            base_ves: formatScaled(baseVes2, 2),
            tax_ves: formatScaled(taxVes2, 2),
            base_usd: formatScaled(baseUsd2, 2),
            tax_usd: formatScaled(taxUsd2, 2),
        });
    }

    const preIgtfTotalVes2 = exemptSubtotalVes2 + taxableSubtotalVes2 + taxTotalVes2;
    const exemptSubtotalUsd2 = divRoundHalfUp(exemptSubtotalVes2 * 100n, rate2);
    const taxableSubtotalUsd2 = divRoundHalfUp(taxableSubtotalVes2 * 100n, rate2);
    const taxTotalUsd2 = divRoundHalfUp(taxTotalVes2 * 100n, rate2);

    const calculatedPayments: ClientCalculatedPayment[] = [];
    let paidTotalVes2 = 0n;
    let rawIgtfPaidVes2 = 0n;
    let nonIgtfPaidVes2 = 0n;

    for (const payment of params.payments) {
        const amount2 = parseScaled(payment.amount, 2);
        const equivalentVes2 = payment.currency === 'VES'
            ? amount2
            : divRoundHalfUp(amount2 * rate2, 100n);
        const equivalentUsd2 = payment.currency === 'USD'
            ? amount2
            : divRoundHalfUp(amount2 * 100n, rate2);

        paidTotalVes2 += equivalentVes2;
        if (payment.appliesIgtf) {
            rawIgtfPaidVes2 += equivalentVes2;
        } else {
            nonIgtfPaidVes2 += equivalentVes2;
        }

        calculatedPayments.push({
            paymentMethodId: payment.paymentMethodId,
            currency: payment.currency,
            amount: formatScaled(amount2, 2),
            equivalentVes: formatScaled(equivalentVes2, 2),
            equivalentUsd: formatScaled(equivalentUsd2, 2),
            appliesIgtf: payment.appliesIgtf,
            reference: payment.reference?.trim() ? payment.reference.trim() : null,
        });
    }

    const igtfRate2 = params.igtfEnabled ? parseScaled(params.igtfRate, 2) : 0n;
    let igtfBaseVes2 = 0n;
    let igtfAmountVes2 = 0n;
    let igtfAmountUsd2 = 0n;

    if (params.igtfEnabled && igtfRate2 > 0n) {
        const neededFromIgtf2 = preIgtfTotalVes2 > nonIgtfPaidVes2 ? preIgtfTotalVes2 - nonIgtfPaidVes2 : 0n;
        igtfBaseVes2 = rawIgtfPaidVes2 < neededFromIgtf2 ? rawIgtfPaidVes2 : neededFromIgtf2;
        if (igtfBaseVes2 > 0n) {
            igtfAmountVes2 = divRoundHalfUp(igtfBaseVes2 * igtfRate2, 10_000n);
            igtfAmountUsd2 = divRoundHalfUp(igtfAmountVes2 * 100n, rate2);
        }
    }

    const totalVes2 = preIgtfTotalVes2 + igtfAmountVes2;
    const totalUsd2 = divRoundHalfUp(totalVes2 * 100n, rate2);

    const remainingVes2 = totalVes2 > paidTotalVes2 ? totalVes2 - paidTotalVes2 : 0n;
    // Redondeo hacia arriba (ceil) solo para sugerir el pago restante en USD y garantizar cubrir el saldo en Bs (BR-19 / BR-24).
    const remainingUsd2 = divRoundUp(remainingVes2 * 100n, rate2);
    const isCovered = calculatedLines.length > 0 && calculatedPayments.length > 0 && paidTotalVes2 >= totalVes2;

    const changeEquivalentVes2 = paidTotalVes2 > totalVes2 ? paidTotalVes2 - totalVes2 : 0n;
    let changeCurrency: CurrencyCode | null = null;
    let changeAmount2 = 0n;
    let changeEquivalentUsd2 = 0n;

    if (changeEquivalentVes2 > 0n) {
        changeCurrency = params.changeCurrency ?? 'VES';
        if (changeCurrency === 'VES') {
            changeAmount2 = changeEquivalentVes2;
            changeEquivalentUsd2 = divRoundHalfUp(changeEquivalentVes2 * 100n, rate2);
        } else {
            changeAmount2 = divRoundHalfUp(changeEquivalentVes2 * 100n, rate2);
            changeEquivalentUsd2 = changeAmount2;
        }
    }

    const isCredit = params.paymentCondition === 'credit';
    const creditAmountUsd2 = isCredit && paidTotalVes2 < totalVes2
        ? (paidTotalVes2 === 0n ? totalUsd2 : divRoundHalfUp((totalVes2 - paidTotalVes2) * 100n, rate2))
        : 0n;

    return {
        status: 'quoted',
        exchangeRate: rateStr,
        lines: calculatedLines,
        payments: calculatedPayments,
        exemptSubtotalVes: formatScaled(exemptSubtotalVes2, 2),
        exemptSubtotalUsd: formatScaled(exemptSubtotalUsd2, 2),
        taxableSubtotalVes: formatScaled(taxableSubtotalVes2, 2),
        taxableSubtotalUsd: formatScaled(taxableSubtotalUsd2, 2),
        taxTotalVes: formatScaled(taxTotalVes2, 2),
        taxTotalUsd: formatScaled(taxTotalUsd2, 2),
        taxBreakdown,
        igtfRate: formatScaled(igtfRate2, 2),
        igtfBaseVes: formatScaled(igtfBaseVes2, 2),
        igtfAmountVes: formatScaled(igtfAmountVes2, 2),
        igtfAmountUsd: formatScaled(igtfAmountUsd2, 2),
        totalVes: formatScaled(totalVes2, 2),
        totalUsd: formatScaled(totalUsd2, 2),
        paidTotalVes: formatScaled(paidTotalVes2, 2),
        remainingVes: formatScaled(remainingVes2, 2),
        remainingUsd: formatScaled(remainingUsd2, 2),
        isCovered,
        changeAmount: formatScaled(isCredit ? 0n : changeAmount2, 2),
        changeCurrency: isCredit ? null : changeCurrency,
        changeEquivalentVes: formatScaled(isCredit ? 0n : changeEquivalentVes2, 2),
        changeEquivalentUsd: formatScaled(isCredit ? 0n : changeEquivalentUsd2, 2),
        creditAmountUsd: formatScaled(creditAmountUsd2, 2),
    };
}
