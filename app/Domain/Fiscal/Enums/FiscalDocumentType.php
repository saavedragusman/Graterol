<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * BR-25 / BR-27: tipo de documento fiscal registrado sobre una venta.
 */
enum FiscalDocumentType: string
{
    case ManualInvoice = 'manual_invoice';
    case DigitalInvoice = 'digital_invoice';
    case CreditNote = 'credit_note';

    public function label(): string
    {
        return match ($this) {
            self::ManualInvoice => 'Factura de talonario manual',
            self::DigitalInvoice => 'Factura digital',
            self::CreditNote => 'Nota de crédito',
        };
    }
}
