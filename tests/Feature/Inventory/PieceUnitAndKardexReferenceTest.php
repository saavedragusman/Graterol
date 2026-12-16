<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterCountedWeightAction;
use App\Domain\Inventory\Actions\RegisterShrinkageAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\BatchKardex;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rejects fractional quantities for piece products in shrinkage and inventory counts while allowing whole numbers [BR-04][BR-15][BR-16]', function () {
    $user = User::factory()->create();

    $pieceProduct = Product::create([
        'name' => 'Bandeja huevos 30u',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Piece,
        'product_category' => ProductCategory::Other,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $batch = Batch::create([
        'code' => 'L-8801',
        'product_id' => $pieceProduct->id,
        'source_type' => 'purchase_line',
        'source_id' => 8801,
        'unit' => 'piece',
        'unit_cost' => '3.0000',
        'total_cost' => '30.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '3.0000',
        'total_cost' => '30.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase_line',
        'reference_id' => 8801,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    // Merma fraccionada rechazada; entera aceptada.
    expect(fn () => (new RegisterShrinkageAction)->execute(
        batchId: $batch->id,
        type: MovementType::ShrinkageExpiry,
        kg: '1.500',
        reason: 'Bandeja rota',
        responsibleUserId: $user->id,
        userId: $user->id,
    ))->toThrow(InvalidArgumentException::class, 'Para productos por pieza la cantidad debe ser entera.');

    $shrinkage = (new RegisterShrinkageAction)->execute(
        batchId: $batch->id,
        type: MovementType::ShrinkageExpiry,
        kg: '2.000',
        reason: 'Dos bandejas rotas',
        responsibleUserId: $user->id,
        userId: $user->id,
    );
    expect((string) $shrinkage->quantity)->toBe('-2.000');

    // Conteo físico: cantidad fraccionada rechazada; entera (y cero) aceptadas.
    $count = (new OpenInventoryCountAction)->execute([$batch->id], $user->id);
    $line = $count->lines()->firstOrFail();

    expect(fn () => (new RegisterCountedWeightAction)->execute(
        lineId: $line->id,
        countedKg: '7.250',
        responsibleUserId: $user->id,
        userId: $user->id,
    ))->toThrow(InvalidArgumentException::class, 'Para productos por pieza la cantidad debe ser entera.');

    $weighed = (new RegisterCountedWeightAction)->execute(
        lineId: $line->id,
        countedKg: '7.000',
        responsibleUserId: $user->id,
        userId: $user->id,
    );
    expect((string) $weighed->counted_weight_kg)->toBe('7.000');

    $weighedZero = (new RegisterCountedWeightAction)->execute(
        lineId: $line->id,
        countedKg: '0.000',
        responsibleUserId: $user->id,
        userId: $user->id,
    );
    expect((string) $weighedZero->counted_weight_kg)->toBe('0.000');
});

it('resolves sale and sale_return document references in BatchKardex [BR-14][C10]', function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);

    $user = User::factory()->create();

    ExchangeRate::create([
        'rate' => '100.00',
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => now()->subHour(),
    ]);

    $product = Product::create([
        'name' => 'Muslo fresco',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $product->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '4.0000',
        'currency' => 'USD',
    ]);

    $batch = Batch::create([
        'code' => 'L-8802',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 8802,
        'unit' => 'kg',
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase_line',
        'reference_id' => 8802,
        'reason' => 'Stock inicial',
        'occurred_at' => now()->subMinutes(10),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($user->id);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-19777888',
            'name' => 'Cliente Kardex',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '1200.00']],
    ], $user->id)->sale;

    app(ReturnSaleAction::class)->execute(
        sale: $sale,
        lines: [['sale_line_id' => $sale->lines->firstOrFail()->id, 'quantity' => '1.000', 'restock' => true]],
        userId: $user->id,
        reason: 'Devolución parcial',
    );

    $kardex = (new BatchKardex)->forBatch($batch->load('product'));
    $references = array_column($kardex['rows'], 'reference');

    expect($references)->toContain('Venta '.$sale->code)
        ->toContain('Devolución '.$sale->code);
});
