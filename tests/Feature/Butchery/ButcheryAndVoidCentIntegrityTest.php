<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CloseButcheryOrderAction;
use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Butchery\Actions\VoidButcheryOrderAction;
use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\SetProductPriceAction;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Purchasing\Actions\CreatePurchaseAction;
use App\Domain\Purchasing\Actions\ReceivePurchaseAction;
use App\Domain\Purchasing\Actions\VoidPurchaseAction;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('absorbs rounding remainder when emptying a batch into butchery and reverses exact cents on void [C9]', function () {
    (new RegisterExchangeRateAction)->execute('100.0000', 'manual');

    $user = User::factory()->create();
    $supplier = Supplier::factory()->create();
    $raw = (new CreateProductAction)->execute('Pollo entero', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);
    $cut = (new CreateProductAction)->execute('Filete', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);
    (new SetProductPriceAction)->execute($cut, PriceList::Detail, '6.5000', 'USD', $user->id);

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $raw->id,
        name: 'Plantilla',
        expectedShrinkagePercent: '0.00',
        lines: [['cut_product_id' => $cut->id, 'expected_yield_percent' => '100.00']],
        createdByUserId: $user->id,
    );

    // 300 kg por $100.00 -> unit_cost = 0.3333 (300 × 0.3333 = 99.99: diferencia de $0.01 si no se guarda total_cost).
    $purchase = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-CENT-1',
        invoiceDate: now(),
        lines: [['product_id' => $raw->id, 'invoiced_weight_kg' => '300.000', 'line_amount' => '100.00']],
    );
    $pLine = $purchase->lines->firstOrFail();

    (new ReceivePurchaseAction)->execute(
        $purchase,
        [$pLine->id => ['received_weight_kg' => '300.000', 'received_pieces' => null, 'expires_on' => null]],
        $user->id,
    );

    $batchId = $pLine->fresh()->batch_id;
    $stock = new StockBalance;

    $order = (new OpenButcheryOrderAction)->execute($batchId, '300.000', $user->id);

    expect($stock->forBatch($batchId))->toBe('0.000')
        ->and($stock->valueForBatch($batchId)->toInternalString())->toBe('0.00')
        ->and($order->inputCost()->toInternalString())->toBe('100.00');

    $orderLine = $order->lines->firstOrFail();
    (new RegisterButcheryOutputWeightAction)->execute($orderLine->id, '290.000');
    $closed = (new CloseButcheryOrderAction)->execute($order->id, $user->id);
    $outputBatchId = $closed->lines->firstOrFail()->output_batch_id;

    expect((string) $closed->lines->firstOrFail()->allocated_cost)->toBe('100.00')
        ->and($stock->valueForBatch($outputBatchId)->toInternalString())->toBe('100.00');

    // Al anular la orden cerrada, el lote de entrada recupera exactos $100.00 y el de salida queda en exactos $0.00.
    (new VoidButcheryOrderAction)->execute($closed->id, 'Prueba de reverso exacto', $user->id);

    expect($stock->forBatch($batchId))->toBe('300.000')
        ->and($stock->valueForBatch($batchId)->toInternalString())->toBe('100.00')
        ->and($stock->forBatch($outputBatchId))->toBe('0.000')
        ->and($stock->valueForBatch($outputBatchId)->toInternalString())->toBe('0.00');
});

it('leaves exact 0.00 batch value after voiding a purchase with repeating unit cost [C9]', function () {
    (new RegisterExchangeRateAction)->execute('100.0000', 'manual');

    $user = User::factory()->create();
    $supplier = Supplier::factory()->create();
    $raw = (new CreateProductAction)->execute('Res en canal', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    $purchase = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'FAC-VOID-300',
        invoiceDate: now(),
        lines: [['product_id' => $raw->id, 'invoiced_weight_kg' => '300.000', 'line_amount' => '100.00']],
    );
    $pLine = $purchase->lines->firstOrFail();

    (new ReceivePurchaseAction)->execute(
        $purchase,
        [$pLine->id => ['received_weight_kg' => '300.000', 'received_pieces' => null, 'expires_on' => null]],
        $user->id,
    );

    $batchId = $pLine->fresh()->batch_id;
    (new VoidPurchaseAction)->execute($purchase->fresh(), 'Error de factura', $user->id);

    $stock = new StockBalance;
    expect($stock->forBatch($batchId))->toBe('0.000')
        ->and($stock->valueForBatch($batchId)->toInternalString())->toBe('0.00');
});
