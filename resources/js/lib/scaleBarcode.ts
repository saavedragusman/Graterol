/**
 * BR-18 (DEC-02 A): decodificador de etiquetas EAN-13 de balanza por peso en el cliente.
 * Formato estándar: PP CCCCC WWWWW D (2 prefijo + 5 PLU + 5 gramos + 1 dígito verificador).
 */

export interface ParsedScaleBarcode {
    barcode: string;
    prefix: string;
    pluCode: string;
    weightKg: string;
}

export function computeEan13CheckDigit(firstTwelveDigits: string): number {
    let sum = 0;
    for (let i = 0; i < 12; i += 1) {
        const digit = Number(firstTwelveDigits[i]);
        sum += i % 2 === 0 ? digit : digit * 3;
    }

    return (10 - (sum % 10)) % 10;
}

export function parseScaleBarcode(raw: string, configuredPrefix = '20'): ParsedScaleBarcode {
    const barcode = raw.trim();
    const prefix = configuredPrefix.trim();

    if (!/^\d{2}$/.test(prefix)) {
        throw new Error('El prefijo EAN-13 configurado debe tener 2 dígitos.');
    }

    if (!/^\d{13}$/.test(barcode)) {
        throw new Error('La etiqueta EAN-13 debe tener exactamente 13 dígitos numéricos.');
    }

    const barcodePrefix = barcode.slice(0, 2);
    if (barcodePrefix !== prefix) {
        throw new Error(`El prefijo (${barcodePrefix}) no coincide con el configurado (${prefix}).`);
    }

    const expected = computeEan13CheckDigit(barcode.slice(0, 12));
    if (Number(barcode[12]) !== expected) {
        throw new Error('El dígito verificador de la etiqueta EAN-13 es inválido.');
    }

    const pluCode = barcode.slice(2, 7);
    const grams = Number.parseInt(barcode.slice(7, 12), 10);

    if (grams <= 0) {
        throw new Error('El peso de la etiqueta debe ser mayor a cero.');
    }

    const kgInt = Math.floor(grams / 1000);
    const kgDec = String(grams % 1000).padStart(3, '0');

    return {
        barcode,
        prefix: barcodePrefix,
        pluCode,
        weightKg: `${kgInt}.${kgDec}`,
    };
}

export function generateScaleBarcode(prefix: string, pluCode: string, weightKg: string): string {
    const cleanPrefix = prefix.replace(/\D/g, '').padStart(2, '0').slice(-2);
    const cleanPlu = pluCode.replace(/\D/g, '').padStart(5, '0').slice(-5);
    const [intPart, fracPart = ''] = weightKg.trim().replace(',', '.').split('.');
    const grams = BigInt(intPart + fracPart.padEnd(3, '0').slice(0, 3)).toString().padStart(5, '0').slice(-5);
    const body = `${cleanPrefix}${cleanPlu}${grams}`;

    return `${body}${computeEan13CheckDigit(body)}`;
}
