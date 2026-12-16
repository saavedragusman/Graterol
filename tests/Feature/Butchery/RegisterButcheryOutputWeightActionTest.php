<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// BR-09: el carnicero pesa cada corte; puede ser 0.

it('saves the actual weight of a cut, including zero [BR-09]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');
    $muslo = createCut('Muslo');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '3.00',
        lines: [
            ['cut_product_id' => $filete->id, 'expected_yield_percent' => '60.00'],
            ['cut_product_id' => $muslo->id, 'expected_yield_percent' => '37.00'],
        ],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '20.000',
        totalCost: '56.0000',
        currency: 'VES',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '20.000',
        butcherId: $user->id,
    );

    $filteLine = $order->lines->firstWhere('cut_product_id', $filete->id);
    $musloLine = $order->lines->firstWhere('cut_product_id', $muslo->id);

    $updated = (new RegisterButcheryOutputWeightAction)->execute($filteLine->id, '12.300');
    expect($updated->actual_weight_kg)->toBe('12.300');

    $updatedZero = (new RegisterButcheryOutputWeightAction)->execute($musloLine->id, '0.000');
    expect($updatedZero->actual_weight_kg)->toBe('0.000');
});

it('rejects registering weight on a line of a closed order [C12]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '0.00',
        lines: [['cut_product_id' => $filete->id, 'expected_yield_percent' => '100.00']],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '10.000',
        totalCost: '20.0000',
        currency: 'VES',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '10.000',
        butcherId: $user->id,
    );

    $order->update(['status' => 'closed']);
    $line = $order->lines->first();

    $register = fn () => (new RegisterButcheryOutputWeightAction)->execute($line->id, '5.000');

    expect($register)->toThrow(RuntimeException::class);
});

it('rejects registering weight on a line of a voided order [C12]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '0.00',
        lines: [['cut_product_id' => $filete->id, 'expected_yield_percent' => '100.00']],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '10.000',
        totalCost: '20.0000',
        currency: 'VES',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '10.000',
        butcherId: $user->id,
    );

    $order->update(['status' => 'voided']);
    $line = $order->lines->first();

    $register = fn () => (new RegisterButcheryOutputWeightAction)->execute($line->id, '5.000');

    expect($register)->toThrow(RuntimeException::class);
});

it('rejects a negative weight [BR-09]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '0.00',
        lines: [['cut_product_id' => $filete->id, 'expected_yield_percent' => '100.00']],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '10.000',
        totalCost: '20.0000',
        currency: 'VES',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '10.000',
        butcherId: $user->id,
    );

    $line = $order->lines->first();

    $register = fn () => (new RegisterButcheryOutputWeightAction)->execute($line->id, '-1.000');

    expect($register)->toThrow(InvalidArgumentException::class);
});

it('rejects registering a weight that makes total outputs exceed input weight and allows correcting an existing line [BR-10]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');
    $muslo = createCut('Muslo');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '0.00',
        lines: [
            ['cut_product_id' => $filete->id, 'expected_yield_percent' => '60.00'],
            ['cut_product_id' => $muslo->id, 'expected_yield_percent' => '40.00'],
        ],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '50.000',
        totalCost: '100.0000',
        currency: 'USD',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '50.000',
        butcherId: $user->id,
    );

    $fileteLine = $order->lines->firstWhere('cut_product_id', $filete->id);
    $musloLine = $order->lines->firstWhere('cut_product_id', $muslo->id);

    (new RegisterButcheryOutputWeightAction)->execute($fileteLine->id, '49.000');

    // 49 + 2 = 51 > 50 → debe rechazarse desde el registro.
    expect(fn () => (new RegisterButcheryOutputWeightAction)->execute($musloLine->id, '2.000'))
        ->toThrow(RuntimeException::class, 'superan los kg de entrada');

    expect($musloLine->fresh()->actual_weight_kg)->toBeNull();

    // Corregir el corte existente hacia abajo (de 49 a 30) sí funciona y libera espacio para el otro corte.
    (new RegisterButcheryOutputWeightAction)->execute($fileteLine->id, '30.000');
    (new RegisterButcheryOutputWeightAction)->execute($musloLine->id, '18.500');

    expect($fileteLine->fresh()->actual_weight_kg)->toBe('30.000')
        ->and($musloLine->fresh()->actual_weight_kg)->toBe('18.500');
});

it('calculates and persists deviation_percent immediately when registering or editing a cut weight [BR-11]', function () {
    $user = User::factory()->create();
    $chicken = createRawMaterial();
    $filete = createCut('Filete');

    (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $chicken->id,
        name: 'Pollo entero',
        expectedShrinkagePercent: '0.00',
        lines: [['cut_product_id' => $filete->id, 'expected_yield_percent' => '100.00']],
        createdByUserId: $user->id,
    );

    $batch = (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $chicken->id,
        pieces: null,
        receivedWeightKg: '20.000',
        totalCost: '40.00',
        currency: 'USD',
        exchangeRate: '85.5000',
        userId: $user->id,
    );

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '20.000',
        butcherId: $user->id,
    );

    $line = $order->lines->firstOrFail();

    // 19.000 de 20.000 = 95.00 % frente a 100.00 % esperado → desviación -5.00 pts.
    $first = (new RegisterButcheryOutputWeightAction)->execute($line->id, '19.000');
    expect($first->deviation_percent)->toBe('-5.00');

    // Al editar el peso a 19.800 (99.00 %), la desviación se recalcula de inmediato a -1.00 pts.
    $edited = (new RegisterButcheryOutputWeightAction)->execute($line->id, '19.800');
    expect($edited->deviation_percent)->toBe('-1.00');
});
