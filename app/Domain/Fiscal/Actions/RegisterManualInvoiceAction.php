<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Contracts\FiscalGateway;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * BR-25 / C3 / C4 / C7: registra el n.º de factura y n.º de control manual para una venta.
 */
class RegisterManualInvoiceAction
{
    public function __construct(
        private readonly FiscalGateway $gateway,
    ) {}

    public function execute(
        Sale $sale,
        string $invoiceNumber,
        string $controlNumber,
        int $userId,
        ?CarbonImmutable $issuedAt = null,
    ): FiscalDocument {
        if ($sale->status === SaleStatus::Voided) {
            throw new InvalidArgumentException('No se puede registrar una factura manual sobre una venta anulada.');
        }

        return DB::transaction(function () use ($sale, $invoiceNumber, $controlNumber, $userId, $issuedAt): FiscalDocument {
            $alreadyRegistered = FiscalDocument::query()
                ->where('sale_id', $sale->id)
                ->where('status', FiscalDocumentStatus::Registered->value)
                ->exists();

            if ($alreadyRegistered) {
                throw new InvalidArgumentException('Esta venta ya tiene una factura manual registrada.');
            }

            return $this->gateway->registerForSale(
                sale: $sale,
                data: [
                    'invoice_number' => $invoiceNumber,
                    'control_number' => $controlNumber,
                ],
                userId: $userId,
                issuedAt: $issuedAt,
            );
        });
    }
}
