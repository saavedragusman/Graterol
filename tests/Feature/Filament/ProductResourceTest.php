<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\SetProductPriceAction;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\Role;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// M1/BR-04, BR-05: pantalla de productos; la regla vive en las Actions del catálogo.

function prUser(string $role): User
{
    (new RolePermissionSeeder)->run();

    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());
    Filament::setCurrentPanel('admin');
    test()->actingAs($user->fresh());

    return $user->fresh();
}

it('creates a derived product with detail and wholesale prices [BR-04]', function () {
    prUser('administrador');

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Lomito',
            'product_type' => ProductType::Derived->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::NaturalMeat->value,
            'detail_price' => '9.5000',
            'wholesale_price' => '8.7500',
            'price_currency' => 'USD',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Lomito')->firstOrFail();
    expect($product->product_type)->toBe(ProductType::Derived)
        ->and($product->priceFor(PriceList::Detail->value)->amount)->toBe('9.5000')
        ->and($product->priceFor(PriceList::Wholesale->value)->amount)->toBe('8.7500')
        ->and($product->priceFor(PriceList::Detail->value)->currency)->toBe('USD');
});

it('creates a product without prices so the cut can still be configured later [BR-04]', function () {
    prUser('administrador');

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Costilla',
            'product_type' => ProductType::Derived->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::NaturalMeat->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Costilla')->firstOrFail()->prices()->count())->toBe(0);
});

it('makes natural meat exempt and charcuterie taxable through CreateProductAction [BR-05]', function () {
    prUser('administrador');

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Pollo',
            'product_type' => ProductType::RawMaterial->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::NaturalMeat->value,
        ])
        ->call('create');
    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Jamón',
            'product_type' => ProductType::Resale->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::Charcuteria->value,
        ])
        ->call('create');

    expect(Product::where('name', 'Pollo')->first()->is_tax_exempt)->toBeTrue()
        ->and(Product::where('name', 'Jamón')->first()->is_tax_exempt)->toBeFalse()
        ->and(Product::where('name', 'Jamón')->first()->tax_rate)->toBe('16.00');
});

it('rejects a product without a name and stores nothing [BR-04]', function () {
    prUser('administrador');

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => '',
            'product_type' => ProductType::Derived->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::NaturalMeat->value,
        ])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);

    expect(Product::count())->toBe(0);
});

it('updates the detail price of an existing product [BR-04]', function () {
    prUser('administrador');
    $product = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->fillForm(['detail_price' => '10.0000', 'price_currency' => 'USD'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->fresh()->priceFor(PriceList::Detail->value)->amount)->toBe('10.0000');
});

it('lists products only for users with catalog.manage [C14]', function () {
    prUser('cajero');

    Livewire::test(ListProducts::class)->assertForbidden();
});

it('shows the detail price with its currency, or "Sin precio" when missing [BR-04]', function () {
    prUser('administrador');
    $priced = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);
    (new SetProductPriceAction)->execute($priced, PriceList::Detail, '9.5000', 'USD');
    (new CreateProductAction)->execute('Costilla', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    Livewire::test(ListProducts::class)
        ->assertSee('$ 9,50')
        ->assertSee('Sin precio')
        ->assertDontSee('Bs ');
});

it('shows the detail price in USD with the Bs line using today\'s BCV rate [BR-02]', function () {
    prUser('administrador');
    (new RegisterExchangeRateAction)->execute('85.5000', 'manual');
    $priced = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);
    (new SetProductPriceAction)->execute($priced, PriceList::Detail, '9.5000', 'USD');
    (new CreateProductAction)->execute('Costilla', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    Livewire::test(ListProducts::class)
        ->assertSee('$ 9,50')
        ->assertSee('Bs 812,25')
        ->assertSee('Sin precio');
});

it('preselects the configured default currency in the price form [S10]', function () {
    prUser('administrador');
    (new UpdateSettingsAction)->execute([CompanySettings::DEFAULT_CURRENCY => 'VES'], null);

    Livewire::test(CreateProduct::class)->assertFormSet(['price_currency' => 'VES']);
});

it('renders TaxBadge labels for exempt and taxable products in the list [BR-05]', function () {
    prUser('administrador');
    (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);
    (new CreateProductAction)->execute('Jamón', ProductType::Resale, Unit::Kilogram, ProductCategory::Charcuteria);

    Livewire::test(ListProducts::class)
        ->assertSee('(E) Exento')
        ->assertSee('IVA 16 %');
});

it('stores and validates product reference image paths through catalog actions', function () {
    $product = (new CreateProductAction)->execute(
        'Filete de pollo',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        null,
        '00105',
        'products/filete-pollo.jpg',
    );

    expect($product->image_path)->toBe('products/filete-pollo.jpg')
        ->and($product->imageUrl())->toContain('/storage/products/filete-pollo.jpg');

    expect(fn () => (new CreateProductAction)->execute(
        'Ruta inválida',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        null,
        null,
        '../etc/passwd',
    ))->toThrow(InvalidArgumentException::class);
});

it('shows a clear Spanish error when creating a product with a duplicate PLU code', function () {
    prUser('administrador');

    (new CreateProductAction)->execute(
        'Lomito',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        null,
        '00105',
    );

    $component = Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Solomo',
            'plu_code' => '00105',
            'product_type' => ProductType::Derived->value,
            'unit' => Unit::Kilogram->value,
            'product_category' => ProductCategory::NaturalMeat->value,
        ])
        ->call('create')
        ->assertHasFormErrors(['plu_code' => 'unique']);

    $errors = $component->instance()->getErrorBag()->get('data.plu_code');

    expect($errors)->toContain('Este código PLU ya está asignado a otro producto.')
        ->and($errors)->not->toContain('validation.unique')
        ->and(Product::count())->toBe(1);
});

it('imports products from a CSV file via the ListProducts header action', function () {
    prUser('administrador');

    $csv = "name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."Lomito,00101,derived,kg,natural_meat,USD,10.50,9.50\n"
        ."Jamón,00301,resale,kg,charcuteria,USD,7.90,7.10\n";

    $file = UploadedFile::fake()->createWithContent('productos.csv', $csv);

    Livewire::test(ListProducts::class)
        ->callAction('importCsv', data: ['csv_file' => $file])
        ->assertNotified('Se importaron 2 productos');

    expect(Product::count())->toBe(2)
        ->and(Product::where('plu_code', '00101')->exists())->toBeTrue()
        ->and(Product::where('plu_code', '00301')->exists())->toBeTrue();
});

it('imports nothing and notifies errors when the uploaded CSV has a duplicate PLU', function () {
    prUser('administrador');

    (new CreateProductAction)->execute('Existente', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = "name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."Nuevo válido,00102,derived,kg,natural_meat,USD,8.00,7.00\n"
        ."Repetido,00101,derived,kg,natural_meat,USD,9.00,8.00\n";

    $file = UploadedFile::fake()->createWithContent('productos.csv', $csv);

    Livewire::test(ListProducts::class)
        ->callAction('importCsv', data: ['csv_file' => $file])
        ->assertNotified('No se importó ningún producto');

    expect(Product::count())->toBe(1)
        ->and(Product::where('name', 'Nuevo válido')->exists())->toBeFalse();
});

it('updates existing products and creates new ones when update_existing is checked in ListProducts', function () {
    prUser('administrador');

    $existing = (new CreateProductAction)->execute('Lomito viejo', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = "id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."{$existing->id},Lomito nuevo,00101,derived,kg,natural_meat,USD,11.50,10.50\n"
        .",Costilla nueva,,derived,kg,natural_meat,USD,7.00,6.50\n";

    $file = UploadedFile::fake()->createWithContent('productos.csv', $csv);

    Livewire::test(ListProducts::class)
        ->callAction('importCsv', data: ['csv_file' => $file, 'update_existing' => true])
        ->assertNotified('Importación completada: 1 creados, 1 actualizados');

    expect($existing->fresh()->name)->toBe('Lomito nuevo')
        ->and($existing->fresh()->priceFor(PriceList::Detail->value)->amount)->toBe('11.5000')
        ->and(Product::where('name', 'Costilla nueva')->exists())->toBeTrue();
});

it('downloads an empty CSV template and exports current products from ListProducts', function () {
    prUser('administrador');

    $product = (new CreateProductAction)->execute('Riñón de res', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00105');
    (new SetProductPriceAction)->execute($product, PriceList::Detail, '6.5000', 'USD');

    Livewire::test(ListProducts::class)
        ->callAction('downloadCsvTemplate')
        ->assertFileDownloaded('productos-plantilla.csv');

    Livewire::test(ListProducts::class)
        ->callAction('exportCsv')
        ->assertFileDownloaded('productos-'.now()->format('Y-m-d').'.csv');
});
