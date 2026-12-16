<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\SetProductPriceAction;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\CreateLotFromPurchaseLineAction;
use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Actions\RegisterCustomerPaymentAction;
use App\Domain\Sales\Actions\ReturnSaleAction;
use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('prevents over-refunding initial payment across successive partial returns and keeps statement running balance exact [BR-31][BR-35][C9]', function () {
    (new RolePermissionSeeder)->run();
    (new PaymentMethodSeeder)->run();
    (new RegisterExchangeRateAction)->execute('100.0000', 'manual');

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('name', 'administrador')->first());

    $product = (new CreateProductAction)->execute('Lomito', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);
    (new SetProductPriceAction)->execute($product, PriceList::Detail, '10.0000', 'USD', $admin->id);

    (new CreateLotFromPurchaseLineAction)->execute(
        sourceType: 'purchase_line',
        sourceId: 1,
        productId: $product->id,
        pieces: null,
        receivedWeightKg: '50.000',
        totalCost: '250.00',
        currency: 'USD',
        exchangeRate: '100.00',
        userId: $admin->id,
    );

    $session = app(OpenCashSessionAction::class)->execute($admin->id, []);
    $cashUsd = PaymentMethod::where('code', 'cash_usd')->firstOrFail();

    $customer = app(UpsertCustomerAction::class)->execute([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-20111222',
        'name' => 'Cliente Devolución',
        'credit_authorized' => true,
        'credit_limit_usd' => '500.00',
        'credit_term_days' => 15,
    ], null, $admin->id);

    // Venta 1: 10 kg × $10 = $100 ($30 pago inicial + $70 crédito).
    $sale1 = app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '10.000']],
        'payments' => [['payment_method_id' => $cashUsd->id, 'amount' => '30.00']],
    ], $admin->id)->sale;

    // Venta 2: 5 kg × $10 = $50 (crédito total) para verificar que la devolución de Venta 1 nunca absorbe deuda de Venta 2.
    app(CreateSaleAction::class)->execute([
        'cash_session_id' => $session->id,
        'customer_id' => $customer->id,
        'payment_condition' => PaymentCondition::Credit->value,
        'lines' => [['product_id' => $product->id, 'quantity' => '5.000']],
        'payments' => [],
    ], $admin->id);

    // Abono de $40 aplicado a Venta 1 -> pendiente de Venta 1 pasa de $70 a $30.
    app(RegisterCustomerPaymentAction::class)->execute([
        'customer_id' => $customer->id,
        'sale_id' => $sale1->id,
        'payment_method_id' => $cashUsd->id,
        'amount' => '40.00',
    ], $admin->id);

    $saleLine1 = $sale1->lines->firstOrFail();
    $returnAction = app(ReturnSaleAction::class);

    // 1.ª devolución: 4 kg ($40). Pendiente = $30 -> salda los $30 de deuda y audita $10 de reintegro del pago inicial.
    $firstReturn = $returnAction->execute($sale1, [
        ['sale_line_id' => $saleLine1->id, 'quantity' => '4.000', 'restock' => true],
    ], $admin->id, 'Devolución parcial 1');

    $firstAudit = AuditLog::where('auditable_type', 'sale_return')->where('auditable_id', $firstReturn->id)->firstOrFail();
    expect($firstAudit->after['cash_refund_owed']['amount_usd'])->toBe('10.00');

    // Estado de cuenta tras 1.ª devolución: saldo corrido final debe ser exactamente $50.00 (Venta 2), nunca $40.00 ni negativo.
    $statement = app(CustomerReceivablesQuery::class)->statementForCustomer($customer->id);
    $lastEntry = end($statement['entries']);
    $firstReturnEntry = collect($statement['entries'])->firstWhere('type', 'return');
    expect($statement['balance_usd'])->toBe('50.00')
        ->and($lastEntry['running_balance_usd'])->toBe('50.00')
        ->and($firstReturnEntry['credit_usd'])->toBe('30.00')
        ->and($firstReturnEntry['meta'])->toContain('Reintegro pago inicial: $ 10,00');

    // 2.ª devolución de 3 kg ($30): solo quedan $20 reintegrables del pago inicial -> DEBE RECHAZARSE.
    expect(fn () => $returnAction->execute($sale1->fresh(), [
        ['sale_line_id' => $saleLine1->id, 'quantity' => '3.000', 'restock' => true],
    ], $admin->id, 'Exceso'))->toThrow(InvalidArgumentException::class);

    // 2.ª devolución de 2 kg ($20): exacta al remanente del pago inicial -> se acepta y audita $20.00 (total reintegrado = $30.00).
    $secondReturn = $returnAction->execute($sale1->fresh(), [
        ['sale_line_id' => $saleLine1->id, 'quantity' => '2.000', 'restock' => true],
    ], $admin->id, 'Devolución parcial 2');

    $secondAudit = AuditLog::where('auditable_type', 'sale_return')->where('auditable_id', $secondReturn->id)->firstOrFail();
    expect($secondAudit->after['cash_refund_owed']['amount_usd'])->toBe('20.00');

    // Estado de cuenta final sigue cerrando exactamente en $50.00 y la 2.ª devolución rebaja $0.00 de CxC.
    $statementAfter = app(CustomerReceivablesQuery::class)->statementForCustomer($customer->id);
    $lastAfter = end($statementAfter['entries']);
    $returnEntriesAfter = collect($statementAfter['entries'])->where('type', 'return')->values();
    expect($statementAfter['balance_usd'])->toBe('50.00')
        ->and($lastAfter['running_balance_usd'])->toBe('50.00')
        ->and($returnEntriesAfter)->toHaveCount(2)
        ->and($returnEntriesAfter[1]['credit_usd'])->toBe('0.00')
        ->and($returnEntriesAfter[1]['meta'])->toContain('Reintegro pago inicial: $ 20,00');
});
