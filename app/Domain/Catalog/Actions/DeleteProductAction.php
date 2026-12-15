<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Guards\ProductHistory;
use App\Domain\Catalog\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * C11/C12: elimina un producto solo si no tiene historial en ninguna tabla.
 */
class DeleteProductAction
{
    public function __construct(
        private readonly ProductHistory $history,
    ) {}

    public function execute(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);

            if ($this->history->exists($locked)) {
                throw new RuntimeException('El producto tiene historial y no se puede eliminar; desactívalo en su lugar.');
            }

            $imagePath = $locked->image_path;

            $locked->delete();

            if (is_string($imagePath) && $imagePath !== '') {
                DB::afterCommit(static function () use ($imagePath): void {
                    if (Storage::disk('public')->exists($imagePath)) {
                        Storage::disk('public')->delete($imagePath);
                    }
                });
            }
        });
    }
}
