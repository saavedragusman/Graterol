<?php

declare(strict_types=1);

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Domain\Butchery\Models\ButcheryTemplate;
use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\PurchaseLine;
use App\Filament\Pages\Inventory;
use App\Models\User;
use Database\Factories\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/Support/inventoryScreenHelpers.php';

uses(RefreshDatabase::class);

// M4 4.2 · BR-14, C10: kardex del lote seleccionado, un renglón por movimiento, hora de Caracas (C13).

beforeEach(fn () => Carbon::setTestNow('2026-11-23 15:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** Lote K con cuatro movimientos de tipos distintos; saldos 20,000 → 16,600 → 15,400 → 15,900. */
function kardexLot(): array
{
    $lot = invScreenLot('L-0007', 'Costilla de cerdo', ProductType::Derived, '20.000', '93.00', '4.6500');
    $count = InventoryCount::factory()->create(['code' => 'C-0007']);
    $registrar = User::factory()->create(['name' => 'Ana Gómez']);
    $weigher = User::factory()->create(['name' => 'Juan Pérez']);

    // 20/11 22:30 en Caracas (21/11 02:30 UTC): la fecha de Caracas no es la UTC.
    invScreenMove($lot, MovementType::SaleOut, '-3.400', '-15.81', '4.6500', '2026-11-21 02:30:00', referenceType: 'sale', referenceId: 9);
    invScreenMove($lot, MovementType::ShrinkageDehydration, '-1.200', '-5.58', '4.6500', '2026-11-21 15:00:00', 'Se secó en cámara', $weigher->id, userId: $registrar->id);
    invScreenMove($lot, MovementType::CountAdjustment, '0.500', '0.00', '4.6500', '2026-11-22 13:00:00', 'Conteo semanal', $weigher->id, 'inventory_count', $count->id, $registrar->id);

    return [$lot, $registrar, $weigher];
}

it('shows no kardex until a lot is selected [BR-14]', function () {
    invScreenUser('administrador');
    kardexLot();

    Livewire::test(Inventory::class)
        ->assertSet('selectedBatchId', null)
        ->assertSee('Selecciona un lote para ver su kardex')
        ->assertDontSee('Los movimientos no se editan ni se borran');
});

it('selects a lot from the table row and shows its movements newest first [BR-14][C10]', function () {
    invScreenUser('administrador');
    [$lot] = kardexLot();

    $component = Livewire::test(Inventory::class)
        ->callTableAction('select', $lot)
        ->assertSet('selectedBatchId', $lot->id);

    invScreenExpectInOrder($component, ['Kardex · L-0007', 'Costilla de cerdo', 'Costo Bs 4,65 /kg']);
    // Más nuevo primero, con signo, saldo corrido y hora de Caracas.
    invScreenExpectInOrder($component, [
        'Ajuste por conteo', '22/11/2026 9:00 a. m.', 'Conteo C-0007', '+0,500', 'Saldo 15,900',
        'Merma por deshidratación', '21/11/2026 11:00 a. m.', '-1,200', 'Saldo 15,400',
        'Salida por venta', '20/11/2026 10:30 p. m.', '-3,400', 'Saldo 16,600',
        'Entrada por compra', '01/11/2026 8:00 a. m.', '+20,000', 'Saldo 20,000',
    ]);
    expect(invScreenVisibleText($component))
        ->toContain('Los movimientos no se editan ni se borran: un error se corrige con un movimiento inverso.');
});

it('shows the reason and the responsible name for shrinkage and count adjustments only [BR-15][C10]', function () {
    invScreenUser('administrador');
    [$lot] = kardexLot();

    $component = Livewire::test(Inventory::class)->callTableAction('select', $lot);

    invScreenExpectInOrder($component, ['Conteo semanal', 'Juan Pérez']);
    invScreenExpectInOrder($component, ['Se secó en cámara', 'Juan Pérez']);

    // El renglón de la venta y el de la entrada no llevan motivo ni responsable.
    $kardex = $component->instance()->getKardex();
    expect($kardex['rows'])->toHaveCount(4)
        ->and(array_column($kardex['rows'], 'reason'))->toBe(['Conteo semanal', 'Se secó en cámara', null, null])
        ->and(array_column($kardex['rows'], 'responsible'))->toBe(['Juan Pérez', 'Juan Pérez', null, null])
        ->and($kardex['balance'])->toBe('15.900');
});

it('shows one row per movement with the icon and tone of its type [C10]', function () {
    invScreenUser('administrador');
    [$lot] = kardexLot();

    $kardex = Livewire::test(Inventory::class)->callTableAction('select', $lot)->instance()->getKardex();

    expect(array_column($kardex['rows'], 'label'))->toBe(['Ajuste por conteo', 'Merma por deshidratación', 'Salida por venta', 'Entrada por compra'])
        ->and(array_column($kardex['rows'], 'icon'))->toBe(['heroicon-o-scale', 'heroicon-o-fire', 'heroicon-o-shopping-cart', 'heroicon-o-arrow-down-tray'])
        ->and(array_column($kardex['rows'], 'tone'))->toBe(['accent', 'warning', 'neutral', 'success'])
        ->and(array_column($kardex['rows'], 'quantity'))->toBe(['+0,500', '-1,200', '-3,400', '+20,000'])
        ->and(array_column($kardex['rows'], 'running_balance'))->toBe(['15,900', '15,400', '16,600', '20,000']);
});

it('names the butchery origin of the lot and the reference of its movements [BR-14]', function () {
    invScreenUser('administrador');
    $raw = invScreenLot('L-0010', 'Media res', ProductType::RawMaterial, '100.000', '500.00', '5.0000');
    $template = ButcheryTemplate::create([
        'raw_material_product_id' => $raw->product_id, 'name' => 'Res', 'expected_shrinkage_percent' => '10.00',
        'is_active' => true, 'created_by' => User::factory()->create()->id,
    ]);
    $order = ButcheryOrder::create([
        'code' => 'D-0118', 'batch_id' => $raw->id, 'template_id' => $template->id, 'input_weight_kg' => '100.000',
        'expected_shrinkage_percent' => '10.00', 'butcher_id' => User::factory()->create()->id, 'status' => 'closed',
    ]);
    $line = ButcheryOrderLine::create([
        'order_id' => $order->id, 'cut_product_id' => invScreenProduct('Bistec', ProductType::Derived)->id,
        'expected_yield_percent' => '30.00', 'expected_weight_kg' => '30.000',
    ]);
    $out = invScreenLot('L-0011', 'Bistec de res', ProductType::Derived, '22.000', '102.30', '4.6500');
    $out->update(['source_type' => 'butchery_order_line', 'source_id' => $line->id]);

    $component = Livewire::test(Inventory::class)->callTableAction('select', $out);
    expect(invScreenVisibleText($component))->toContain('Del despiece D-0118 · costo Bs 4,65 /kg');
});

it('keeps the kardex of a lot that already left the table [BR-14]', function () {
    invScreenUser('administrador');
    $lots = invScreenScenario();

    $component = Livewire::test(Inventory::class)->set('selectedBatchId', $lots['f']->id);
    invScreenExpectInOrder($component, ['Kardex · L-0006', 'Saldo', '0,000 kg']);
});

it('denies selecting a lot without inventory.view and ignores a tampered id [C14]', function () {
    invScreenUser('carnicero');
    [$lot] = kardexLot();

    Livewire::test(Inventory::class)->assertForbidden();

    invScreenUser('administrador');
    $component = Livewire::test(Inventory::class)->set('selectedBatchId', 999999);
    expect($component->instance()->getKardex())->toBeNull();
});

it('does not write anything when reading the kardex [C10]', function () {
    invScreenUser('administrador');
    [$lot] = kardexLot();
    $before = InventoryMovement::count();

    Livewire::test(Inventory::class)->callTableAction('select', $lot);

    expect(InventoryMovement::count())->toBe($before);
});

it('names the purchase origin of the lot and the reference of its entry [BR-14]', function () {
    invScreenUser('administrador');
    $supplier = SupplierFactory::new()->create();
    $purchase = Purchase::create([
        'supplier_id' => $supplier->id, 'supplier_invoice_number' => 'F-001', 'supplier_invoice_date' => now(),
        'exchange_rate' => '80.00', 'currency' => 'VES', 'status' => 'received', 'created_by' => User::factory()->create()->id,
    ]);
    $product = invScreenProduct('Pollo', ProductType::RawMaterial);
    $line = PurchaseLine::create([
        'purchase_id' => $purchase->id, 'product_id' => $product->id, 'invoiced_weight_kg' => '10.000', 'line_amount' => '40.00',
    ]);
    $lot = Batch::factory()->create([
        'code' => 'L-0012', 'product_id' => $product->id, 'total_cost' => '40.00', 'unit_cost' => '4.0000',
        'source_type' => 'purchase_line', 'source_id' => $line->id,
    ]);
    invScreenMove($lot, MovementType::PurchaseIn, '10.000', '40.00', '4.0000', '2026-11-01 12:00:00', referenceType: 'purchase_line', referenceId: $line->id);

    $component = Livewire::test(Inventory::class)->callTableAction('select', $lot);

    expect(invScreenVisibleText($component))
        ->toContain("De la compra #{$purchase->id} · costo Bs 4,00 /kg")
        ->toContain("Compra #{$purchase->id}");
});
