<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Purchasing\Actions\CreatePurchaseAction;
use App\Domain\Purchasing\Actions\DeleteDraftPurchaseAction;
use App\Domain\Purchasing\Actions\ReceivePurchaseAction;
use App\Domain\Purchasing\Actions\UpdateDraftPurchaseAction;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\PurchaseLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('deletes a draft purchase along with its lines and rejects received purchases [C12]', function () {
    (new RolePermissionSeeder)->run();
    (new RegisterExchangeRateAction)->execute('85.5000', 'manual');

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('name', 'administrador')->first());

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $supplier = Supplier::factory()->create();
    $product = (new CreateProductAction)->execute('Pollo entero', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    $draft = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'F-DRAFT-1',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '20.000', 'line_amount' => '40.00']],
    );

    expect($admin->fresh()->can('delete', $draft))->toBeTrue()
        ->and($butcher->fresh()->can('delete', $draft))->toBeFalse();

    (new DeleteDraftPurchaseAction)->execute($draft);

    expect(Purchase::find($draft->id))->toBeNull()
        ->and(PurchaseLine::where('purchase_id', $draft->id)->count())->toBe(0);

    $received = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'F-REC-1',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '20.000', 'line_amount' => '40.00']],
    );
    $line = $received->lines->firstOrFail();

    (new ReceivePurchaseAction)->execute(
        $received,
        [$line->id => ['received_weight_kg' => '20.000', 'received_pieces' => null, 'expires_on' => null]],
        $admin->id,
    );

    expect($admin->fresh()->can('delete', $received->fresh()))->toBeFalse();

    expect(fn () => (new DeleteDraftPurchaseAction)->execute($received->fresh()))
        ->toThrow(RuntimeException::class, 'Solo se puede eliminar una compra en borrador');
});

it('rejects duplicate supplier invoice numbers cleanly in CreatePurchaseAction and UpdateDraftPurchaseAction', function () {
    (new RegisterExchangeRateAction)->execute('85.5000', 'manual');

    $supplier = Supplier::factory()->create();
    $product = (new CreateProductAction)->execute('Res en canal', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    $first = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-100',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '50.000', 'line_amount' => '150.00']],
    );

    expect(fn () => (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-100',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '10.000', 'line_amount' => '30.00']],
    ))->toThrow(RuntimeException::class, 'Ya existe una compra con ese número de factura');

    $second = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-200',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '10.000', 'line_amount' => '30.00']],
    );

    expect(fn () => (new UpdateDraftPurchaseAction)->execute($second, ['supplier_invoice_number' => $first->supplier_invoice_number]))
        ->toThrow(RuntimeException::class, 'Ya existe una compra con ese número de factura');
});

it('returns a validation error instead of 500 when confirming an already received purchase via ReceiptController', function () {
    (new RolePermissionSeeder)->run();
    (new RegisterExchangeRateAction)->execute('85.5000', 'manual');

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $supplier = Supplier::factory()->create();
    $product = (new CreateProductAction)->execute('Pollo entero', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    $purchase = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-DOUBLE',
        invoiceDate: now(),
        lines: [['product_id' => $product->id, 'invoiced_weight_kg' => '15.000', 'line_amount' => '30.00']],
    );
    $line = $purchase->lines->firstOrFail();

    (new ReceivePurchaseAction)->execute(
        $purchase,
        [$line->id => ['received_weight_kg' => '15.000', 'received_pieces' => null, 'expires_on' => null]],
        $butcher->id,
    );

    $this->actingAs($butcher->fresh())
        ->post("/purchasing/receipts/{$purchase->id}/confirm", [
            'lines' => [
                ['id' => $line->id, 'received_weight_kg' => '15.000'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('receipt');
});
