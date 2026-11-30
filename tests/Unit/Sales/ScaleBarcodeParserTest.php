<?php

declare(strict_types=1);

use App\Domain\Sales\Services\ScaleBarcodeParser;

it('parses valid EAN-13 scale barcode with configurable prefix [BR-18]', function () {
    $parser = new ScaleBarcodeParser;

    $barcode = ScaleBarcodeParser::generate('20', '00105', '1.425');
    $parsed = $parser->parse($barcode, '20');

    expect($parsed->prefix)->toBe('20')
        ->and($parsed->pluCode)->toBe('00105')
        ->and($parsed->weightKg)->toBe('1.425')
        ->and($parsed->barcode)->toBe($barcode);

    // Prefijo configurable distinto (p. ej. 22).
    $custom = ScaleBarcodeParser::generate('22', '04012', '0.350');
    $parsedCustom = $parser->parse($custom, '22');

    expect($parsedCustom->prefix)->toBe('22')
        ->and($parsedCustom->pluCode)->toBe('04012')
        ->and($parsedCustom->weightKg)->toBe('0.350');
});

it('rejects wrong prefix, invalid check digit, non-13 digits or zero weight [BR-18]', function () {
    $parser = new ScaleBarcodeParser;

    $valid = ScaleBarcodeParser::generate('20', '00105', '1.250');
    $badCheckDigit = substr($valid, 0, 12).(((int) $valid[12] + 1) % 10);

    expect(fn () => $parser->parse($valid, '21'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $parser->parse($badCheckDigit, '20'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $parser->parse('200010501250', '20'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $parser->parse(ScaleBarcodeParser::generate('20', '00105', '0.000'), '20'))->toThrow(InvalidArgumentException::class);
});
