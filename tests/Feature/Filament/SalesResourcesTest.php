<?php

declare(strict_types=1);

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Filament\Pages\ManageCompanySettings;
use App\Filament\Resources\CashSessionResource;
use App\Filament\Resources\CashSessionResource\Pages\ListCashSessions;
use App\Filament\Resources\CashSessionResource\Pages\ViewCashSession;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\CreatePaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\SaleResource;
use App\Filament\Resources\SaleResource\Pages\ListSales;
use App\Filament\Resources\SaleResource\Pages\ViewSale;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, SettingSeeder::class, PaymentMethodSeeder::class]);
});

function srUser(string $role): User
{
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', $role)->firstOrFail());
    Filament::setCurrentPanel('admin');
    test()->actingAs($user->fresh());

    return $user->fresh();
}

/**
 * Crea productos, lotes, tasa BCV, sesión abierta y una venta mixta con vuelto para pruebas Filament.
 *
 * @return array{sale: Sale, session: CashSession, exempt: Product, taxable: Product, batchExempt: Batch}
 */
function srCreateConfirmedSale(User $cashier, bool $withInvoice = false): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $cashier->id,
        'effective_at' => now()->subHour(),
    ]);

    $exempt = Product::create([
        'name' => 'Pechuga de pollo',
        'plu_code' => '00105',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $exempt->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '4.0000',
        'currency' => 'USD',
    ]);

    $taxable = Product::create([
        'name' => 'Queso amarillo',
        'plu_code' => '00202',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::Charcuteria,
        'tax_rate' => '16.00',
        'is_tax_exempt' => false,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $taxable->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '10.0000',
        'currency' => 'USD',
    ]);

    $batchExempt = Batch::create([
        'code' => 'L-9001',
        'product_id' => $exempt->id,
        'source_type' => 'butchery_order_line',
        'source_id' => 9001,
        'unit' => 'kg',
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batchExempt->id,
        'quantity' => '10.000',
        'type' => MovementType::ButcheryOut->value,
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'user_id' => $cashier->id,
        'reference_type' => 'butchery_order',
        'reference_id' => 9001,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $batchTaxable = Batch::create([
        'code' => 'L-9002',
        'product_id' => $taxable->id,
        'source_type' => 'purchase_line',
        'source_id' => 9002,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batchTaxable->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'user_id' => $cashier->id,
        'reference_type' => 'purchase',
        'reference_id' => 9002,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    $session = app(OpenCashSessionAction::class)->execute($cashier->id, [
        $cashVes->id => '500.00',
        $cashUsd->id => '20.00',
    ]);

    // 2 kg exento ($8 = Bs 1.600) + 1 kg gravado ($10 = Bs 2.000 + IVA 16% Bs 320) = Bs 3.920,00.
    // Paga $20 (Bs 4.000) -> vuelto Bs 80,00 en Efectivo Bs.
    $payload = [
        'client_uuid' => (string) Str::uuid(),
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-18999000',
            'name' => 'Cliente Filament',
        ],
        'price_list' => PriceList::Detail->value,
        'lines' => [
            ['product_id' => $exempt->id, 'quantity' => '2.000'],
            ['product_id' => $taxable->id, 'quantity' => '1.000'],
        ],
        'payments' => [
            ['payment_method_id' => $cashUsd->id, 'amount' => '20.00'],
        ],
        'change_currency' => 'VES',
        'change_payment_method_id' => $cashVes->id,
    ];

    if ($withInvoice) {
        $payload['invoice_number'] = '000010';
        $payload['control_number'] = '00-000010';
    }

    $result = app(CreateSaleAction::class)->execute($payload, $cashier->id);

    return [
        'sale' => $result->sale,
        'session' => $session,
        'exempt' => $exempt,
        'taxable' => $taxable,
        'batchExempt' => $batchExempt,
    ];
}

// --- PaymentMethodResource ---

it('creates and edits a payment method through SavePaymentMethodAction with audit [BR-19][C3][C15]', function () {
    $admin = srUser('administrador');

    Livewire::test(CreatePaymentMethod::class)
        ->fillForm([
            'name' => 'Biopago BDV',
            'code' => 'biopago_bdv',
            'currency' => 'VES',
            'is_cash' => false,
            'requires_reference' => true,
            'applies_igtf' => false,
            'sort_order' => 35,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $method = PaymentMethod::where('code', 'biopago_bdv')->firstOrFail();
    expect($method->name)->toBe('Biopago BDV')
        ->and($method->requires_reference)->toBeTrue()
        ->and(AuditLog::where('auditable_type', 'payment_method')
            ->where('auditable_id', $method->id)
            ->where('action', 'created')
            ->where('user_id', $admin->id)
            ->exists())->toBeTrue();

    Livewire::test(EditPaymentMethod::class, ['record' => $method->getKey()])
        ->fillForm([
            'name' => 'Biopago',
            'is_active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($method->fresh()->name)->toBe('Biopago')
        ->and($method->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::where('auditable_type', 'payment_method')
            ->where('auditable_id', $method->id)
            ->where('action', 'updated')
            ->exists())->toBeTrue();

    Livewire::test(ListPaymentMethods::class)
        ->assertCanSeeTableRecords([$method]);
});

it('forbids cashier from creating or editing payment methods [C14]', function () {
    srUser('cajero');
    $method = PaymentMethod::firstOrFail();

    expect(PaymentMethodResource::canCreate())->toBeFalse()
        ->and(PaymentMethodResource::canEdit($method))->toBeFalse();

    Livewire::test(CreatePaymentMethod::class)->assertForbidden();
});

// --- CustomerResource ---

it('creates final consumer and taxpayer customers through UpsertCustomerAction and validates document [BR-23][C3]', function () {
    srUser('administrador');

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'type' => CustomerType::FinalConsumer->value,
            'document_id' => '18456789',
            'name' => 'María Pérez',
            'phone' => '0414-1234567',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $consumer = Customer::where('document_id', 'V-18456789')->firstOrFail();
    expect($consumer->type)->toBe(CustomerType::FinalConsumer)
        ->and($consumer->name)->toBe('María Pérez');

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'type' => CustomerType::Taxpayer->value,
            'document_id' => '12345',
            'name' => 'Comercial Inválida C.A.',
        ])
        ->call('create')
        ->assertHasFormErrors(['document_id']);

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'type' => CustomerType::Taxpayer->value,
            'document_id' => 'J-30123456-7',
            'name' => 'Abastos Central C.A.',
            'address' => 'Av. Bolívar',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $taxpayer = Customer::where('document_id', 'J-30123456-7')->firstOrFail();
    expect($taxpayer->type)->toBe(CustomerType::Taxpayer);

    Livewire::test(EditCustomer::class, ['record' => $taxpayer->getKey()])
        ->fillForm(['name' => 'Abastos Central 2026 C.A.'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($taxpayer->fresh()->name)->toBe('Abastos Central 2026 C.A.');

    Livewire::test(ListCustomers::class)
        ->assertCanSeeTableRecords([$consumer, $taxpayer]);
});

it('forbids cashier from editing customers [C14]', function () {
    srUser('cajero');
    $customer = Customer::create([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-11223344',
        'name' => 'Carlos Ruiz',
        'is_active' => true,
    ]);

    expect(CustomerResource::canEdit($customer))->toBeFalse();
    Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])->assertForbidden();
});

// --- SaleResource ---

it('enforces read-only sales and displays fiscal breakdown, payments, change and offline alerts [BR-19][BR-24][BR-26][C12]', function () {
    $admin = srUser('administrador');
    $fixture = srCreateConfirmedSale($admin);
    $sale = $fixture['sale'];

    expect(SaleResource::canCreate())->toBeFalse()
        ->and(SaleResource::canEdit($sale))->toBeFalse()
        ->and(SaleResource::canDelete($sale))->toBeFalse();

    $sale->forceFill([
        'created_offline' => true,
        'has_sync_discrepancy' => true,
        'sync_discrepancy_details' => [
            'exchange_rate' => ['offline' => '195.00', 'server' => '200.00'],
        ],
        'needs_inventory_adjustment' => true,
    ])->save();

    Livewire::test(ListSales::class)
        ->assertCanSeeTableRecords([$sale])
        ->assertSee('Diferencia registrada')
        ->assertSee('Ajuste de inventario pendiente');

    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->assertSuccessful()
        ->assertSee($sale->code)
        ->assertSee('Pechuga de pollo')
        ->assertSee('Queso amarillo')
        ->assertSee('(E) Exento')
        ->assertSee('IVA 16 %')
        ->assertSee('Bs 3.920,00')
        ->assertSee('Bs 80,00')
        ->assertSee('Diferencia registrada')
        ->assertSee('Ajuste de inventario pendiente');
});

it('registers a manual invoice on a confirmed sale and hides the action afterwards [BR-25][C3][C12]', function () {
    $admin = srUser('administrador');
    $fixture = srCreateConfirmedSale($admin, withInvoice: false);
    $sale = $fixture['sale'];

    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->assertActionVisible('registerManualInvoice')
        ->callAction('registerManualInvoice', [
            'invoice_number' => '000125',
            'control_number' => '00-000125',
        ])
        ->assertHasNoActionErrors()
        ->assertActionHidden('registerManualInvoice')
        ->assertSee('000125')
        ->assertSee('00-000125');

    expect($sale->fresh()->fiscalDocument)->not->toBeNull()
        ->and($sale->fresh()->fiscalDocument->invoice_number)->toBe('000125')
        ->and($sale->fresh()->fiscalDocument->status)->toBe(FiscalDocumentStatus::Registered);
});

it('registers a partial return with restock through ReturnSaleAction and hides action without sales.return [BR-03][C15]', function () {
    $cashier = srUser('cajero');
    $fixture = srCreateConfirmedSale($cashier);
    $sale = $fixture['sale'];
    $exemptLine = $sale->lines()->where('product_id', $fixture['exempt']->id)->firstOrFail();

    // El cajero no tiene permiso sales.return.
    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->assertActionHidden('returnSale')
        ->assertActionHidden('voidSale');

    srUser('administrador');

    $stockBefore = (new StockBalance)->forBatch($fixture['batchExempt']->id);
    expect($stockBefore)->toBe('8.000');

    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->assertActionVisible('returnSale')
        ->callAction('returnSale', [
            'lines' => [
                [
                    'sale_line_id' => $exemptLine->id,
                    'quantity' => '1.000',
                    'restock' => true,
                ],
            ],
            'reason' => 'Cliente devolvió 1 kg',
        ])
        ->assertHasNoActionErrors()
        ->assertSee('Cliente devolvió 1 kg')
        ->assertSee('Reingresado a lote');

    expect($sale->fresh()->returns()->count())->toBe(1)
        ->and((new StockBalance)->forBatch($fixture['batchExempt']->id))->toBe('9.000')
        ->and(AuditLog::where('auditable_type', 'sale_return')->exists())->toBeTrue();
});

it('voids a confirmed sale with mandatory reason through VoidSaleAction and voids its fiscal document [BR-03][C12][C15]', function () {
    $admin = srUser('administrador');
    $fixture = srCreateConfirmedSale($admin, withInvoice: true);
    $sale = $fixture['sale'];

    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->callAction('voidSale', ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($sale->fresh()->status)->toBe(SaleStatus::Confirmed);

    Livewire::test(ViewSale::class, ['record' => $sale->getKey()])
        ->callAction('voidSale', ['reason' => 'Error de pesaje en mostrador'])
        ->assertHasNoActionErrors()
        ->assertActionHidden('voidSale')
        ->assertSee('Error de pesaje en mostrador');

    $sale->refresh();
    expect($sale->status)->toBe(SaleStatus::Voided)
        ->and($sale->void_reason)->toBe('Error de pesaje en mostrador')
        ->and($sale->fiscalDocument?->status)->toBe(FiscalDocumentStatus::Voided)
        ->and((new StockBalance)->forBatch($fixture['batchExempt']->id))->toBe('10.000')
        ->and(AuditLog::where('auditable_type', 'sale')->where('auditable_id', $sale->id)->where('action', 'voided')->exists())->toBeTrue();
});

it('scopes sales list so a cashier only sees their own sales [C14]', function () {
    $cashierA = srUser('cajero');
    $fixtureA = srCreateConfirmedSale($cashierA);

    $cashierB = srUser('cajero');
    Livewire::test(ListSales::class)
        ->assertCanNotSeeTableRecords([$fixtureA['sale']]);
});

// --- CashSessionResource ---

it('enforces read-only cash sessions and lets admin close another cashier session via CloseCashSessionAction [BR-21][C12][C14][C15]', function () {
    $cashier = srUser('cajero');
    $fixture = srCreateConfirmedSale($cashier);
    $session = $fixture['session'];

    expect(CashSessionResource::canCreate())->toBeFalse()
        ->and(CashSessionResource::canEdit($session))->toBeFalse()
        ->and(CashSessionResource::canDelete($session))->toBeFalse();

    // Otro cajero sin pos.close-any no puede ver ni cerrar la caja ajena (el query scoping devuelve 404).
    $otherCashier = srUser('cajero');
    expect($otherCashier->can('view', $session))->toBeFalse()
        ->and($otherCashier->can('close', $session))->toBeFalse();
    Livewire::test(ViewCashSession::class, ['record' => $session->getKey()])
        ->assertNotFound();

    // El administrador tiene sales.view y pos.close-any.
    $admin = srUser('administrador');

    Livewire::test(ListCashSessions::class)
        ->assertCanSeeTableRecords([$session]);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // Esperado: Efectivo Bs = 500 - 80 vuelto = 420.00; Efectivo USD = 20 fondo + 20 pago = 40.00.
    Livewire::test(ViewCashSession::class, ['record' => $session->getKey()])
        ->assertSuccessful()
        ->assertSee('Bs 420,00')
        ->assertSee('$ 40,00')
        ->assertActionVisible('closeSession')
        ->callAction('closeSession', [
            "counted_{$cashVes->id}" => '415.00',
            "counted_{$cashUsd->id}" => '40.00',
            'notes' => 'Cierre de supervisión',
        ])
        ->assertHasNoActionErrors()
        ->assertActionHidden('closeSession')
        ->assertSee('Cerrada')
        ->assertSee('Con diferencias')
        ->assertSee('Cierre de supervisión');

    $session->refresh();
    expect($session->status)->toBe(CashSessionStatus::Closed)
        ->and($session->closed_by)->toBe($admin->id)
        ->and($session->counts()->where('payment_method_id', $cashVes->id)->firstOrFail()->difference_amount)->toBe('-5.00')
        ->and(AuditLog::where('auditable_type', 'cash_session')
            ->where('auditable_id', $session->id)
            ->where('action', 'closed')
            ->exists())->toBeTrue();
});

it('clamps negative expected cash amount to 0.00 when closing a cash session from office [BR-21]', function () {
    $admin = srUser('administrador');
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->firstOrFail());

    ['session' => $session] = srCreateConfirmedSale($cashier);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Reducimos el fondo de apertura a 0 para que el vuelto de Bs 80 deje un esperado negativo (-80.00).
    $session->counts()->where('payment_method_id', $cashVes->id)->update(['opening_amount' => '0.00']);

    Livewire::test(ViewCashSession::class, ['record' => $session->getKey()])
        ->mountAction('closeSession')
        ->assertActionDataSet(fn (array $data): bool => ($data['counted_'.$cashVes->id] ?? null) === '0.00')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertActionHidden('closeSession');

    expect($session->fresh()->status)->toBe(CashSessionStatus::Closed)
        ->and($session->counts()->where('payment_method_id', $cashVes->id)->firstOrFail()->counted_amount)->toBe('0.00');
});

// --- ProductResource PLU (BR-18) ---

it('shows the optional plu_code column and form field in ProductResource [BR-18]', function () {
    srUser('administrador');

    $product = Product::create([
        'name' => 'Solomo abierto',
        'plu_code' => '00314',
        'product_type' => ProductType::Derived,
        'unit' => Unit::Kilogram,
        'product_category' => ProductCategory::NaturalMeat,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);

    Livewire::test(ListProducts::class)
        ->assertCanSeeTableRecords([$product])
        ->assertSee('00314');

    Livewire::test(CreateProduct::class)
        ->assertFormFieldExists('plu_code');
});

// --- ManageCompanySettings M5 fields ---

it('saves M5 company, IGTF, scale prefix and manual invoice settings with audit [BR-18][BR-20][BR-22][BR-25][C6][C15]', function () {
    $admin = srUser('administrador');

    Livewire::test(ManageCompanySettings::class)
        ->fillForm([
            'name' => 'Distribuidora Demo',
            'rif' => 'J-30999888-1',
            'fiscal_address' => 'Zona Industrial, Galpón 4',
            'brand_color' => '#A51016',
            'accent_color' => '#F6B01A',
            'charcuteria_vat_rate' => '16.00',
            'igtf_enabled' => true,
            'igtf_rate' => '3,5',
            'deviation_threshold_percent' => '2.00',
            'default_currency' => 'USD',
            'scale_ean13_prefix' => '24',
            'require_manual_invoice_on_sale' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = app(CompanySettings::class);
    expect($settings->rif())->toBe('J-30999888-1')
        ->and($settings->fiscalAddress())->toBe('Zona Industrial, Galpón 4')
        ->and($settings->igtfEnabled())->toBeTrue()
        ->and($settings->igtfRate())->toBe('3.50')
        ->and($settings->scaleEan13Prefix())->toBe('24')
        ->and($settings->requireManualInvoiceOnSale())->toBeTrue()
        ->and(AuditLog::where('auditable_type', 'setting')->where('user_id', $admin->id)->count())->toBeGreaterThanOrEqual(6);
});

it('rejects an invalid scale_ean13_prefix in ManageCompanySettings [BR-18]', function () {
    srUser('administrador');

    Livewire::test(ManageCompanySettings::class)
        ->fillForm([
            'name' => 'Distribuidora Demo',
            'scale_ean13_prefix' => '200',
        ])
        ->call('save')
        ->assertHasFormErrors(['scale_ean13_prefix']);
});
