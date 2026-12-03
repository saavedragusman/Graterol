<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Data\CsvImportResult;
use App\Domain\Catalog\Exceptions\CsvImportValidationException;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use Illuminate\Support\Facades\DB;

/**
 * BR-04/BR-05: importa productos desde CSV con política todo-o-nada.
 * - Sin `updateExisting`: solo crea productos nuevos (rechaza IDs y PLUs existentes).
 * - Con `updateExisting`: actualiza solo nombre y precios de productos encontrados
 *   por `id` o `plu_code` (sin alterar tipo, unidad, categoría ni PLU), y crea los
 *   productos sin `id` ni `plu_code` o con `plu_code` nuevo. Si un `id` no existe,
 *   rechaza toda la carga.
 */
class ImportProductsFromCsvAction
{
    /** @var list<string> */
    private const REQUIRED_CREATE_HEADERS = [
        'name',
        'product_type',
        'unit',
        'product_category',
    ];

    /** @var array<string, ProductType> */
    private const TYPE_ALIASES = [
        'raw_material' => ProductType::RawMaterial,
        'materia_prima' => ProductType::RawMaterial,
        'materia prima' => ProductType::RawMaterial,
        'derived' => ProductType::Derived,
        'derivado' => ProductType::Derived,
        'corte' => ProductType::Derived,
        'resale' => ProductType::Resale,
        'reventa' => ProductType::Resale,
    ];

    /** @var array<string, Unit> */
    private const UNIT_ALIASES = [
        'kg' => Unit::Kilogram,
        'kilogramo' => Unit::Kilogram,
        'piece' => Unit::Piece,
        'pieza' => Unit::Piece,
    ];

    /** @var array<string, ProductCategory> */
    private const CATEGORY_ALIASES = [
        'natural_meat' => ProductCategory::NaturalMeat,
        'carne_natural' => ProductCategory::NaturalMeat,
        'carne natural' => ProductCategory::NaturalMeat,
        'charcuteria' => ProductCategory::Charcuteria,
        'charcutería' => ProductCategory::Charcuteria,
        'other' => ProductCategory::Other,
        'otro' => ProductCategory::Other,
    ];

    public function execute(string $csvContent, bool $updateExisting = false): CsvImportResult
    {
        $cleanContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;
        if (! mb_check_encoding($cleanContent, 'UTF-8')) {
            $cleanContent = mb_convert_encoding($cleanContent, 'UTF-8', 'Windows-1252');
        }
        $cleanContent = str_replace(["\r\n", "\r"], "\n", $cleanContent);

        $lines = explode("\n", $cleanContent);
        $firstNonEmpty = null;
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $firstNonEmpty = $line;

                break;
            }
        }

        if ($firstNonEmpty === null) {
            throw new CsvImportValidationException(['El archivo CSV está vacío.']);
        }

        $delimiter = substr_count($firstNonEmpty, ';') > substr_count($firstNonEmpty, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new CsvImportValidationException(['No se pudo leer el contenido del archivo CSV.']);
        }

        fwrite($stream, $cleanContent);
        rewind($stream);

        $rawHeaders = null;
        $lineNumber = 0;

        while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            $lineNumber++;
            if ($this->isBlankRow($row)) {
                continue;
            }

            $rawHeaders = array_map(
                static fn (?string $h): string => mb_strtolower(trim((string) $h), 'UTF-8'),
                $row,
            );

            break;
        }

        if ($rawHeaders === null) {
            fclose($stream);
            throw new CsvImportValidationException(['El archivo CSV está vacío.']);
        }

        if (! $updateExisting) {
            $missingHeaders = array_values(array_diff(self::REQUIRED_CREATE_HEADERS, $rawHeaders));
            if ($missingHeaders !== []) {
                fclose($stream);
                throw new CsvImportValidationException([
                    'Faltan columnas obligatorias en el encabezado: '.implode(', ', $missingHeaders).'.',
                ]);
            }
        }

        $rawRows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            $lineNumber++;
            if ($this->isBlankRow($row)) {
                continue;
            }

            $rawRows[] = [
                'line' => $lineNumber,
                'data' => $this->mapRow($rawHeaders, $row),
            ];
        }

        fclose($stream);

        if ($rawRows === []) {
            throw new CsvImportValidationException(['El archivo CSV no contiene filas de productos.']);
        }

        // Precargamos IDs y PLUs referenciados en el archivo para validar sin N+1.
        $candidateIds = [];
        $candidatePlus = [];
        foreach ($rawRows as $entry) {
            $idRaw = $entry['data']['id'] ?? '';
            if (preg_match('/^[1-9]\d*$/', $idRaw)) {
                $candidateIds[] = (int) $idRaw;
            }
            $pluRaw = $entry['data']['plu_code'] ?? '';
            if ($pluRaw !== '') {
                $candidatePlus[] = $pluRaw;
            }
        }

        /** @var array<int, Product> $productsById */
        $productsById = $candidateIds === []
            ? []
            : Product::query()->whereIn('id', array_unique($candidateIds))->get()->keyBy('id')->all();

        /** @var array<string, Product> $productsByPlu */
        $productsByPlu = $candidatePlus === []
            ? []
            : Product::query()->whereIn('plu_code', array_unique($candidatePlus))->get()->keyBy('plu_code')->all();

        $toCreate = [];
        $toUpdate = [];
        $errors = [];
        $seenNewPlus = [];
        $seenUpdatedProductIds = [];

        foreach ($rawRows as $entry) {
            $line = $entry['line'];
            $row = $entry['data'];
            $idRaw = $row['id'] ?? '';
            $pluRaw = $row['plu_code'] ?? '';
            $plu = $pluRaw === '' ? null : $pluRaw;

            if (! $updateExisting && $idRaw !== '') {
                $errors[] = "Fila {$line}: para actualizar productos existentes por ID debe marcar la casilla «Actualizar existentes».";

                continue;
            }

            if ($updateExisting && $idRaw !== '') {
                if (! preg_match('/^[1-9]\d*$/', $idRaw)) {
                    $errors[] = "Fila {$line}: el ID «{$idRaw}» no es válido.";

                    continue;
                }

                $id = (int) $idRaw;
                $target = $productsById[$id] ?? null;
                if ($target === null) {
                    $errors[] = "Fila {$line}: no existe ningún producto con ID {$id}.";

                    continue;
                }

                $validatedUpdate = $this->validateUpdateRow($row, $target, $line, $seenUpdatedProductIds, $errors);
                if ($validatedUpdate !== null) {
                    $toUpdate[] = $validatedUpdate;
                }

                continue;
            }

            if ($updateExisting && $plu !== null && isset($productsByPlu[$plu])) {
                $target = $productsByPlu[$plu];
                $validatedUpdate = $this->validateUpdateRow($row, $target, $line, $seenUpdatedProductIds, $errors);
                if ($validatedUpdate !== null) {
                    $toUpdate[] = $validatedUpdate;
                }

                continue;
            }

            if (! $updateExisting && $plu !== null && isset($productsByPlu[$plu])) {
                $errors[] = "Fila {$line}: el código PLU «{$plu}» ya está asignado a otro producto.";

                continue;
            }

            $validatedCreate = $this->validateCreateRow($row, $plu, $line, $seenNewPlus, $errors);
            if ($validatedCreate !== null) {
                $toCreate[] = $validatedCreate;
            }
        }

        if ($errors !== []) {
            throw new CsvImportValidationException($errors);
        }

        return DB::transaction(function () use ($toCreate, $toUpdate): CsvImportResult {
            $creator = new CreateProductWithPricesAction;
            $updater = new UpdateProductAction;

            foreach ($toCreate as $row) {
                $creator->execute(
                    name: $row['name'],
                    type: $row['product_type'],
                    unit: $row['unit'],
                    category: $row['product_category'],
                    detailPrice: $row['detail_price'],
                    wholesalePrice: $row['wholesale_price'],
                    currency: $row['price_currency'],
                    pluCode: $row['plu_code'],
                );
            }

            foreach ($toUpdate as $row) {
                $product = $row['product'];
                $updater->execute(
                    product: $product,
                    name: $row['name'],
                    active: $product->active,
                    detailPrice: $row['detail_price'],
                    wholesalePrice: $row['wholesale_price'],
                    currency: $row['price_currency'],
                );
            }

            return new CsvImportResult(
                created: count($toCreate),
                updated: count($toUpdate),
            );
        });
    }

    /**
     * @param  array<int, ?string>  $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, ?string>  $row
     * @return array<string, string>
     */
    private function mapRow(array $headers, array $row): array
    {
        $mapped = [];
        foreach ($headers as $index => $header) {
            if ($header === '') {
                continue;
            }
            $mapped[$header] = trim((string) ($row[$index] ?? ''));
        }

        return $mapped;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<int, int>  $seenUpdatedProductIds
     * @param  list<string>  $errors
     * @return ?array{
     *     product: Product,
     *     name: string,
     *     price_currency: ?string,
     *     detail_price: ?string,
     *     wholesale_price: ?string,
     * }
     */
    private function validateUpdateRow(
        array $row,
        Product $target,
        int $lineNumber,
        array &$seenUpdatedProductIds,
        array &$errors,
    ): ?array {
        $rowErrors = [];

        if (isset($seenUpdatedProductIds[$target->id])) {
            $rowErrors[] = "Fila {$lineNumber}: el producto «{$target->name}» (ID {$target->id}) aparece repetido en el archivo (ya aparece en la fila {$seenUpdatedProductIds[$target->id]}).";
        } else {
            $seenUpdatedProductIds[$target->id] = $lineNumber;
        }

        $rawName = $row['name'] ?? '';
        $name = $rawName === '' ? $target->name : $rawName;
        if (mb_strlen($name) > 255) {
            $rowErrors[] = "Fila {$lineNumber}: el nombre supera los 255 caracteres.";
        }

        $currency = $this->parseCurrency($row['price_currency'] ?? '', $lineNumber, $rowErrors);
        $detailPrice = $this->parsePrice($row['detail_price'] ?? '', 'precio detal', $lineNumber, $rowErrors);
        $wholesalePrice = $this->parsePrice($row['wholesale_price'] ?? '', 'precio mayor', $lineNumber, $rowErrors);

        if ($rowErrors !== []) {
            array_push($errors, ...$rowErrors);

            return null;
        }

        return [
            'product' => $target,
            'name' => $name,
            'price_currency' => $currency,
            'detail_price' => $detailPrice,
            'wholesale_price' => $wholesalePrice,
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, int>  $seenNewPlus
     * @param  list<string>  $errors
     * @return ?array{
     *     name: string,
     *     plu_code: ?string,
     *     product_type: ProductType,
     *     unit: Unit,
     *     product_category: ProductCategory,
     *     price_currency: ?string,
     *     detail_price: ?string,
     *     wholesale_price: ?string,
     * }
     */
    private function validateCreateRow(
        array $row,
        ?string $plu,
        int $lineNumber,
        array &$seenNewPlus,
        array &$errors,
    ): ?array {
        $rowErrors = [];

        $name = $row['name'] ?? '';
        if ($name === '') {
            $rowErrors[] = "Fila {$lineNumber}: el nombre es obligatorio.";
        } elseif (mb_strlen($name) > 255) {
            $rowErrors[] = "Fila {$lineNumber}: el nombre supera los 255 caracteres.";
        }

        if ($plu !== null) {
            if (mb_strlen($plu) > 20) {
                $rowErrors[] = "Fila {$lineNumber}: el código PLU supera los 20 caracteres.";
            } elseif (isset($seenNewPlus[$plu])) {
                $rowErrors[] = "Fila {$lineNumber}: el código PLU «{$plu}» está repetido en el archivo (ya aparece en la fila {$seenNewPlus[$plu]}).";
            } else {
                $seenNewPlus[$plu] = $lineNumber;
            }
        }

        $typeKey = mb_strtolower($row['product_type'] ?? '', 'UTF-8');
        $type = self::TYPE_ALIASES[$typeKey] ?? null;
        if ($type === null) {
            $rowErrors[] = "Fila {$lineNumber}: tipo de producto inválido («".($row['product_type'] ?? '').'»). Use raw_material, derived o resale.';
        }

        $unitKey = mb_strtolower($row['unit'] ?? '', 'UTF-8');
        $unit = self::UNIT_ALIASES[$unitKey] ?? null;
        if ($unit === null) {
            $rowErrors[] = "Fila {$lineNumber}: unidad inválida («".($row['unit'] ?? '').'»). Use kg o piece.';
        }

        $categoryKey = mb_strtolower($row['product_category'] ?? '', 'UTF-8');
        $category = self::CATEGORY_ALIASES[$categoryKey] ?? null;
        if ($category === null) {
            $rowErrors[] = "Fila {$lineNumber}: categoría inválida («".($row['product_category'] ?? '').'»). Use natural_meat, charcuteria u other.';
        }

        $currency = $this->parseCurrency($row['price_currency'] ?? '', $lineNumber, $rowErrors);
        $detailPrice = $this->parsePrice($row['detail_price'] ?? '', 'precio detal', $lineNumber, $rowErrors);
        $wholesalePrice = $this->parsePrice($row['wholesale_price'] ?? '', 'precio mayor', $lineNumber, $rowErrors);

        if ($rowErrors !== [] || $type === null || $unit === null || $category === null) {
            array_push($errors, ...$rowErrors);

            return null;
        }

        return [
            'name' => $name,
            'plu_code' => $plu,
            'product_type' => $type,
            'unit' => $unit,
            'product_category' => $category,
            'price_currency' => $currency,
            'detail_price' => $detailPrice,
            'wholesale_price' => $wholesalePrice,
        ];
    }

    /**
     * @param  list<string>  $rowErrors
     */
    private function parseCurrency(string $raw, int $lineNumber, array &$rowErrors): ?string
    {
        $currency = strtoupper($raw);
        if ($currency === '') {
            return null;
        }

        if (! in_array($currency, ['USD', 'VES'], true)) {
            $rowErrors[] = "Fila {$lineNumber}: moneda inválida («{$currency}»). Use USD o VES.";

            return null;
        }

        return $currency;
    }

    /**
     * @param  list<string>  $rowErrors
     */
    private function parsePrice(string $raw, string $label, int $lineNumber, array &$rowErrors): ?string
    {
        if ($raw === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $raw);
        if (! preg_match('/^\d+(\.\d{1,4})?$/', $normalized)) {
            $rowErrors[] = "Fila {$lineNumber}: {$label} inválido («{$raw}»). Ingrese un número positivo con hasta 4 decimales.";

            return null;
        }

        return $normalized;
    }
}
