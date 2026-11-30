<?php

declare(strict_types=1);

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Actions\RegisterShrinkageAction;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Models\AuditLog;
use App\Filament\Pages\Inventory;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/Support/inventoryScreenHelpers.php';

uses(RefreshDatabase::class);

// M4 4.3 · BR-15, C15: acción «Registrar merma» en la página de inventario. Hoy = 23/11/2026.

beforeEach(fn () => Carbon::setTestNow('2026-11-23 15:00:00'));
afterEach(fn () => Carbon::setTestNow());

function shrinkageData(array $override = []): array
{
    return array_merge([
        'type' => MovementType::ShrinkageDehydration->value,
        'kg' => '10.500',
        'reason' => 'Pérdida por oreo',
    ], $override);
}

it('shows the action to the administrador and hides it from inventory.view only [BR-15][C14]', function () {
    invScreenUser('administrador');
    Livewire::test(Inventory::class)->assertActionVisible('registerShrinkage');

    invViewOnlyUser();
    Livewire::test(Inventory::class)->assertOk()->assertActionHidden('registerShrinkage');
});

it('does not execute the action without the permission [BR-15][C14]', function () {
    invViewOnlyUser();
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    // Aunque el navegador intente montar y enviar la acción a mano, no se monta ni escribe nada.
    Livewire::test(Inventory::class)
        ->call('mountAction', 'registerShrinkage')
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('denies the whole page without inventory.view [C14]', function () {
    invScreenUser('carnicero');

    Livewire::test(Inventory::class)->assertForbidden();
});

it('registers one movement with registrar and chosen responsible plus one audit row [BR-15][C15]', function () {
    $admin = invScreenUser('administrador');
    $butcher = User::factory()->create();
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'responsible_user_id' => $butcher->id]))
        ->assertHasNoActionErrors()
        ->assertNotified('Merma registrada');

    $movement = InventoryMovement::query()->latest('id')->first();

    expect(InventoryMovement::count())->toBe($before[0] + 1)
        ->and(AuditLog::count())->toBe($before[1] + 1)
        ->and($movement->type)->toBe(MovementType::ShrinkageDehydration->value)
        ->and($movement->batch_id)->toBe($lot->id)
        ->and((string) $movement->quantity)->toBe('-10.500')
        ->and($movement->user_id)->toBe($admin->id)
        ->and($movement->responsible_user_id)->toBe($butcher->id)
        ->and($movement->reason)->toBe('Pérdida por oreo')
        ->and((new StockBalance)->forBatch($lot->id))->toBe('89.500');
});

it('refreshes the table, KPI and kardex after registering [BR-15]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    Livewire::test(Inventory::class)
        ->assertTableColumnFormattedStateSet('balance', '100,000', $lot)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'responsible_user_id' => auth()->id()]))
        ->assertTableColumnFormattedStateSet('balance', '89,500', $lot)
        ->assertSet('selectedBatchId', $lot->id)
        ->assertSee('Merma por deshidratación')
        ->assertSeeInOrder(['Mermas del mes', '10,500 kg']);
});

it('preselects the connected user as responsible [DEC-05]', function () {
    $admin = invScreenUser('administrador');

    Livewire::test(Inventory::class)
        ->mountAction('registerShrinkage')
        ->assertActionDataSet(['responsible_user_id' => $admin->id]);
});

it('refuses count_adjustment as a shrinkage type from the form [DEC-04]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData([
            'type' => MovementType::CountAdjustment->value,
            'batch_id' => $lot->id,
            'responsible_user_id' => auth()->id(),
        ]))
        ->assertHasActionErrors(['type']);

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('can write off an expired lot, but not an empty one [BR-15][DEC-03]', function () {
    invScreenUser('administrador');
    $expired = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '10.000', '40.00', '4.0000', '2026-11-20 00:00:00');
    $empty = invScreenLot('L-0006', 'Jamón', ProductType::Resale, '4.000', '8.00', '2.0000');
    invScreenMove($empty, MovementType::SaleOut, '-4.000', '-8.00', '2.0000', '2026-11-10 15:00:00');
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $empty->id, 'kg' => '1.000', 'responsible_user_id' => auth()->id()]));

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData([
            'type' => MovementType::ShrinkageExpiry->value,
            'batch_id' => $expired->id,
            'kg' => '10.000',
            'responsible_user_id' => auth()->id(),
        ]))
        ->assertHasNoActionErrors();

    expect((new StockBalance)->forBatch($expired->id))->toBe('0.000')
        ->and(InventoryMovement::count())->toBe($before[0] + 1);
});

it('rejects kg above the balance with a message and writes nothing [BR-15]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'kg' => '100.001', 'responsible_user_id' => auth()->id()]))
        ->assertHasActionErrors(['kg']);

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('rejects a blank reason, zero kg and a missing responsible without writing [BR-15]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'reason' => '   ', 'responsible_user_id' => auth()->id()]))
        ->assertHasActionErrors(['reason']);
    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'kg' => '0.000', 'responsible_user_id' => auth()->id()]))
        ->assertHasActionErrors(['kg']);
    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'responsible_user_id' => null]))
        ->assertHasActionErrors(['responsible_user_id']);

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('rejects an inactive responsible without writing [BR-15][DEC-05]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $inactive = User::factory()->inactive()->create();
    $before = [InventoryMovement::count(), AuditLog::count()];

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'responsible_user_id' => $inactive->id]))
        ->assertHasActionErrors(['responsible_user_id']);

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('shows the Action rejection as a danger notification and keeps the modal data [BR-15]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $before = [InventoryMovement::count(), AuditLog::count()];

    // Carrera: la regla pasa en el formulario, pero la Action (que relee bajo bloqueo) rechaza.
    app()->bind(RegisterShrinkageAction::class, fn () => new class extends RegisterShrinkageAction
    {
        public function execute(int $batchId, MovementType $type, string $kg, ?string $reason, ?int $responsibleUserId, int $userId): InventoryMovement
        {
            throw new RuntimeException('La merma (60.000 kg) supera el saldo del lote (50.000 kg).');
        }
    });

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData(['batch_id' => $lot->id, 'kg' => '60.000', 'responsible_user_id' => auth()->id()]))
        ->assertNotified(Notification::make()->title('No se pudo registrar la merma')->body('La merma (60.000 kg) supera el saldo del lote (50.000 kg).')->danger())
        ->assertActionMounted('registerShrinkage')
        ->assertActionDataSet(['reason' => 'Pérdida por oreo', 'kg' => '60.000']);

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('keeps the navigation entry of the page unchanged [BR-14]', function () {
    invViewOnlyUser();

    expect(invScreenNavigationLabels())->toContain('Inventario')->not->toContain('Conteos físicos');
});

it('searches lots by code or product with balance in the label and skips empty lots [BR-15]', function () {
    invScreenUser('administrador');
    $expired = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '10.000', '40.00', '4.0000', '2026-11-20 00:00:00');
    $empty = invScreenLot('L-0006', 'Jamón Costilla', ProductType::Resale, '4.000', '8.00', '2.0000');
    invScreenMove($empty, MovementType::SaleOut, '-4.000', '-8.00', '2.0000', '2026-11-10 15:00:00');

    $component = Livewire::test(Inventory::class)->mountAction('registerShrinkage');
    $field = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->getFlatFields()['batch_id'];

    expect($field->getSearchResults('L-0002'))->toBe([$expired->id => 'L-0002 · Costilla · 10,000 kg'])
        ->and($field->getSearchResults('costilla'))->toBe([$expired->id => 'L-0002 · Costilla · 10,000 kg'])
        ->and($field->getSearchResults('L-0006'))->toBe([]);
});

it('accepts es-VE decimal comma when registering shrinkage [BR-15][BR-01]', function () {
    invScreenUser('administrador');
    $lot = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    Livewire::test(Inventory::class)
        ->callAction('registerShrinkage', shrinkageData([
            'batch_id' => $lot->id,
            'kg' => '2,500',
            'responsible_user_id' => auth()->id(),
        ]))
        ->assertHasNoActionErrors()
        ->assertNotified('Merma registrada');

    expect((new StockBalance)->forBatch($lot->id))->toBe('97.500');
});
