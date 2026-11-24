<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductType;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Caso de prueba
|--------------------------------------------------------------------------
|
| Las pruebas de Feature se vinculan a Tests\TestCase (arranca la aplicación).
| Las de Architecture se vinculan al TestCase de PHPUnit porque solo leen
| archivos fuente y no necesitan la aplicación levantada.
|
*/

pest()->extend(TestCase::class)
    ->in('Feature');

// Concurrencia (M4): procesos reales contra `testing`, sin RefreshDatabase; no está en phpunit.xml.
pest()->extend(TestCase::class)
    ->in('Concurrency');

pest()->extend(PHPUnit\Framework\TestCase::class)
    ->in('Architecture');

/*
|--------------------------------------------------------------------------
| Helpers de dominio (Butchery)
|--------------------------------------------------------------------------
*/

function createRawMaterial(string $name = 'Pollo entero'): Product
{
    return Product::create([
        'name' => $name,
        'product_type' => ProductType::RawMaterial->value,
        'unit' => 'kg',
        'product_category' => 'natural_meat',
        'tax_rate' => 0,
        'is_tax_exempt' => true,
        'active' => true,
    ]);
}

function createCut(string $name): Product
{
    return Product::create([
        'name' => $name,
        'product_type' => ProductType::Derived->value,
        'unit' => 'kg',
        'product_category' => 'natural_meat',
        'tax_rate' => 0,
        'is_tax_exempt' => true,
        'active' => true,
    ]);
}
