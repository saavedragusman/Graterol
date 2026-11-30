<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\ConsumeStockFefoAction;
use App\Domain\Inventory\Actions\RestoreStockFromSaleAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('consumes piece-unit products with whole quantities and rejects fractional pieces [BR-14][BR-18]', function () {
    $user = User::factory()->create();
    $product = Product::create([
        'name' => 'Bandeja de huevos',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Piece,
        'product_category' => ProductCategory::Other,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $batch = Batch::create([
        'code' => 'L-9001',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 9001,
        'unit' => 'piece',
        'unit_cost' => '4.5000',
        'total_cost' => '45.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '4.5000',
        'total_cost' => '45.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase',
        'reference_id' => 9001,
        'reason' => 'Recepción inicial',
        'occurred_at' => now(),
    ]);

    $action = new ConsumeStockFefoAction;

    expect(fn () => $action->execute($product->id, '1.500', MovementType::SaleOut, 'sale', 1, $user->id))
        ->toThrow(InvalidArgumentException::class, 'entera');

    $consumption = $action->execute($product->id, '3.000', MovementType::SaleOut, 'sale', 1, $user->id);

    expect($consumption->totalCost->toInternalString())->toBe('13.50')
        ->and($consumption->needsInventoryAdjustment)->toBeFalse()
        ->and((new StockBalance)->forBatch($batch->id))->toBe('7.000');
});

it('forces offline consumption without losing sale when stock or batches are missing and flags adjustment [BR-17][BR-26]', function () {
    $user = User::factory()->create();
    $productNoBatch = Product::create([
        'name' => 'Chorizo artesanal',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '16.00',
        'is_tax_exempt' => false,
        'active' => true,
    ]);

    $action = new ConsumeStockFefoAction;

    // Online bloquea sin lotes:
    expect(fn () => $action->execute($productNoBatch->id, '1.000', MovementType::SaleOut, 'sale', 10, $user->id))
        ->toThrow(RuntimeException::class);

    // Offline sincronizado acepta con costo 0.00 y marca needsInventoryAdjustment:
    $offline = $action->execute($productNoBatch->id, '1.000', MovementType::SaleOut, 'sale', 10, $user->id, 'Sync offline', allowForceForOffline: true);

    expect($offline->allocations)->toBe([])
        ->and($offline->totalCost->toInternalString())->toBe('0.00')
        ->and($offline->needsInventoryAdjustment)->toBeTrue();
});

it('restores exact consumed batches and costs on sale void or return [C10][BR-03]', function () {
    $user = User::factory()->create();
    $product = Product::create([
        'name' => 'Filete de pollo',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $batch = Batch::create([
        'code' => 'L-9002',
        'product_id' => $product->id,
        'source_type' => 'butchery_order_line',
        'source_id' => 9002,
        'unit' => 'kg',
        'unit_cost' => '3.5000',
        'total_cost' => '35.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::ButcheryOut->value,
        'unit_cost' => '3.5000',
        'total_cost' => '35.00',
        'user_id' => $user->id,
        'reference_type' => 'butchery_order',
        'reference_id' => 9002,
        'reason' => 'Salida de despiece',
        'occurred_at' => now(),
    ]);

    (new ConsumeStockFefoAction)->execute($product->id, '2.000', MovementType::SaleOut, 'sale', 55, $user->id);
    expect((new StockBalance)->forBatch($batch->id))->toBe('8.000');

    (new RestoreStockFromSaleAction)->restoreAllForSale(55, $user->id, 'Anulación por error de cobro');
    expect((new StockBalance)->forBatch($batch->id))->toBe('10.000')
        ->and(InventoryMovement::where('reference_type', 'sale')->where('reference_id', 55)->where('type', MovementType::SaleVoid->value)->count())->toBe(1);
});
