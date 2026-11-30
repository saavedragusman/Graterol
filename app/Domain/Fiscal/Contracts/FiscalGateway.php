<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Contracts;

use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Models\Sale;
use Carbon\CarbonImmutable;

/**
 * C7: puerto de facturación. En M5 usa ManualBookletFiscalGateway (BR-25);
 * en M8 recibirá el adaptador de facturación digital SENIAT (BR-27).
 */
interface FiscalGateway
{
    /**
     * @param  array{invoice_number: string, control_number: string}  $data
     */
    public function registerForSale(
        Sale $sale,
        array $data,
        int $userId,
        ?CarbonImmutable $issuedAt = null,
    ): FiscalDocument;

    public function void(FiscalDocument $document, int $userId, string $reason): FiscalDocument;
}
