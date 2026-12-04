<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * @property ProductType $product_type
 * @property Unit $unit
 * @property ProductCategory $product_category
 */
class Product extends Model
{
    public const IMAGE_DIRECTORY = 'products';

    protected $fillable = [
        'name',
        'plu_code',
        'image_path',
        'product_type',
        'unit',
        'product_category',
        'tax_rate',
        'is_tax_exempt',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'product_type' => ProductType::class,
            'unit' => Unit::class,
            'product_category' => ProductCategory::class,
            'tax_rate' => 'decimal:2',
            'is_tax_exempt' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ProductPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function priceFor(string $priceList): ?ProductPrice
    {
        return $this->prices()->where('price_list', $priceList)->first();
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return Storage::disk('public')->url($this->image_path);
    }
}
