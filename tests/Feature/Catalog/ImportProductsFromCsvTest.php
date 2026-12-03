<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\CreateProductWithPricesAction;
use App\Domain\Catalog\Actions\ExportProductsToCsvAction;
use App\Domain\Catalog\Actions\ImportProductsFromCsvAction;
use App\Domain\Catalog\Exceptions\CsvImportValidationException;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('imports products and prices from a valid CSV and applies VAT by category [BR-04, BR-05]', function () {
    $csv = <<<'CSV'
id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price
,Canal de res,,raw_material,kg,natural_meat,,,
,Lomito,00101,derived,kg,natural_meat,USD,10.50,9.50
,Jamón de pierna,00301,resale,kg,charcuteria,USD,7.90,7.10
,Carbón 3 kg,00401,resale,piece,other,USD,3.50,
CSV;

    $result = (new ImportProductsFromCsvAction)->execute($csv);

    expect($result->created)->toBe(4)
        ->and($result->updated)->toBe(0)
        ->and(Product::count())->toBe(4);

    $lomito = Product::where('name', 'Lomito')->firstOrFail();
    expect($lomito->plu_code)->toBe('00101')
        ->and($lomito->product_type)->toBe(ProductType::Derived)
        ->and($lomito->unit)->toBe(Unit::Kilogram)
        ->and($lomito->is_tax_exempt)->toBeTrue()
        ->and($lomito->tax_rate)->toBe('0.00')
        ->and($lomito->priceFor(PriceList::Detail->value)->amount)->toBe('10.5000')
        ->and($lomito->priceFor(PriceList::Wholesale->value)->amount)->toBe('9.5000');

    $jamon = Product::where('name', 'Jamón de pierna')->firstOrFail();
    expect($jamon->is_tax_exempt)->toBeFalse()
        ->and($jamon->tax_rate)->toBe('16.00');

    $canal = Product::where('name', 'Canal de res')->firstOrFail();
    expect($canal->plu_code)->toBeNull()
        ->and($canal->prices()->count())->toBe(0);
});

it('accepts UTF-8 BOM, semicolon delimiter, Spanish aliases, and decimal commas', function () {
    $csv = "\xEF\xBB\xBFname;plu_code;product_type;unit;product_category;price_currency;detail_price;wholesale_price\n"
        ."Solomo;00102;derivado;kilogramo;carne natural;USD;8,25;7,50\n"
        ."Queso;00302;reventa;pieza;charcutería;VES;450,00;\n";

    $result = (new ImportProductsFromCsvAction)->execute($csv);

    expect($result->created)->toBe(2)
        ->and($result->updated)->toBe(0);

    $solomo = Product::where('name', 'Solomo')->firstOrFail();
    expect($solomo->product_type)->toBe(ProductType::Derived)
        ->and($solomo->unit)->toBe(Unit::Kilogram)
        ->and($solomo->product_category)->toBe(ProductCategory::NaturalMeat)
        ->and($solomo->priceFor(PriceList::Detail->value)->amount)->toBe('8.2500');
});

it('rejects the entire CSV when a PLU already exists and updateExisting is false', function () {
    (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = <<<'CSV'
name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price
Solomo,00102,derived,kg,natural_meat,USD,8.20,7.40
Punta trasera,00101,derived,kg,natural_meat,USD,9.00,8.00
CSV;

    expect(fn () => (new ImportProductsFromCsvAction)->execute($csv))
        ->toThrow(CsvImportValidationException::class, '00101');

    expect(Product::count())->toBe(1)
        ->and(Product::where('name', 'Solomo')->exists())->toBeFalse();
});

it('rejects the entire CSV when an ID is provided and updateExisting is false', function () {
    $existing = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = "id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."{$existing->id},Lomito nuevo,00101,derived,kg,natural_meat,USD,12.00,11.00\n";

    expect(fn () => (new ImportProductsFromCsvAction)->execute($csv, false))
        ->toThrow(CsvImportValidationException::class, 'Actualizar existentes');

    expect($existing->fresh()->name)->toBe('Lomito');
});

it('rejects the entire CSV when a PLU is duplicated inside the same file (all-or-nothing)', function () {
    $csv = <<<'CSV'
name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price
Solomo,00102,derived,kg,natural_meat,USD,8.20,7.40
Punta trasera,00102,derived,kg,natural_meat,USD,9.00,8.00
CSV;

    expect(fn () => (new ImportProductsFromCsvAction)->execute($csv))
        ->toThrow(CsvImportValidationException::class, 'repetido en el archivo');

    expect(Product::count())->toBe(0);
});

it('rejects the entire CSV when any row has invalid data or missing required headers', function () {
    $badRowCsv = <<<'CSV'
name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price
Lomito,00101,derived,kg,natural_meat,USD,10.50,9.50
Malo,00102,invalido,litros,otra_cosa,EUR,-5,abc
CSV;

    try {
        (new ImportProductsFromCsvAction)->execute($badRowCsv);
        test()->fail('Se esperaba CsvImportValidationException.');
    } catch (CsvImportValidationException $e) {
        expect(count($e->errors))->toBeGreaterThanOrEqual(4);
    }

    expect(Product::count())->toBe(0);

    expect(fn () => (new ImportProductsFromCsvAction)->execute("name,unit\nLomito,kg\n"))
        ->toThrow(CsvImportValidationException::class, 'Faltan columnas obligatorias');
});

it('imports the sample template CSV stored in report/productos-plantilla.csv cleanly', function () {
    $content = file_get_contents(base_path('report/productos-plantilla.csv'));
    expect($content)->toBeString();

    $result = (new ImportProductsFromCsvAction)->execute($content);

    expect($result->created)->toBeGreaterThan(0)
        ->and($result->updated)->toBe(0)
        ->and(Product::count())->toBe($result->created);
});

it('converts Windows-1252 CSV files with ñ and accents to UTF-8 automatically', function () {
    $utf8Csv = "name;plu_code;product_type;unit;product_category;price_currency;detail_price;wholesale_price\n"
        ."Riñón de res;00501;derivado;kg;carne natural;USD;4,50;4,00\n"
        ."Jamón añejo;00502;reventa;kg;charcutería;USD;9,25;8,50\n";

    $win1252Csv = mb_convert_encoding($utf8Csv, 'Windows-1252', 'UTF-8');
    expect(mb_check_encoding($win1252Csv, 'UTF-8'))->toBeFalse();

    $result = (new ImportProductsFromCsvAction)->execute($win1252Csv);

    expect($result->created)->toBe(2)
        ->and(Product::where('plu_code', '00501')->firstOrFail()->name)->toBe('Riñón de res')
        ->and(Product::where('plu_code', '00502')->firstOrFail()->name)->toBe('Jamón añejo')
        ->and(Product::where('plu_code', '00502')->firstOrFail()->product_category)->toBe(ProductCategory::Charcuteria);
});

it('updates only name and prices by ID or PLU and creates new rows when updateExisting is true', function () {
    $byId = (new CreateProductWithPricesAction)->execute(
        'Lomito viejo',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        '9.0000',
        '8.0000',
        'USD',
        '00101',
    );
    $byPlu = (new CreateProductWithPricesAction)->execute(
        'Jamón viejo',
        ProductType::Resale,
        Unit::Kilogram,
        ProductCategory::Charcuteria,
        '7.0000',
        '6.5000',
        'USD',
        '00301',
    );

    $csv = "id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."{$byId->id},Lomito premium,99999,resale,piece,other,USD,12.50,\n"
        .",Jamón de pierna,00301,,,,USD,8.40,7.80\n"
        .",Producto nuevo sin PLU,,raw_material,kg,natural_meat,,,\n"
        .",Producto nuevo con PLU,00999,derived,kg,natural_meat,USD,6.00,5.50\n";

    $result = (new ImportProductsFromCsvAction)->execute($csv, true);

    expect($result->created)->toBe(2)
        ->and($result->updated)->toBe(2)
        ->and(Product::count())->toBe(4);

    // Solo cambia nombre y precio detal; mantiene tipo, unidad, categoría, PLU y precio mayor previos.
    $freshById = $byId->fresh();
    expect($freshById->name)->toBe('Lomito premium')
        ->and($freshById->plu_code)->toBe('00101')
        ->and($freshById->product_type)->toBe(ProductType::Derived)
        ->and($freshById->unit)->toBe(Unit::Kilogram)
        ->and($freshById->product_category)->toBe(ProductCategory::NaturalMeat)
        ->and($freshById->priceFor(PriceList::Detail->value)->amount)->toBe('12.5000')
        ->and($freshById->priceFor(PriceList::Wholesale->value)->amount)->toBe('8.0000');

    $freshByPlu = $byPlu->fresh();
    expect($freshByPlu->name)->toBe('Jamón de pierna')
        ->and($freshByPlu->priceFor(PriceList::Detail->value)->amount)->toBe('8.4000')
        ->and($freshByPlu->priceFor(PriceList::Wholesale->value)->amount)->toBe('7.8000');
});

it('blocks the entire import when an ID does not exist even if updateExisting is true', function () {
    $existing = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = "id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price\n"
        ."{$existing->id},Lomito nuevo,00101,derived,kg,natural_meat,USD,12.00,11.00\n"
        ."999999,Fantasma,,derived,kg,natural_meat,USD,5.00,4.00\n";

    expect(fn () => (new ImportProductsFromCsvAction)->execute($csv, true))
        ->toThrow(CsvImportValidationException::class, 'ID 999999');

    expect($existing->fresh()->name)->toBe('Lomito')
        ->and(Product::count())->toBe(1);
});

it('blocks the entire import when the same product is targeted twice in the same CSV', function () {
    $existing = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat, null, '00101');

    $csv = "id,name,plu_code,price_currency,detail_price\n"
        ."{$existing->id},Lomito A,,USD,10.00\n"
        .",Lomito B,00101,USD,11.00\n";

    expect(fn () => (new ImportProductsFromCsvAction)->execute($csv, true))
        ->toThrow(CsvImportValidationException::class, 'aparece repetido en el archivo');

    expect($existing->fresh()->name)->toBe('Lomito');
});

it('exports an empty CSV template with UTF-8 BOM and exact headers', function () {
    $csv = (new ExportProductsToCsvAction)->emptyTemplate();

    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue();

    $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv)), fn (string $line): bool => $line !== ''));
    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toBe('id,name,plu_code,product_type,unit,product_category,price_currency,detail_price,wholesale_price');
});

it('exports current products and supports a full export -> edit -> re-import round-trip', function () {
    $lomito = (new CreateProductWithPricesAction)->execute(
        'Lomito de res',
        ProductType::Derived,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
        '10.5000',
        '9.5000',
        'USD',
        '00101',
    );
    $canal = (new CreateProductAction)->execute(
        'Canal de res',
        ProductType::RawMaterial,
        Unit::Kilogram,
        ProductCategory::NaturalMeat,
    );

    $exported = (new ExportProductsToCsvAction)->execute();

    expect($exported)->toContain("{$lomito->id},\"Lomito de res\",00101,derived,kg,natural_meat,USD,10.50,9.50")
        ->and($exported)->toContain("{$canal->id},\"Canal de res\",,raw_material,kg,natural_meat,,,");

    // Simulamos editar el CSV exportado: cambiamos precio y nombre del lomito y reimportamos.
    $edited = str_replace(
        ['"Lomito de res"', '10.50,9.50'],
        ['"Lomito especial"', '11.25,10.00'],
        $exported,
    );

    $result = (new ImportProductsFromCsvAction)->execute($edited, true);

    expect($result->created)->toBe(0)
        ->and($result->updated)->toBe(2)
        ->and($lomito->fresh()->name)->toBe('Lomito especial')
        ->and($lomito->fresh()->priceFor(PriceList::Detail->value)->amount)->toBe('11.2500')
        ->and($lomito->fresh()->priceFor(PriceList::Wholesale->value)->amount)->toBe('10.0000')
        ->and($canal->fresh()->name)->toBe('Canal de res');
});
