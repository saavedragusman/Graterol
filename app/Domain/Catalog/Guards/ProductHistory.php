<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Guards;

use App\Domain\Catalog\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * C12: un producto solo se borra si no tiene historial en ninguna tabla.
 *
 * Lista ÚNICA de las claves foráneas a `products.id` que cuentan como historial.
 * `product_prices` no cuenta (es configuración de precios y se borra en cascada).
 * Un test lee information_schema y falla si una migración agrega otra clave
 * foránea a products que no esté aquí.
 */
class ProductHistory
{
    /**
     * tabla => columnas que apuntan a products.id (y la migración que las crea).
     *
     * @var array<string, list<string>>
     */
    public const FOREIGN_KEYS = [
        // 2026_11_12_000006_create_purchase_lines_table.php
        'purchase_lines' => ['product_id'],
        // 2026_11_17_000006_add_product_id_to_batches_table.php
        'batches' => ['product_id'],
        // 2026_11_17_000002_create_butchery_templates_table.php
        'butchery_templates' => ['raw_material_product_id'],
        // 2026_11_17_000003_create_butchery_template_lines_table.php
        'butchery_template_lines' => ['cut_product_id'],
        // 2026_11_17_000005_create_butchery_order_lines_table.php
        'butchery_order_lines' => ['cut_product_id'],
        // 2026_11_30_000005_create_sales_tables.php
        'sale_lines' => ['product_id'],
        'sale_return_lines' => ['product_id'],
    ];

    public function exists(Product $product): bool
    {
        foreach (self::FOREIGN_KEYS as $table => $columns) {
            $query = DB::table($table)->where(function ($q) use ($columns, $product): void {
                foreach ($columns as $column) {
                    $q->orWhere($column, $product->id);
                }
            });

            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }
}
