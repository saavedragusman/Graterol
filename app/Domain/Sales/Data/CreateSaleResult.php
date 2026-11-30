<?php

declare(strict_types=1);

namespace App\Domain\Sales\Data;

use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Models\Sale;

/**
 * Resultado de registrar o sincronizar una venta (BR-25, BR-26).
 */
final readonly class CreateSaleResult
{
    public function __construct(
        public Sale $sale,
        public bool $wasDuplicate = false,
        public ?FiscalDocument $fiscalDocument = null,
    ) {}
}
