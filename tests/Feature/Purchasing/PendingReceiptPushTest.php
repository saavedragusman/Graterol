<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\CreateProductAction;
use App\Domain\Catalog\ProductCategory;
use App\Domain\Catalog\ProductType;
use App\Domain\Catalog\Unit;
use App\Domain\Purchasing\Actions\CreatePurchaseAction;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Settings\Actions\RegisterExchangeRateAction;
use App\Domain\Settings\Actions\SavePushSubscriptionAction;
use App\Domain\Settings\Models\PushSubscription;
use App\Domain\Settings\Models\Role;
use App\Jobs\SendPendingReceiptPushJob;
use App\Models\User;
use App\Support\WebPush\WebPushSender;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('dispatches SendPendingReceiptPushJob after committing a draft purchase [C7]', function () {
    Queue::fake();
    (new RegisterExchangeRateAction)->execute('85.5000', 'manual');

    $supplier = Supplier::factory()->create();
    $product = (new CreateProductAction)->execute('Pollo entero', ProductType::RawMaterial, Unit::Kilogram, ProductCategory::NaturalMeat);

    $purchase = (new CreatePurchaseAction)->execute(
        supplierId: $supplier->id,
        invoiceNumber: 'F-9001',
        invoiceDate: now(),
        lines: [
            ['product_id' => $product->id, 'invoiced_weight_kg' => '25.000', 'line_amount' => '50.0000'],
        ],
    );

    Queue::assertPushed(SendPendingReceiptPushJob::class, function (SendPendingReceiptPushJob $job) use ($purchase): bool {
        return $job->purchaseId === $purchase->id;
    });
});

it('sends pending receipt push only to active users with receive permission and prunes expired subscriptions [C7][C14]', function () {
    (new RolePermissionSeeder)->run();

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $admin = User::factory()->create();
    $admin->roles()->attach(Role::where('name', 'administrador')->first());

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $inactiveButcher = User::factory()->inactive()->create();
    $inactiveButcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $saver = new SavePushSubscriptionAction;
    $butcherSub = $saver->execute($butcher->id, 'https://push.test/butcher', 'pk1', 'auth1');
    $adminSub = $saver->execute($admin->id, 'https://push.test/admin', 'pk2', 'auth2');
    $cashierSub = $saver->execute($cashier->id, 'https://push.test/cashier', 'pk3', 'auth3');
    $inactiveSub = $saver->execute($inactiveButcher->id, 'https://push.test/inactive', 'pk4', 'auth4');

    $supplier = Supplier::factory()->create(['name' => 'Avícola Central']);
    $purchase = Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'F-3300',
        'supplier_invoice_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'status' => 'draft',
    ]);

    $capturedIds = [];
    $capturedPayload = [];

    $fakeSender = new class($adminSub->id, $capturedIds, $capturedPayload) implements WebPushSender
    {
        /**
         * @param  list<int>  $capturedIds
         * @param  array<string, mixed>  $capturedPayload
         */
        public function __construct(
            private readonly int $expiredId,
            public array &$capturedIds,
            public array &$capturedPayload,
        ) {}

        public function send(iterable $subscriptions, array $payload): array
        {
            foreach ($subscriptions as $sub) {
                $this->capturedIds[] = (int) $sub->id;
            }
            $this->capturedPayload = $payload;

            return [$this->expiredId];
        }
    };

    (new SendPendingReceiptPushJob($purchase->id))->handle($fakeSender);

    expect($capturedIds)->toEqualCanonicalizing([$butcherSub->id, $adminSub->id])
        ->and($capturedIds)->not->toContain($cashierSub->id)
        ->and($capturedIds)->not->toContain($inactiveSub->id)
        ->and($capturedPayload['title'])->toBe('Nueva recepción pendiente')
        ->and($capturedPayload['body'])->toContain('Avícola Central')
        ->and($capturedPayload['body'])->toContain('F-3300')
        ->and($capturedPayload['url'])->toBe("/purchasing/receipts/{$purchase->id}");

    // La suscripción expirada del admin se depuró; las demás siguen vivas.
    expect(PushSubscription::find($adminSub->id))->toBeNull()
        ->and(PushSubscription::find($butcherSub->id))->not->toBeNull()
        ->and(PushSubscription::find($cashierSub->id))->not->toBeNull();
});

it('skips sending when the purchase is no longer in draft', function () {
    $supplier = Supplier::factory()->create();
    $purchase = Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'F-4400',
        'supplier_invoice_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'status' => 'received',
    ]);

    $called = false;
    $fakeSender = new class($called) implements WebPushSender
    {
        public function __construct(public bool &$called) {}

        public function send(iterable $subscriptions, array $payload): array
        {
            $this->called = true;

            return [];
        }
    };

    (new SendPendingReceiptPushJob($purchase->id))->handle($fakeSender);

    expect($called)->toBeFalse();
});
