<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * BR-04: edita nombre, estado y precios. Tipo, unidad y categoría no cambian
 * después de crear, porque alterarían el IVA decidido por BR-05.
 */
class UpdateProductAction
{
    public function execute(
        Product $product,
        string $name,
        bool $active,
        mixed $detailPrice = null,
        mixed $wholesalePrice = null,
        ?string $currency = null,
        ?string $pluCode = null,
        bool $updatePluCode = false,
        ?string $imagePath = null,
        bool $updateImagePath = false,
        ?int $userId = null,
    ): Product {
        $normalizedImagePath = $updateImagePath ? CreateProductAction::normalizeImagePath($imagePath) : null;

        return DB::transaction(function () use ($product, $name, $active, $detailPrice, $wholesalePrice, $currency, $pluCode, $updatePluCode, $normalizedImagePath, $updateImagePath, $userId): Product {
            $attributes = ['name' => $name, 'active' => $active];

            if ($updatePluCode) {
                $attributes['plu_code'] = $pluCode !== null && trim($pluCode) !== '' ? trim($pluCode) : null;
            }

            if ($updateImagePath) {
                $attributes['image_path'] = $normalizedImagePath;
            }

            $product->update($attributes);
            (new SetProductPricesAction)->execute($product, $detailPrice, $wholesalePrice, $currency, $userId);

            return $product;
        });
    }
}
