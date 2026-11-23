<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;

// Ayudantes de las pruebas de la pantalla de inventario (M4 4.1/4.2); datos ficticios.

function invScreenUser(string $role): User
{
    (new RolePermissionSeeder)->run();

    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->first());
    Filament::setCurrentPanel('admin');
    test()->actingAs($user->fresh());

    return $user->fresh();
}

/** Usuario con solo `inventory.view`: rol propio sin `inventory.register-shrinkage` ni `inventory.count`. */
function invViewOnlyUser(): User
{
    invScreenUser('administrador');
    $role = Role::create(['name' => 'consulta']);
    $role->permissions()->attach(Permission::where('name', 'inventory.view')->value('id'));
    $user = User::factory()->create();
    $user->roles()->attach($role);
    test()->actingAs($user->fresh());

    return $user->fresh();
}

function invScreenProduct(string $name, ProductType $type = ProductType::RawMaterial): Product
{
    return Product::create([
        'name' => $name,
        'product_type' => $type->value,
        'unit' => 'kg',
        'product_category' => 'natural_meat',
        'tax_rate' => 0,
        'is_tax_exempt' => true,
        'active' => true,
    ]);
}

/** Lote con su entrada inicial (`purchase_in`) por el peso y el costo totales. */
function invScreenLot(string $code, string $name, ProductType $type, string $kg, string $totalCost, string $unitCost, ?string $expiresAt = null, string $currency = 'VES'): Batch
{
    $batch = Batch::factory()->create([
        'code' => $code,
        'product_id' => invScreenProduct($name, $type)->id,
        'total_cost' => $totalCost,
        'unit_cost' => $unitCost,
        'currency' => $currency,
        'expires_at' => $expiresAt,
        'received_at' => '2026-11-01 12:00:00',
    ]);

    invScreenMove($batch, MovementType::PurchaseIn, $kg, $totalCost, $unitCost, '2026-11-01 12:00:00');

    return $batch;
}

function invScreenMove(Batch $batch, MovementType $type, string $kg, string $amount, string $unitCost, string $occurredAtUtc, ?string $reason = null, ?int $responsibleId = null, ?string $referenceType = null, ?int $referenceId = null, ?int $userId = null): InventoryMovement
{
    return InventoryMovement::create([
        'batch_id' => $batch->id,
        'type' => $type->value,
        'quantity' => $kg,
        'unit_cost' => $unitCost,
        'total_cost' => $amount,
        'user_id' => $userId ?? User::factory()->create()->id,
        'responsible_user_id' => $responsibleId,
        'reference_type' => $referenceType,
        'reference_id' => $referenceId,
        'reason' => $reason,
        'occurred_at' => $occurredAtUtc,
    ]);
}

/**
 * Escenario fijo (hoy = 23/11/2026 en UTC y en Caracas):
 * A L-0001 materia prima, valor 218,98 ≠ saldo × costo; sin fecha; mermas del mes y de otros meses.
 * B L-0002 derivado en USD, vencido el 20/11. C L-0003 reventa, vence el 25/11 (dentro de 3 días).
 * D L-0004 materia prima, vence el 27/11 (fuera). E L-0005 saldo negativo. F L-0006 vacío.
 *
 * @return array<string, Batch>
 */
function invScreenScenario(): array
{
    $a = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '300.000', '285.01', '0.9501');
    invScreenMove($a, MovementType::SaleOut, '-50.000', '-47.50', '0.9501', '2026-11-05 15:00:00');
    invScreenMove($a, MovementType::ShrinkageExpiry, '-2.500', '-2.38', '0.9501', '2026-11-10 15:00:00', 'Vencido');
    invScreenMove($a, MovementType::CountAdjustment, '-1.000', '-0.95', '0.9501', '2026-11-12 15:00:00', 'Conteo');
    invScreenMove($a, MovementType::CountAdjustment, '4.000', '0.00', '0.9501', '2026-11-12 16:00:00', 'Sobrante');
    // 31/10 23:00 en Caracas = 01/11 03:00 UTC: es octubre para la oficina, no cuenta en noviembre.
    invScreenMove($a, MovementType::ShrinkageSlicing, '-7.000', '-6.65', '0.9501', '2026-11-01 03:00:00', 'Rebanado');
    invScreenMove($a, MovementType::ShrinkageDehydration, '-9.000', '-8.55', '0.9501', '2026-10-15 15:00:00', 'Secado');

    $b = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '10.000', '40.00', '4.0000', '2026-11-20 00:00:00', 'USD');
    $c = invScreenLot('L-0003', 'Mortadela', ProductType::Resale, '5.000', '25.00', '5.0000', '2026-11-25 00:00:00');
    $d = invScreenLot('L-0004', 'Pechuga', ProductType::RawMaterial, '8.000', '16.00', '2.0000', '2026-11-27 00:00:00');

    $e = invScreenLot('L-0005', 'Muslo', ProductType::Derived, '2.000', '10.00', '5.0000');
    invScreenMove($e, MovementType::SaleOut, '-3.000', '-15.00', '5.0000', '2026-11-10 15:00:00');

    $f = invScreenLot('L-0006', 'Jamón', ProductType::Resale, '4.000', '8.00', '2.0000');
    invScreenMove($f, MovementType::SaleOut, '-4.000', '-8.00', '2.0000', '2026-11-10 15:00:00');

    return compact('a', 'b', 'c', 'd', 'e', 'f');
}

/** Etiquetas del menú lateral que ve el usuario conectado. */
function invScreenNavigationLabels(): array
{
    return collect(Filament::getNavigation())
        ->flatMap(fn ($group) => $group->getItems())
        ->map(fn ($item) => $item->getLabel())
        ->values()
        ->all();
}

/** Texto visible del componente (sin etiquetas, entidades ni saltos), para comprobar orden y contenido. */
function invScreenVisibleText(Testable $component): string
{
    $html = preg_replace('/<!--.*?-->/s', '', $component->html()) ?? '';

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** Verifica que los textos aparecen en la pantalla en ese orden. */
function invScreenExpectInOrder(Testable $component, array $needles): void
{
    $text = invScreenVisibleText($component);
    $offset = 0;

    foreach ($needles as $needle) {
        $position = mb_strpos($text, $needle, $offset);
        expect($position)->not->toBeFalse("No aparece «{$needle}» (en orden) en: {$text}");
        $offset = $position + mb_strlen($needle);
    }
}
