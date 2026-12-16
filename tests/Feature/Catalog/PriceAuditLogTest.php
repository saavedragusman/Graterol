<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\Actions\SetProductPriceAction;
use App\Domain\Catalog\PriceList;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Settings\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('records immutable audit logs on product price creation and updates without duplicating unchanged saves [C15]', function () {
    $admin = User::factory()->create();
    $product = (new CreateProductAction)->execute('Punta trasera', ProductType::Derived, Unit::Kilogram, ProductCategory::NaturalMeat);

    $action = new SetProductPriceAction;
    $price = $action->execute($product, PriceList::Detail, '9.5000', 'USD', $admin->id);

    $createdLog = AuditLog::where('auditable_type', 'product_price')
        ->where('auditable_id', $price->id)
        ->where('action', 'product_price.created')
        ->first();

    expect($createdLog)->not->toBeNull()
        ->and($createdLog->user_id)->toBe($admin->id)
        ->and($createdLog->before)->toBeNull()
        ->and($createdLog->after)->toMatchArray([
            'product_id' => $product->id,
            'price_list' => 'detail',
            'amount' => '9.5000',
            'currency' => 'USD',
        ]);

    // Guardar exactamente el mismo precio y moneda no genera ruido en audit_logs.
    $action->execute($product, PriceList::Detail, '9.50', 'USD', $admin->id);
    expect(AuditLog::where('auditable_type', 'product_price')->count())->toBe(1);

    // Cambiar el precio registra valores antes y después.
    $action->execute($product, PriceList::Detail, '10.2500', 'USD', $admin->id);

    $updatedLog = AuditLog::where('auditable_type', 'product_price')
        ->where('auditable_id', $price->id)
        ->where('action', 'product_price.updated')
        ->first();

    expect($updatedLog)->not->toBeNull()
        ->and($updatedLog->user_id)->toBe($admin->id)
        ->and($updatedLog->before['amount'])->toBe('9.5000')
        ->and($updatedLog->after['amount'])->toBe('10.2500');
});
