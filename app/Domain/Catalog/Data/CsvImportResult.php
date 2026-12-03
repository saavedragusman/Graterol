<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Data;

/**
 * Resultado de una importación masiva de productos desde CSV.
 */
final readonly class CsvImportResult
{
    public function __construct(
        public int $created,
        public int $updated,
    ) {}

    public function total(): int
    {
        return $this->created + $this->updated;
    }
}
