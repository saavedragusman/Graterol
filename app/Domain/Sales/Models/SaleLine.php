<?php

declare(strict_types=1);

namespace App\Domain\Sales\Models;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea inmutable de una venta con snapshot de producto, precios unitarios y costo FEFO asignado.
 *
 * @property Unit $unit
 */
class SaleLine extends Model
{
    protected $fillable = [
        'sale_id',
        'product_id',
        'product_name_snapshot',
        'unit',
        'quantity',
        'unit_price_usd',
        'unit_price_ves',
        'tax_rate',
        'is_tax_exempt',
        'line_subtotal_ves',
        'line_subtotal_usd',
        'cost_total',
        'scale_barcode',
    ];

    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'quantity' => 'decimal:3',
            'unit_price_usd' => 'decimal:4',
            'unit_price_ves' => 'decimal:4',
            'tax_rate' => 'decimal:2',
            'is_tax_exempt' => 'boolean',
            'line_subtotal_ves' => 'decimal:2',
            'line_subtotal_usd' => 'decimal:2',
            'cost_total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
