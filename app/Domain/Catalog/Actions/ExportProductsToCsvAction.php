<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;

/**
 * BR-04: exporta el catálogo de productos en el mismo formato CSV que consume
 * ImportProductsFromCsvAction, y genera la plantilla vacía para nuevas cargas.
 * Incluye BOM UTF-8 para que Excel en Windows abra correctamente ñ y tildes.
 */
class ExportProductsToCsvAction
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    /** @var list<string> */
    public const HEADERS = [
        'id',
        'name',
        'plu_code',
        'product_type',
        'unit',
        'product_category',
        'price_currency',
        'detail_price',
        'wholesale_price',
    ];

    public function execute(): string
    {
        $products = Product::query()
            ->with('prices')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($products as $product) {
            $detail = $product->prices->firstWhere('price_list', PriceList::Detail->value);
            $wholesale = $product->prices->firstWhere('price_list', PriceList::Wholesale->value);
            $currency = $detail !== null
                ? (string) $detail->currency
                : ($wholesale !== null ? (string) $wholesale->currency : '');

            $rows[] = [
                (string) $product->id,
                $product->name,
                (string) ($product->plu_code ?? ''),
                $product->product_type->value,
                $product->unit->value,
                $product->product_category->value,
                $currency,
                $detail !== null ? $this->formatPrice((string) $detail->getRawOriginal('amount')) : '',
                $wholesale !== null ? $this->formatPrice((string) $wholesale->getRawOriginal('amount')) : '',
            ];
        }

        return $this->buildCsv($rows);
    }

    public function emptyTemplate(): string
    {
        return $this->buildCsv([]);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function buildCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return self::UTF8_BOM.implode(',', self::HEADERS)."\n";
        }

        fwrite($stream, self::UTF8_BOM);
        fputcsv($stream, self::HEADERS, ',', '"', '\\');

        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '\\');
        }

        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return is_string($content) ? $content : self::UTF8_BOM.implode(',', self::HEADERS)."\n";
    }

    private function formatPrice(string $amount): string
    {
        if (! str_contains($amount, '.')) {
            return $amount;
        }

        [$intPart, $decPart] = explode('.', $amount, 2);
        $trimmed = rtrim($decPart, '0');
        $padded = strlen($trimmed) < 2 ? str_pad($trimmed, 2, '0') : $trimmed;

        return "{$intPart}.{$padded}";
    }
}
