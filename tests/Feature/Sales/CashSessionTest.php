<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Sales\Actions\CloseCashSessionAction;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

it('opens a cash session, deducts cross-currency change from expected cash, registers differences and audits close [BR-19][BR-21][C12][C15]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $cashier->id,
        'effective_at' => now()->subHour(),
    ]);

    $product = Product::create([
        'name' => 'Filete de pollo',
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
        'amount' => '7.5000',
        'currency' => 'USD',
    ]);
    $batch = Batch::create([
        'code' => 'L-5001',
        'product_id' => $product->id,
        'source_type' => 'butchery_order_line',
        'source_id' => 5001,
        'unit' => 'kg',
        'unit_cost' => '4.0000',
        'total_cost' => '40.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '10.000',
        'type' => MovementType::ButcheryOut->value,
        'unit_cost' => '4.0000',
        'total_cost' => '40.00',
        'user_id' => $cashier->id,
        'reference_type' => 'butchery_order',
        'reference_id' => 5001,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // Fondo inicial: Bs 1000.00 en Efectivo Bs, $10.00 en Efectivo USD.
    $session = app(OpenCashSessionAction::class)->execute($cashier->id, [
        $cashVes->id => '1000.00',
        $cashUsd->id => '10.00',
    ]);

    // Venta de 2.000 kg * $7.50 = $15.00 = Bs 3000.00.
    // Cliente paga $20.00 en Efectivo USD (= Bs 4000.00) y recibe vuelto Bs 1000.00 en Efectivo Bs.
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-15222333',
            'name' => 'Cliente Caja',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '2.000']],
        'payments' => [['payment_method_id' => $cashUsd->id, 'amount' => '20.00']],
        'change_currency' => 'VES',
        'change_payment_method_id' => $cashVes->id,
    ], $cashier->id);

    // Esperado Efectivo USD: 10.00 + 20.00 = 30.00 USD
    // Esperado Efectivo Bs: 1000.00 + 0.00 - 1000.00 = 0.00 Bs
    // Cierre: contamos 30.00 USD (cuadrado) y 50.00 Bs (sobrante +50.00 Bs).
    $closed = app(CloseCashSessionAction::class)->execute($session, $cashier->id, [
        $cashUsd->id => '30.00',
        $cashVes->id => '50.00',
    ]);

    expect($closed->status)->toBe(CashSessionStatus::Closed);

    $usdRow = $closed->counts->firstWhere('payment_method_id', $cashUsd->id);
    $vesRow = $closed->counts->firstWhere('payment_method_id', $cashVes->id);

    expect((string) $usdRow->expected_amount)->toBe('30.00')
        ->and((string) $usdRow->difference_amount)->toBe('0.00')
        ->and((string) $vesRow->expected_amount)->toBe('0.00')
        ->and((string) $vesRow->counted_amount)->toBe('50.00')
        ->and((string) $vesRow->difference_amount)->toBe('50.00')
        ->and(AuditLog::where('auditable_type', 'cash_session')->where('auditable_id', $closed->id)->where('action', 'closed')->exists())->toBeTrue();

    // C12: una sesión cerrada no puede volver a cerrarse ni editarse.
    expect(fn () => app(CloseCashSessionAction::class)->execute($closed, $cashier->id, []))
        ->toThrow(RuntimeException::class);
});

it('blocks closing a cash session while offline sales remain unsynced [BR-26][BR-21]', function () {
    $cashier = User::factory()->create();
    $session = app(OpenCashSessionAction::class)->execute($cashier->id);

    expect(fn () => app(CloseCashSessionAction::class)->execute(
        cashSession: $session,
        closedByUserId: $cashier->id,
        countedAmounts: [],
        hasPendingOfflineSales: true,
    ))->toThrow(RuntimeException::class, 'pendientes de sincronizar');
});

it('enforces pos.close-own vs pos.close-any permissions on cash session closing [BR-03][C14]', function () {
    $cashierA = User::factory()->create();
    $cashierA->roles()->attach(Role::where('name', 'cajero')->first());

    $cashierB = User::factory()->create();
    $cashierB->roles()->attach(Role::where('name', 'cajero')->first());

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    $sessionA = app(OpenCashSessionAction::class)->execute($cashierA->id);

    // Cajero B no puede cerrar la caja de Cajero A:
    $this->actingAs($cashierB)
        ->postJson(route('pos.cash-sessions.close', $sessionA), ['counted_amounts' => []])
        ->assertForbidden();

    // Administrador sí puede cerrar la caja de Cajero A (pos.close-any):
    $this->actingAs($admin)
        ->postJson(route('pos.cash-sessions.close', $sessionA), ['counted_amounts' => []])
        ->assertOk();
});
