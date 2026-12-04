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
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

function setupCreditHttpFixture(User $cashier): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $cashier->id,
        'effective_at' => now()->subHour(),
    ]);

    $product = Product::create([
        'name' => 'Solomo abierto',
        'plu_code' => '00601',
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
        'amount' => '10.0000',
        'currency' => 'USD',
    ]);

    $batch = Batch::create([
        'code' => 'L-9901',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 9901,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '120.00',
        'currency' => 'USD',
        'received_at' => now()->subHour(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '20.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '120.00',
        'user_id' => $cashier->id,
        'reference_type' => 'purchase',
        'reference_id' => 9901,
        'reason' => 'Stock inicial',
        'occurred_at' => now()->subHour(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($cashier->id);

    return [$product, $session];
}

it('creates credit sales over HTTP, returns structured 422 on limit exceeded, and approves with supervisor override [BR-29][BR-32]', function () {
    $role = Role::create(['name' => 'cajero-credito-http']);
    $role->permissions()->sync([
        Permission::where('name', PermissionKey::PosSell->value)->firstOrFail()->id,
        Permission::where('name', PermissionKey::PosCloseOwn->value)->firstOrFail()->id,
        Permission::where('name', PermissionKey::SalesCreditSell->value)->firstOrFail()->id,
    ]);

    $cashier = User::factory()->create();
    $cashier->roles()->attach($role);

    $supervisor = User::factory()->create(['password' => 'sup-1234']);
    $supervisor->roles()->attach(Role::where('is_system', true)->first());

    [$product, $session] = setupCreditHttpFixture($cashier);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-31222333-9',
        'name' => 'Bodegón HTTP',
        'credit_authorized' => true,
        'credit_limit_usd' => '25.00',
        'credit_term_days' => 15,
    ]);

    // 1) Consulta receivables endpoint.
    $this->actingAs($cashier)
        ->getJson(route('pos.customers.receivables', $customer))
        ->assertOk()
        ->assertJsonPath('credit_authorized', true)
        ->assertJsonPath('credit_limit_usd', '25.00')
        ->assertJsonPath('credit_balance_usd', '0.00')
        ->assertJsonPath('credit_available_usd', '25.00');

    // 2) Venta a crédito de $30.00 supera el límite de $25.00 -> 422 credit_limit_exceeded.
    $this->actingAs($cashier)
        ->postJson(route('pos.sales.store'), [
            'client_uuid' => (string) Str::uuid(),
            'cash_session_id' => $session->id,
            'customer_id' => $customer->id,
            'payment_condition' => PaymentCondition::Credit->value,
            'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
            'payments' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'credit_limit_exceeded')
        ->assertJsonPath('credit_limit_usd', '25.00')
        ->assertJsonPath('excess_usd', '5.00');

    // 3) Reenvío con autorización de supervisor -> 201 Created.
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    $this->actingAs($cashier)
        ->postJson(route('pos.sales.store'), [
            'client_uuid' => (string) Str::uuid(),
            'cash_session_id' => $session->id,
            'customer_id' => $customer->id,
            'payment_condition' => PaymentCondition::Credit->value,
            'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
            'payments' => [['payment_method_id' => $cashUsd->id, 'amount' => '2.00']],
            'credit_override' => [
                'approved' => true,
                'email' => $supervisor->email,
                'password' => 'sup-1234',
                'reason' => 'Aprobado por gerencia',
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('sale.payment_condition', 'credit')
        ->assertJsonPath('sale.credit_amount_usd', '28.00');
});

it('forbids HTTP credit sale when cashier lacks sales.credit-sell permission [BR-29][C14]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());
    [$product, $session] = setupCreditHttpFixture($cashier);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-19888777',
        'name' => 'Cliente Crédito',
        'credit_authorized' => true,
        'credit_term_days' => 10,
    ]);

    $this->actingAs($cashier)
        ->postJson(route('pos.sales.store'), [
            'client_uuid' => (string) Str::uuid(),
            'cash_session_id' => $session->id,
            'customer_id' => $customer->id,
            'payment_condition' => PaymentCondition::Credit->value,
            'lines' => [['product_id' => $product->id, 'quantity' => '1.000']],
            'payments' => [],
        ])
        ->assertForbidden();
});
