<?php

declare(strict_types=1);

use App\Domain\Butchery\Actions\CloseButcheryOrderAction;
use App\Domain\Butchery\Actions\CreateButcheryTemplateAction;
use App\Domain\Butchery\Actions\OpenButcheryOrderAction;
use App\Domain\Butchery\Actions\RegisterButcheryOutputWeightAction;
use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// BR-11/BR-17 · S3: el cierre de despiece resuelve el permiso de cada destinatario
// una sola vez, sin eager loads que nadie consume.

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class]);
});

/** @param list<PermissionKey> $permissionKeys */
function makeButcheryNotificationRecipient(array $permissionKeys): User
{
    $role = Role::create(['name' => 'query-role-'.uniqid()]);
    $permissionIds = array_map(
        static fn (PermissionKey $key): int => Permission::where('name', $key->value)->firstOrFail()->id,
        $permissionKeys,
    );
    $role->permissions()->sync($permissionIds);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    return $user;
}

/** @return array{raw: Product, cut1: Product, cut2: Product} */
function makeButcheryProductsForNotificationQueries(): array
{
    $raw = Product::create([
        'name' => 'Cerdo en canal',
        'plu_code' => '00210',
        'product_type' => ProductType::RawMaterial,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    $cut1 = Product::create([
        'name' => 'Pernil',
        'plu_code' => '00211',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    $cut2 = Product::create([
        'name' => 'Chuleta',
        'plu_code' => '00212',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    ProductPrice::create(['product_id' => $cut1->id, 'price_list' => PriceList::Detail->value, 'amount' => '8.0000', 'currency' => 'USD']);
    ProductPrice::create(['product_id' => $cut2->id, 'price_list' => PriceList::Detail->value, 'amount' => '5.0000', 'currency' => 'USD']);

    return ['raw' => $raw, 'cut1' => $cut1, 'cut2' => $cut2];
}

/** Construye una orden lista para cerrar con sus dos cortes fuera del umbral de desvío. */
function openDeviationOrderForNotificationQueries(User $actor): ButcheryOrder
{
    $products = makeButcheryProductsForNotificationQueries();
    $raw = $products['raw'];

    $batch = Batch::create([
        'code' => 'L-QUERY-1',
        'product_id' => $raw->id,
        'source_type' => 'purchase_line',
        'source_id' => 1,
        'unit' => 'kg',
        'unit_cost' => '4.0000',
        'total_cost' => '400.00',
        'currency' => 'USD',
        'exchange_rate' => '200.00',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '100.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '4.0000',
        'total_cost' => '400.00',
        'user_id' => $actor->id,
        'reference_type' => 'purchase',
        'reference_id' => 1,
        'reason' => 'Stock',
        'occurred_at' => now(),
    ]);

    $template = (new CreateButcheryTemplateAction)->execute(
        rawMaterialProductId: $raw->id,
        name: 'Canal de cerdo',
        expectedShrinkagePercent: '10.00',
        lines: [
            ['cut_product_id' => $products['cut1']->id, 'expected_yield_percent' => '50.00'],
            ['cut_product_id' => $products['cut2']->id, 'expected_yield_percent' => '40.00'],
        ],
        createdByUserId: $actor->id,
    );

    expect($template->id)->toBeInt();

    $order = (new OpenButcheryOrderAction)->execute(
        batchId: $batch->id,
        inputWeightKg: '100.000',
        butcherId: $actor->id,
    );

    // 45% vs 50% y 35% vs 40%: ambos cortes quedan 5,00 pts por debajo de la plantilla.
    foreach ($order->lines as $line) {
        $weight = $line->cut_product_id === $products['cut1']->id ? '45.000' : '35.000';
        (new RegisterButcheryOutputWeightAction)->execute($line->id, $weight);
    }

    return $order;
}

it('resolves the notification permission once per recipient when closing a butchery order [S3][BR-11]', function () {
    $butcherA = makeButcheryNotificationRecipient([PermissionKey::ButcheryProcess]);
    $butcherB = makeButcheryNotificationRecipient([PermissionKey::ButcheryProcess]);
    $templateManager = makeButcheryNotificationRecipient([PermissionKey::ButcheryManageTemplates]);
    $reportsManager = makeButcheryNotificationRecipient([PermissionKey::ReportsView]);

    $recipients = [$butcherA, $butcherB, $templateManager, $reportsManager];

    $order = openDeviationOrderForNotificationQueries($butcherA);

    $permissionQueries = 0;
    DB::listen(function ($query) use (&$permissionQueries): void {
        if (str_contains($query->sql, '"permissions"') || str_contains($query->sql, 'role_permission')) {
            $permissionQueries++;
        }
    });

    (new CloseButcheryOrderAction)->execute($order->id, $butcherA->id);

    // Una consulta para filtrar destinatarios por permiso y una por destinatario (S3).
    expect($permissionQueries)->toBeLessThanOrEqual(count($recipients) + 1);

    // Comportamiento previo preservado: cada destinatario recibe su alerta con su URL.
    expect($butcherA->notifications()->count())->toBe(1)
        ->and($butcherB->notifications()->count())->toBe(1)
        ->and($templateManager->notifications()->count())->toBe(1)
        ->and($reportsManager->notifications()->count())->toBe(1)
        ->and($butcherA->notifications()->first()?->data['url'])->toBe("/admin/butchery-orders/{$order->id}")
        ->and($butcherB->notifications()->first()?->data['url'])->toBe("/admin/butchery-orders/{$order->id}")
        ->and($templateManager->notifications()->first()?->data['url'])->toBe("/admin/butchery-orders/{$order->id}")
        ->and($reportsManager->notifications()->first()?->data['url'])->toBe('/admin/reportes/rendimiento');
});
