<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Gateways;

use App\Domain\Fiscal\Contracts\FiscalGateway;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Enums\FiscalDocumentType;
use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Support\DisplayTimezone;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * BR-25 (DEC-07): adaptador MVP para talonario manual.
 * - Registra n.º de factura y n.º de control.
 * - Detecta y marca números ya usados sin bloquear (`is_duplicate_number = true`).
 * - Sin inventario de talonarios.
 * - A partir del 19-abr-2027 (después del 18-abr-2027 en America/Caracas) marca `is_contingency = true`.
 */
class ManualBookletFiscalGateway implements FiscalGateway
{
    public const MANUAL_BOOKLET_LAST_DATE = '2027-04-18';

    public function registerForSale(
        Sale $sale,
        array $data,
        int $userId,
        ?CarbonImmutable $issuedAt = null,
    ): FiscalDocument {
        $invoiceNumber = trim($data['invoice_number']);
        $controlNumber = trim($data['control_number']);

        if ($invoiceNumber === '' || $controlNumber === '') {
            throw new InvalidArgumentException('Debe indicar tanto el n.º de factura como el n.º de control del talonario.');
        }

        if (mb_strlen($invoiceNumber) > 40 || mb_strlen($controlNumber) > 40) {
            throw new InvalidArgumentException('El n.º de factura y el n.º de control tienen un máximo de 40 caracteres.');
        }

        $timestamp = $issuedAt ?? CarbonImmutable::now('UTC');
        $localDate = $timestamp->setTimezone(DisplayTimezone::CARACAS)->toDateString();
        $isContingency = $localDate > self::MANUAL_BOOKLET_LAST_DATE;

        $isDuplicate = FiscalDocument::query()
            ->where('status', FiscalDocumentStatus::Registered->value)
            ->where(function ($query) use ($invoiceNumber, $controlNumber): void {
                $query->where('invoice_number', $invoiceNumber)
                    ->orWhere('control_number', $controlNumber);
            })
            ->exists();

        $sale->loadMissing('lines');

        return FiscalDocument::create([
            'sale_id' => $sale->id,
            'document_type' => FiscalDocumentType::ManualInvoice,
            'status' => FiscalDocumentStatus::Registered,
            'invoice_number' => $invoiceNumber,
            'control_number' => $controlNumber,
            'is_duplicate_number' => $isDuplicate,
            'is_contingency' => $isContingency,
            'issued_at' => $timestamp,
            'registered_by' => $userId,
            'payload_snapshot' => [
                'sale_code' => $sale->code,
                'exchange_rate' => (string) $sale->exchange_rate,
                'exempt_subtotal_ves' => (string) ($sale->exempt_subtotal_ves ?? '0.00'),
                'taxable_subtotal_ves' => (string) ($sale->taxable_subtotal_ves ?? '0.00'),
                'tax_total_ves' => (string) ($sale->tax_total_ves ?? '0.00'),
                'tax_breakdown' => $sale->tax_breakdown ?? [],
                'igtf_rate' => (string) ($sale->igtf_rate ?? '0.00'),
                'igtf_base_ves' => (string) ($sale->igtf_base_ves ?? '0.00'),
                'igtf_amount_ves' => (string) ($sale->igtf_amount_ves ?? '0.00'),
                'total_ves' => (string) $sale->total_ves,
                'total_usd' => (string) $sale->total_usd,
                'lines' => $sale->lines->map(static fn (SaleLine $line): array => [
                    'product_id' => $line->product_id,
                    'product_name' => $line->product_name_snapshot,
                    'unit' => $line->unit->value,
                    'quantity' => (string) $line->quantity,
                    'unit_price_usd' => (string) $line->unit_price_usd,
                    'unit_price_ves' => (string) $line->unit_price_ves,
                    'tax_rate' => (string) $line->tax_rate,
                    'is_tax_exempt' => $line->is_tax_exempt,
                    'line_subtotal_ves' => (string) $line->line_subtotal_ves,
                    'line_subtotal_usd' => (string) $line->line_subtotal_usd,
                ])->values()->all(),
            ],
        ]);
    }

    public function void(FiscalDocument $document, int $userId, string $reason): FiscalDocument
    {
        if ($document->status === FiscalDocumentStatus::Voided) {
            return $document;
        }

        $document->forceFill([
            'status' => FiscalDocumentStatus::Voided,
            'voided_at' => CarbonImmutable::now('UTC'),
            'voided_by' => $userId,
            'void_reason' => trim($reason),
        ])->save();

        return $document;
    }
}
