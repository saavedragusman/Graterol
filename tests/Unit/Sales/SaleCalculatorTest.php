<?php

declare(strict_types=1);

use App\Domain\Catalog\Unit;
use App\Domain\Sales\Data\SaleLineInput;
use App\Domain\Sales\Data\SalePaymentInput;
use App\Domain\Sales\Services\SaleCalculator;

it('calculates line-by-line Bs totals, exempt and IVA brackets half-up without money leak [BR-01][BR-24][C9]', function () {
    $calculator = new SaleCalculator;

    // Tasa 233.56 Bs/USD; 2 líneas exentas + 1 gravada 16%.
    // Línea 1: 1.500 kg * 4.2000 USD * 233.56 = 1471.4280 -> 1471.43 Bs (USD ref: 6.30)
    // Línea 2: 0.750 kg * 3.1000 USD * 233.56 = 543.0270 -> 543.03 Bs (USD ref: 2.33)
    // Línea 3: 0.500 kg * 8.5000 USD * 233.56 = 992.6300 -> 992.63 Bs (USD ref: 4.25), IVA 16%
    // Exento: 1471.43 + 543.03 = 2014.46 Bs
    // Base 16%: 992.63 Bs -> IVA = 992.63 * 0.16 = 158.8208 -> 158.82 Bs
    // Total Bs: 2014.46 + 992.63 + 158.82 = 3165.91 Bs
    $result = $calculator->calculate(
        exchangeRate: '233.56',
        lines: [
            new SaleLineInput(1, 'Filete de pollo', Unit::Kilogram, '1.500', '4.2000', 'USD', '0.00', true),
            new SaleLineInput(2, 'Muslo de pollo', Unit::Kilogram, '0.750', '3.1000', 'USD', '0.00', true),
            new SaleLineInput(3, 'Jamón de pierna', Unit::Kilogram, '0.500', '8.5000', 'USD', '16.00', false),
        ],
        payments: [
            new SalePaymentInput(1, 'VES', '3165.91', false),
        ],
        igtfEnabled: false,
        igtfRate: '3.00',
    );

    expect($result->lines[0]->lineSubtotalVes->toInternalString())->toBe('1471.43')
        ->and($result->lines[1]->lineSubtotalVes->toInternalString())->toBe('543.03')
        ->and($result->lines[2]->lineSubtotalVes->toInternalString())->toBe('992.63')
        ->and($result->exemptSubtotalVes->toInternalString())->toBe('2014.46')
        ->and($result->taxableSubtotalVes->toInternalString())->toBe('992.63')
        ->and($result->taxTotalVes->toInternalString())->toBe('158.82')
        ->and($result->igtfAmountVes->toInternalString())->toBe('0.00')
        ->and($result->totalVes->toInternalString())->toBe('3165.91')
        ->and($result->changeAmount->toInternalString())->toBe('0.00')
        ->and($result->taxBreakdown)->toHaveCount(1)
        ->and($result->taxBreakdown[0]['rate'])->toBe('16.00')
        ->and($result->taxBreakdown[0]['base_ves'])->toBe('992.63')
        ->and($result->taxBreakdown[0]['tax_ves'])->toBe('158.82');
});

it('reproduces real Venezuelan ticket IVA calculation on subtotal bracket [BR-24]', function () {
    $calculator = new SaleCalculator;

    // Caso verificado en ticket fiscal real:
    // Exento: 2785.62 + 2730.47 + 1977.23 + 2250.78 = 9744.10 Bs
    // Gravado 16%: 3838.59 + 627.69 = 4466.28 Bs -> IVA 16% = 714.6048 -> 714.60 Bs
    // Total = 9744.10 + 4466.28 + 714.60 = 14924.98 Bs
    $result = $calculator->calculate(
        exchangeRate: '200.00',
        lines: [
            new SaleLineInput(1, 'Pan', Unit::Piece, '1.000', '2785.6200', 'VES', '0.00', true),
            new SaleLineInput(2, 'Queso', Unit::Kilogram, '0.260', '10501.7900', 'VES', '0.00', true),
            new SaleLineInput(3, 'Jamón', Unit::Kilogram, '0.260', '7604.7400', 'VES', '0.00', true),
            new SaleLineInput(4, 'Café', Unit::Piece, '1.000', '2250.7800', 'VES', '0.00', true),
            new SaleLineInput(5, 'Ambientador', Unit::Piece, '1.000', '3838.5900', 'VES', '16.00', false),
            new SaleLineInput(6, 'Cereal', Unit::Piece, '1.000', '627.6900', 'VES', '16.00', false),
        ],
        payments: [
            new SalePaymentInput(1, 'VES', '14924.98', false),
        ],
        igtfEnabled: false,
        igtfRate: '3.00',
    );

    expect($result->exemptSubtotalVes->toInternalString())->toBe('9744.10')
        ->and($result->taxableSubtotalVes->toInternalString())->toBe('4466.28')
        ->and($result->taxTotalVes->toInternalString())->toBe('714.60')
        ->and($result->totalVes->toInternalString())->toBe('14924.98');
});

it('handles mixed Bs and USD payments with change in another currency at sale rate [BR-19]', function () {
    $calculator = new SaleCalculator;

    // Venta: 1.000 kg * 15.00 USD * 200.00 Bs/USD = 3000.00 Bs
    // Pagos: 10.00 USD (= 2000.00 Bs) + 1500.00 Bs = 3500.00 Bs -> vuelto 500.00 Bs (= 2.50 USD)
    $resultVesChange = $calculator->calculate(
        exchangeRate: '200.00',
        lines: [new SaleLineInput(1, 'Lomito', Unit::Kilogram, '1.000', '15.0000', 'USD', '0.00', true)],
        payments: [
            new SalePaymentInput(5, 'USD', '10.00', true),
            new SalePaymentInput(1, 'VES', '1500.00', false),
        ],
        igtfEnabled: false,
        igtfRate: '3.00',
        changeCurrency: 'VES',
        changePaymentMethodId: 1,
    );

    expect($resultVesChange->paidTotalVes->toInternalString())->toBe('3500.00')
        ->and($resultVesChange->changeCurrency)->toBe('VES')
        ->and($resultVesChange->changeAmount->toInternalString())->toBe('500.00')
        ->and($resultVesChange->changeEquivalentUsd->toInternalString())->toBe('2.50');

    // Mismo pago, pero vuelto entregado en USD:
    $resultUsdChange = $calculator->calculate(
        exchangeRate: '200.00',
        lines: [new SaleLineInput(1, 'Lomito', Unit::Kilogram, '1.000', '15.0000', 'USD', '0.00', true)],
        payments: [
            new SalePaymentInput(5, 'USD', '10.00', true),
            new SalePaymentInput(1, 'VES', '1500.00', false),
        ],
        igtfEnabled: false,
        igtfRate: '3.00',
        changeCurrency: 'USD',
        changePaymentMethodId: 5,
    );

    expect($resultUsdChange->changeCurrency)->toBe('USD')
        ->and($resultUsdChange->changeAmount->toInternalString())->toBe('2.50')
        ->and($resultUsdChange->changeEquivalentVes->toInternalString())->toBe('500.00');
});

it('rejects insufficient mixed payments on cash sales [BR-19]', function () {
    $calculator = new SaleCalculator;

    expect(fn () => $calculator->calculate(
        exchangeRate: '200.00',
        lines: [new SaleLineInput(1, 'Pollo', Unit::Kilogram, '1.000', '10.0000', 'USD', '0.00', true)],
        payments: [
            new SalePaymentInput(5, 'USD', '5.00', true),
            new SalePaymentInput(1, 'VES', '999.99', false),
        ],
        igtfEnabled: false,
        igtfRate: '3.00',
    ))->toThrow(InvalidArgumentException::class, 'insuficiente');
});

it('applies IGTF only on the portion paid with IGTF-subject methods when enabled and never taxes change [BR-20]', function () {
    $calculator = new SaleCalculator;

    // Venta pre-IGTF: 10.00 USD * 200.00 = 2000.00 Bs
    // Pago mixto: 1000.00 Bs (no IGTF) + 10.00 USD (2000.00 Bs, sujeto a IGTF)
    // Porción cubierta por método IGTF = min(2000, 2000 - 1000) = 1000.00 Bs (NO los 2000 completos)
    // IGTF 3% sobre 1000.00 = 30.00 Bs -> Total final = 2030.00 Bs -> Vuelto = 3000 - 2030 = 970.00 Bs
    $result = $calculator->calculate(
        exchangeRate: '200.00',
        lines: [new SaleLineInput(1, 'Pechuga', Unit::Kilogram, '1.000', '10.0000', 'USD', '0.00', true)],
        payments: [
            new SalePaymentInput(1, 'VES', '1000.00', false),
            new SalePaymentInput(5, 'USD', '10.00', true),
        ],
        igtfEnabled: true,
        igtfRate: '3.00',
        changeCurrency: 'VES',
        changePaymentMethodId: 1,
    );

    expect($result->igtfBaseVes->toInternalString())->toBe('1000.00')
        ->and($result->igtfAmountVes->toInternalString())->toBe('30.00')
        ->and($result->totalVes->toInternalString())->toBe('2030.00')
        ->and($result->changeAmount->toInternalString())->toBe('970.00');
});
