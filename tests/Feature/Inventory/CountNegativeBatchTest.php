<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\ConfirmInventoryCountAction;
use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterCountedWeightAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Filament\Resources\InventoryCountResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('includes negative-balance batches in countableBatches and allows resolving them via inventory count [BR-16][BR-17]', function () {
    $user = User::factory()->create();
    $product = (new CreateProductAction)->execute('Filete de pollo', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    $negativeBatch = Batch::create([
        'code' => 'L-NEG-1',
        'product_id' => $product->id,
        'unit' => 'kg',
        'source_type' => 'purchase_line',
        'source_id' => 1,
        'total_cost' => '20.00',
        'unit_cost' => '4.0000',
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $negativeBatch->id,
        'type' => MovementType::PurchaseIn->value,
        'quantity' => '5.000',
        'unit_cost' => '4.0000',
        'total_cost' => '20.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase_line',
        'reference_id' => 1,
        'occurred_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $negativeBatch->id,
        'type' => MovementType::SaleOut->value,
        'quantity' => '-7.000',
        'unit_cost' => '4.0000',
        'total_cost' => '-20.00',
        'user_id' => $user->id,
        'reference_type' => 'sale',
        'reference_id' => 1,
        'occurred_at' => now(),
    ]);

    $stock = new StockBalance;

    expect($stock->forBatch($negativeBatch->id))->toBe('-2.000')
        ->and($stock->activeBatches()->pluck('id')->all())->not->toContain($negativeBatch->id)
        ->and($stock->countableBatches()->pluck('id')->all())->toContain($negativeBatch->id)
        ->and(InventoryCountResource::countableBatchIds())->toContain($negativeBatch->id);

    // Abrir conteo sin IDs explícitos incluye el lote negativo, pesarlo en 0 y confirmar lo regulariza.
    $count = (new OpenInventoryCountAction($stock))->execute([], $user->id);
    $line = $count->lines()->where('batch_id', $negativeBatch->id)->firstOrFail();

    (new RegisterCountedWeightAction)->execute($line->id, '0.000', $user->id, $user->id);
    (new ConfirmInventoryCountAction)->execute($count->id, $user->id);

    expect($stock->forBatch($negativeBatch->id))->toBe('0.000');
});
