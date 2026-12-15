<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\DeleteProductAction;
use App\Domain\Catalog\Actions\SetProductPriceAction;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('deletes a product without history along with its prices and stored image [C12]', function () {
    Storage::fake('public');
    Storage::disk('public')->put('products/test-delete.webp', 'webp-bytes');

    $product = (new CreateProductAction)->execute(
        'Producto temporal',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        null,
        null,
        'products/test-delete.webp',
    );
    (new SetProductPriceAction)->execute($product, PriceList::Detail, '8.5000', 'USD');

    app(DeleteProductAction::class)->execute($product);

    expect(Product::find($product->id))->toBeNull()
        ->and($product->prices()->count())->toBe(0);
    Storage::disk('public')->assertMissing('products/test-delete.webp');
});

it('rejects deleting a product referenced by a butchery template [C12]', function () {
    $user = User::factory()->create();
    $raw = (new CreateProductAction)->execute('Pollo entero', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);
    $cut = (new CreateProductAction)->execute('Filete', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    (new CreateButcheryTemplateAction)->execute(
        $raw->id,
        'Plantilla pollo',
        '10.00',
        [['cut_product_id' => $cut->id, 'expected_yield_percent' => '90.00']],
        $user->id,
    );

    expect(fn () => app(DeleteProductAction::class)->execute($raw))
        ->toThrow(RuntimeException::class, 'El producto tiene historial');

    expect(Product::find($raw->id))->not->toBeNull();
});

it('rejects deleting a product referenced by an inventory batch [C12]', function () {
    $raw = (new CreateProductAction)->execute('Res en canal', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    Batch::create([
        'code' => 'LOT-0001',
        'product_id' => $raw->id,
        'unit' => 'kg',
        'source_type' => 'purchase',
        'source_id' => 1,
        'total_cost' => '100.00',
        'unit_cost' => '5.0000',
        'currency' => 'USD',
        'exchange_rate' => '1.00',
        'received_at' => now(),
    ]);

    expect(fn () => app(DeleteProductAction::class)->execute($raw))
        ->toThrow(RuntimeException::class, 'El producto tiene historial');

    expect(Product::find($raw->id))->not->toBeNull();
});

it('enforces catalog.manage on ProductPolicy::delete [C14]', function () {
    (new RolePermissionSeeder)->run();

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('name', 'administrador')->first());

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $product = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    expect($admin->fresh()->can('delete', $product))->toBeTrue()
        ->and($cashier->fresh()->can('delete', $product))->toBeFalse();
});
