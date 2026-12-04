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
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Pages\ReceivablesAgingReport;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomerStatement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

function setupFilamentReceivablesFixture(User $admin): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subDays(40),
    ]);

    $product = Product::create([
        'name' => 'Costilla de res',
        'plu_code' => '00501',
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
        'code' => 'L-9801',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 9801,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '600.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(40),
    ]);

    InventoryMovement::create([
        'batch_id' => $batch->id,
        'quantity' => '100.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '600.00',
        'user_id' => $admin->id,
        'reference_type' => 'purchase',
        'reference_id' => 9801,
        'reason' => 'Stock inicial',
        'occurred_at' => now()->subDays(40),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($admin->id);

    return [$product, $session];
}

it('manages credit authorization and optional limit from CustomerResource in Filament [BR-29][BR-32]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    $this->actingAs($admin);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'type' => CustomerType::Taxpayer->value,
            'document_id' => 'J-40999888-1',
            'name' => 'Frigorífico Demo',
            'is_active' => true,
            'credit_authorized' => true,
            'credit_limit_usd' => '',
            'credit_term_days' => 15,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::where('document_id', 'J-40999888-1')->firstOrFail();
    expect($customer->credit_authorized)->toBeTrue()
        ->and($customer->credit_limit_usd)->toBeNull()
        ->and($customer->credit_term_days)->toBe(15);

    Livewire::test(EditCustomer::class, ['record' => $customer->id])
        ->fillForm([
            'credit_limit_usd' => '300,00',
            'credit_term_days' => 20,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $customer->refresh();
    expect((string) $customer->credit_limit_usd)->toBe('300.00')
        ->and($customer->credit_term_days)->toBe(20);

    Livewire::test(ListCustomers::class)
        ->assertCanSeeTableRecords([$customer]);
});

it('registers and voids customer payments from ViewCustomerStatement and renders aging report [BR-30][BR-31][BR-35]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$product, $session] = setupFilamentReceivablesFixture($admin);

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-40777666-5',
        'name' => 'Abastos Central',
        'credit_authorized' => true,
        'credit_limit_usd' => '500.00',
        'credit_term_days' => 10,
    ]);

    // Venta emitida hace 30 días (20 días vencida -> tramo 16-30 días). DEC-09 (enmendada) acota
    // `sold_at` a 7 días de antigüedad, así que el reloj de la prueba se mueve al momento de la venta
    // —el mismo instante congelado de `sold_at`— y vuelve antes de registrar el abono.
    $this->travelTo(CarbonImmutable::now('UTC')->subDays(30));
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
        'sold_at' => CarbonImmutable::now('UTC')->toIso8601String(),
    ], $admin->id); // $50.00
    $this->travelBack();

    $this->actingAs($admin);

    $pagoMovil = PaymentMethod::where('code', 'pago_movil')->firstOrFail();

    // 1) Registrar abono de Bs 4.000,00 ($20.00) desde ViewCustomerStatement.
    Livewire::test(ViewCustomerStatement::class, ['record' => $customer->id])
        ->assertSee('Abastos Central')
        ->assertSee('$ 50,00')
        ->callAction('registerPayment', data: [
            'payment_method_id' => $pagoMovil->id,
            'amount' => '4000,00',
            'reference' => 'PM-112233',
            'paid_at' => CarbonImmutable::now('America/Caracas')->format('Y-m-d H:i:s'),
        ])
        ->assertHasNoActionErrors();

    $payment = CustomerPayment::where('customer_id', $customer->id)->firstOrFail();
    expect((string) $payment->amount_usd)->toBe('20.00')
        ->and(app(CustomerReceivablesQuery::class)->balanceForCustomer($customer->id)->toInternalString())->toBe('30.00');

    // 2) Verificar reporte de antigüedad en ReceivablesAgingReport.
    Livewire::test(ReceivablesAgingReport::class)
        ->assertSee('Abastos Central')
        ->assertSee('$ 30,00');

    // 3) Anular el abono desde ViewCustomerStatement -> saldo vuelve a $50.00.
    Livewire::test(ViewCustomerStatement::class, ['record' => $customer->id])
        ->callAction('voidPayment', data: ['reason' => 'Referencia duplicada'], arguments: ['paymentId' => $payment->id])
        ->assertHasNoActionErrors();

    $payment->refresh();
    expect($payment->status)->toBe(CustomerPaymentStatus::Voided)
        ->and(app(CustomerReceivablesQuery::class)->balanceForCustomer($customer->id)->toInternalString())->toBe('50.00');
});

it('forbids unauthorized roles from accessing receivables aging report and customer statement [C14]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-17654321',
        'name' => 'Cliente Bloqueado',
    ]);

    $this->actingAs($cashier)
        ->get(ReceivablesAgingReport::getUrl())
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get(route('filament.admin.resources.customers.statement', ['record' => $customer->id]))
        ->assertForbidden();
});
