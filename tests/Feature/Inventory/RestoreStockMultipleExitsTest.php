<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\RestoreStockFromSaleAction;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('restores exact cent cost across successive partial returns when a sale has multiple exits on the same batch [C9]', function () {
    $user = User::factory()->create();
    $product = (new CreateProductAction)->execute('Solomo', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    $batch = Batch::create([
        'code' => 'L-MULTI-1',
        'product_id' => $product->id,
        'unit' => 'kg',
        'source_type' => 'purchase_line',
        'source_id' => 1,
        'total_cost' => '20.00',
        'unit_cost' => '3.3333',
        'currency' => 'USD',
        'exchange_rate' => '100.00',
        'received_at' => now(),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'type' => MovementType::PurchaseIn->value,
        'quantity' => '6.000',
        'unit_cost' => '3.3333',
        'total_cost' => '20.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase_line',
        'reference_id' => 1,
        'occurred_at' => now(),
    ]);

    // Dos salidas de la misma venta #99 sobre el mismo lote: 3 kg ($10.00) + 3 kg ($10.00).
    foreach ([1, 2] as $_) {
        InventoryMovement::create([
            'batch_id' => $batch->id,
            'type' => MovementType::SaleOut->value,
            'quantity' => '-3.000',
            'unit_cost' => '3.3333',
            'total_cost' => '-10.00',
            'user_id' => $user->id,
            'reference_type' => 'sale',
            'reference_id' => 99,
            'occurred_at' => now(),
        ]);
    }

    // Crear venta y dos filas mínimas en sale_returns para las devoluciones parciales.
    $sessionId = DB::table('cash_sessions')->insertGetId([
        'user_id' => $user->id, 'status' => 'open',
        'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sales')->insert([
        'id' => 99, 'code' => 'V-0099', 'client_uuid' => '00000000-0000-4000-8000-000000000099',
        'cash_session_id' => $sessionId, 'user_id' => $user->id, 'status' => 'confirmed',
        'payment_condition' => 'cash', 'price_list' => 'detail', 'exchange_rate' => '100.00',
        'exempt_subtotal_ves' => '2000.00', 'tax_total_ves' => '0.00',
        'total_ves' => '2000.00', 'total_usd' => '20.00',
        'paid_total_ves' => '2000.00', 'change_amount' => '0.00',
        'credit_amount_usd' => '0.00', 'sold_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $return1Id = DB::table('sale_returns')->insertGetId([
        'sale_id' => 99, 'user_id' => $user->id, 'reason' => 'Parcial 1',
        'total_ves' => '1333.33', 'total_usd' => '13.33', 'exchange_rate' => '100.00',
        'returned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $return2Id = DB::table('sale_returns')->insertGetId([
        'sale_id' => 99, 'user_id' => $user->id, 'reason' => 'Parcial 2',
        'total_ves' => '666.67', 'total_usd' => '6.67', 'exchange_rate' => '100.00',
        'returned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $restore = new RestoreStockFromSaleAction;
    $restore->restorePartialForReturn(99, $return1Id, $product->id, '4.000', $user->id, 'Parcial 1');
    $restore->restorePartialForReturn(99, $return2Id, $product->id, '2.000', $user->id, 'Parcial 2');

    $stock = new StockBalance;
    expect($stock->forBatch($batch->id))->toBe('6.000')
        ->and($stock->valueForBatch($batch->id)->toInternalString())->toBe('20.00');
});
