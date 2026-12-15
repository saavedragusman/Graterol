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
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Actions\VoidSaleAction;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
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

function setupPosFixture(User $user): array
{
    ExchangeRate::create([
        'rate' => '200.00',
        'source' => 'manual',
        'registered_by' => $user->id,
        'effective_at' => now()->subHours(2),
    ]);

    $exempt = Product::create([
        'name' => 'Muslo de pollo',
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
    ProductPrice::create([
        'product_id' => $exempt->id,
        'price_list' => PriceList::Wholesale->value,
        'amount' => '3.5000',
        'currency' => 'USD',
    ]);

    $taxable = Product::create([
        'name' => 'Jamón cocido',
        'plu_code' => '00201',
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

    $batch1 = Batch::create([
        'code' => 'L-6001',
        'product_id' => $exempt->id,
        'source_type' => 'butchery_order_line',
        'source_id' => 6001,
        'unit' => 'kg',
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch1->id,
        'quantity' => '10.000',
        'type' => MovementType::ButcheryOut->value,
        'unit_cost' => '2.5000',
        'total_cost' => '25.00',
        'user_id' => $user->id,
        'reference_type' => 'butchery_order',
        'reference_id' => 6001,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $batch2 = Batch::create([
        'code' => 'L-6002',
        'product_id' => $taxable->id,
        'source_type' => 'purchase_line',
        'source_id' => 6002,
        'unit' => 'kg',
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'currency' => 'USD',
        'received_at' => now(),
    ]);
    InventoryMovement::create([
        'batch_id' => $batch2->id,
        'quantity' => '10.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '6.0000',
        'total_cost' => '60.00',
        'user_id' => $user->id,
        'reference_type' => 'purchase',
        'reference_id' => 6002,
        'reason' => 'Stock inicial',
        'occurred_at' => now(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($user->id);

    return [$exempt, $taxable, $batch1, $batch2, $session];
}

it('creates a mixed-payment sale via HTTP without requiring manual invoice, then attaches invoice later [BR-18][BR-19][BR-23][BR-24][BR-25]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());
    [$exempt, $taxable, $batch1, $batch2, $session] = setupPosFixture($cashier);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    // 2 kg exento ($8 = Bs 1600) + 1 kg gravado ($10 = Bs 2000 + IVA 16% Bs 320) = Bs 3920.00
    $uuid = (string) Str::uuid();
    $response = $this->actingAs($cashier)->postJson(route('pos.sales.store'), [
        'client_uuid' => $uuid,
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'taxpayer',
            'document_id' => 'J-30112233-4',
            'name' => 'Restaurante Demo, C.A.',
        ],
        'lines' => [
            ['product_id' => $exempt->id, 'quantity' => '2.000'],
            ['product_id' => $taxable->id, 'quantity' => '1.000'],
        ],
        'payments' => [
            ['payment_method_id' => $cashUsd->id, 'amount' => '15.00'],
            ['payment_method_id' => $cashVes->id, 'amount' => '1000.00'],
        ],
        'change_currency' => 'VES',
        'change_payment_method_id' => $cashVes->id,
    ]);

    $response->assertCreated()
        ->assertJsonPath('was_duplicate', false)
        ->assertJsonPath('sale.total_ves', '3920.00')
        ->assertJsonPath('sale.exempt_subtotal_ves', '1600.00')
        ->assertJsonPath('sale.taxable_subtotal_ves', '2000.00')
        ->assertJsonPath('sale.tax_total_ves', '320.00')
        ->assertJsonPath('sale.change_amount', '80.00')
        ->assertJsonPath('sale.fiscal_document', null);

    expect((new StockBalance)->forBatch($batch1->id))->toBe('8.000')
        ->and((new StockBalance)->forBatch($batch2->id))->toBe('9.000');

    // DEC-07 A: carga diferida de factura manual sobre la venta ya confirmada.
    $saleId = $response->json('sale.id');
    $this->actingAs($cashier)
        ->postJson(route('pos.sales.fiscal-document', $saleId), [
            'invoice_number' => '000501',
            'control_number' => '00-000501',
        ])
        ->assertCreated()
        ->assertJsonPath('fiscal_document.invoice_number', '000501')
        ->assertJsonPath('fiscal_document.is_duplicate_number', false);
});

it('syncs offline sales idempotently, recalculates server totals and records price or rate discrepancies [BR-26][C5]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());
    [$exempt, , $batch1, , $session] = setupPosFixture($cashier);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Cambiamos la tasa en el servidor después de que la tablet hiciera la venta offline (de 200.00 a 210.00).
    ExchangeRate::create([
        'rate' => '210.00',
        'source' => 'manual',
        'registered_by' => $cashier->id,
        'effective_at' => now()->subMinute(),
    ]);

    $uuid = (string) Str::uuid();
    $payload = [
        'sales' => [[
            'client_uuid' => $uuid,
            'cash_session_id' => $session->id,
            'customer' => [
                'type' => 'final_consumer',
                'document_id' => 'V-19111222',
                'name' => 'Cliente Offline',
            ],
            'lines' => [['product_id' => $exempt->id, 'quantity' => '1.000']],
            // El cajero cobró Bs 800.00 con la tasa vieja (200.00), pero el servidor ahora calcula Bs 840.00 (210.00).
            'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '800.00']],
            'sold_at' => now()->subMinutes(15)->toIso8601String(),
            'provisional' => [
                'exchange_rate' => '200.00',
                'total_ves' => '800.00',
                'total_usd' => '4.00',
            ],
        ]],
    ];

    $sync1 = $this->actingAs($cashier)->postJson(route('pos.sales.sync'), $payload);
    $sync1->assertOk()
        ->assertJsonPath('results.0.status', 'synced')
        ->assertJsonPath('results.0.has_sync_discrepancy', true)
        ->assertJsonPath('results.0.total_ves', '840.00');

    // Reenvío del mismo client_uuid: idempotente, NO duplica ni vuelve a descontar stock.
    $sync2 = $this->actingAs($cashier)->postJson(route('pos.sales.sync'), $payload);
    $sync2->assertOk()
        ->assertJsonPath('results.0.status', 'duplicate');

    expect(Sale::where('client_uuid', $uuid)->count())->toBe(1)
        ->and((new StockBalance)->forBatch($batch1->id))->toBe('9.000');

    $sale = Sale::where('client_uuid', $uuid)->firstOrFail();
    expect($sale->has_sync_discrepancy)->toBeTrue()
        ->and($sale->sync_discrepancy_details['exchange_rate']['offline'])->toBe('200.00')
        ->and($sale->sync_discrepancy_details['exchange_rate']['server'])->toBe('210.00');
});

it('preserves customer phone and address when syncing an offline sale [BR-26]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());
    [$exempt, , , , $session] = setupPosFixture($cashier);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();
    $uuid = (string) Str::uuid();

    $this->actingAs($cashier)
        ->postJson(route('pos.sales.sync'), [
            'sales' => [[
                'client_uuid' => $uuid,
                'cash_session_id' => $session->id,
                'customer' => [
                    'type' => 'final_consumer',
                    'document_id' => 'V-19555666',
                    'name' => 'María Contacto',
                    'phone' => '0414-5551234',
                    'address' => 'Av. Bolívar, Valera',
                ],
                'lines' => [['product_id' => $exempt->id, 'quantity' => '1.000']],
                'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '800.00']],
                'sold_at' => now()->subMinutes(5)->toIso8601String(),
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('results.0.status', 'synced');

    $sale = Sale::with('customer')->where('client_uuid', $uuid)->firstOrFail();
    expect($sale->customer->phone)->toBe('0414-5551234')
        ->and($sale->customer->address)->toBe('Av. Bolívar, Valera');
});

it('voids a sale restoring kardex and voiding fiscal document with audit log [BR-03][C10][C12][C15]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$exempt, , $batch1, , $session] = setupPosFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $result = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-19222333',
            'name' => 'Cliente Anulación',
        ],
        'lines' => [['product_id' => $exempt->id, 'quantity' => '2.500']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '2000.00']],
        'invoice_number' => '000900',
        'control_number' => '00-000900',
    ], $admin->id);

    expect((new StockBalance)->forBatch($batch1->id))->toBe('7.500');

    $voided = app(VoidSaleAction::class)->execute($result->sale, $admin->id, 'Error en producto digitado');

    expect($voided->status)->toBe(SaleStatus::Voided)
        ->and((new StockBalance)->forBatch($batch1->id))->toBe('10.000')
        ->and($voided->fiscalDocument->status)->toBe(FiscalDocumentStatus::Voided)
        ->and(AuditLog::where('auditable_type', 'sale')->where('auditable_id', $voided->id)->where('action', 'voided')->exists())->toBeTrue();
});

it('registers partial returns with optional restock and prevents over-returning [BR-03][C9][C15]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());
    [$exempt, , $batch1, , $session] = setupPosFixture($admin);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $result = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-19333444',
            'name' => 'Cliente Devolución',
        ],
        'lines' => [['product_id' => $exempt->id, 'quantity' => '4.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '3200.00']],
    ], $admin->id);

    $saleLine = $result->sale->lines->firstOrFail();
    expect((new StockBalance)->forBatch($batch1->id))->toBe('6.000');

    $return = app(ReturnSaleAction::class)->execute(
        sale: $result->sale,
        lines: [['sale_line_id' => $saleLine->id, 'quantity' => '1.500', 'restock' => true]],
        userId: $admin->id,
        reason: 'Cliente devolvió parte del pedido',
    );

    expect((string) $return->total_ves)->toBe('1200.00')
        ->and((new StockBalance)->forBatch($batch1->id))->toBe('7.500')
        ->and(AuditLog::where('auditable_type', 'sale_return')->where('auditable_id', $return->id)->exists())->toBeTrue();

    // Intentar devolver más de lo restante (quedan 2.500): rechaza.
    expect(fn () => app(ReturnSaleAction::class)->execute(
        sale: $result->sale,
        lines: [['sale_line_id' => $saleLine->id, 'quantity' => '3.000', 'restock' => false]],
        userId: $admin->id,
        reason: 'Exceso',
    ))->toThrow(InvalidArgumentException::class);
});

it('forbids unauthorized users from accessing POS bootstrap and endpoints [BR-03][C14]', function () {
    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $this->actingAs($butcher)->get(route('pos.index'))->assertForbidden();
    $this->actingAs($butcher)->getJson(route('pos.bootstrap'))->assertForbidden();
    $this->actingAs($butcher)->postJson(route('pos.sales.store'), [])->assertForbidden();
});

it('forbids a cashier from attaching a manual invoice to another cashier sale [BR-25][C14]', function () {
    $cashierA = User::factory()->create();
    $cashierA->roles()->attach(Role::where('name', 'cajero')->first());
    [$exempt, , , , $sessionA] = setupPosFixture($cashierA);

    $cashierB = User::factory()->create();
    $cashierB->roles()->attach(Role::where('name', 'cajero')->first());

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $sessionA->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-19444555',
            'name' => 'Cliente Factura',
        ],
        'lines' => [['product_id' => $exempt->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '800.00']],
    ], $cashierA->id)->sale;

    $this->actingAs($cashierB)
        ->postJson(route('pos.sales.fiscal-document', $sale), [
            'invoice_number' => '000701',
            'control_number' => '00-000701',
        ])
        ->assertForbidden();

    $this->actingAs($cashierA)
        ->postJson(route('pos.sales.fiscal-document', $sale), [
            'invoice_number' => '000701',
            'control_number' => '00-000701',
        ])
        ->assertCreated();
});

it('keeps exact cent sum and multi-batch kardex integrity across successive partial returns [C9][C10][DEC-09]', function () {
    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('is_system', true)->first());

    ExchangeRate::create([
        'rate' => '1.00',
        'source' => 'manual',
        'registered_by' => $admin->id,
        'effective_at' => now()->subHour(),
    ]);

    // Producto de 3 unidades por 10.00 Bs (precio unitario 3.3333 USD * tasa 1.00 -> 3 * 3.3333 = 9.9999 -> 10.00 Bs).
    $product = Product::create([
        'name' => 'Combo 3 piezas',
        'product_type' => ProductType::Resale,
        'unit' => Unit::Piece,
        'product_category' => ProductCategory::Other,
        'tax_rate' => '0.00',
        'is_tax_exempt' => true,
        'active' => true,
    ]);
    ProductPrice::create([
        'product_id' => $product->id,
        'price_list' => PriceList::Detail->value,
        'amount' => '3.3333',
        'currency' => 'USD',
    ]);

    // Dos lotes: lote A (2 piezas, vence antes) y lote B (2 piezas, vence después).
    $batchA = Batch::create([
        'code' => 'L-7001',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 7001,
        'unit' => 'piece',
        'unit_cost' => '2.0000',
        'total_cost' => '4.00',
        'currency' => 'USD',
        'received_at' => now()->subDays(2),
        'expires_at' => now()->addDays(2),
    ]);
    InventoryMovement::create([
        'batch_id' => $batchA->id,
        'quantity' => '2.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '2.0000',
        'total_cost' => '4.00',
        'user_id' => $admin->id,
        'reference_type' => 'purchase',
        'reference_id' => 7001,
        'reason' => 'Stock A',
        'occurred_at' => now()->subDays(2),
    ]);

    $batchB = Batch::create([
        'code' => 'L-7002',
        'product_id' => $product->id,
        'source_type' => 'purchase_line',
        'source_id' => 7002,
        'unit' => 'piece',
        'unit_cost' => '2.5000',
        'total_cost' => '5.00',
        'currency' => 'USD',
        'received_at' => now()->subDay(),
        'expires_at' => now()->addDays(5),
    ]);
    InventoryMovement::create([
        'batch_id' => $batchB->id,
        'quantity' => '2.000',
        'type' => MovementType::PurchaseIn->value,
        'unit_cost' => '2.5000',
        'total_cost' => '5.00',
        'user_id' => $admin->id,
        'reference_type' => 'purchase',
        'reference_id' => 7002,
        'reason' => 'Stock B',
        'occurred_at' => now()->subDay(),
    ]);

    $session = app(OpenCashSessionAction::class)->execute($admin->id);
    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    // Venta de 3 piezas (consume 2 del lote A y 1 del lote B): subtotal exacto = 10.00 Bs.
    $sale = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer' => [
            'type' => 'final_consumer',
            'document_id' => 'V-19555666',
            'name' => 'Cliente Parcial',
        ],
        'lines' => [['product_id' => $product->id, 'quantity' => '3.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '10.00']],
    ], $admin->id)->sale;

    $saleLine = $sale->lines->firstOrFail();
    expect((string) $saleLine->line_subtotal_ves)->toBe('10.00')
        ->and((new StockBalance)->forBatch($batchA->id))->toBe('0.000')
        ->and((new StockBalance)->forBatch($batchB->id))->toBe('1.000');

    // Tres devoluciones parciales de 1 pieza cada una: 3.33 + 3.33 + 3.34 = 10.00 Bs exactos (C9).
    $r1 = app(ReturnSaleAction::class)->execute($sale, [['sale_line_id' => $saleLine->id, 'quantity' => '1.000', 'restock' => true]], $admin->id, 'Dev 1');
    $r2 = app(ReturnSaleAction::class)->execute($sale, [['sale_line_id' => $saleLine->id, 'quantity' => '1.000', 'restock' => true]], $admin->id, 'Dev 2');
    $r3 = app(ReturnSaleAction::class)->execute($sale, [['sale_line_id' => $saleLine->id, 'quantity' => '1.000', 'restock' => true]], $admin->id, 'Dev 3');

    expect((string) $r1->total_ves)->toBe('3.33')
        ->and((string) $r2->total_ves)->toBe('3.33')
        ->and((string) $r3->total_ves)->toBe('3.34')
        // C10: cada lote vuelve exactamente a su saldo original sin desbordar el último lote.
        ->and((new StockBalance)->forBatch($batchA->id))->toBe('2.000')
        ->and((new StockBalance)->forBatch($batchB->id))->toBe('2.000');
});

it('redirects unauthenticated guests from /pos to /admin/login and returns 401 on JSON endpoints', function () {
    $this->get(route('pos.index'))->assertRedirect('/admin/login');
    $this->postJson(route('pos.sales.store'), [])->assertUnauthorized();
});

it('requires a registered or inline customer to confirm a sale [BR-23]', function () {
    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());
    [$exempt, , , , $session] = setupPosFixture($cashier);

    $cashVes = PaymentMethod::where('code', 'cash_ves')->firstOrFail();

    $this->actingAs($cashier)
        ->postJson(route('pos.sales.store'), [
            'cash_session_id' => $session->id,
            'lines' => [['product_id' => $exempt->id, 'quantity' => '1.000']],
            'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '800.00']],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['customer_id']);

    expect(fn () => app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'lines' => [['product_id' => $exempt->id, 'quantity' => '1.000']],
        'payments' => [['payment_method_id' => $cashVes->id, 'amount' => '800.00']],
    ], $cashier->id))->toThrow(InvalidArgumentException::class, 'cliente');
});
