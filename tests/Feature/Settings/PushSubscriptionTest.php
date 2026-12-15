<?php

declare(strict_types=1);

use App\Domain\Settings\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('stores, reassigns and deletes a push subscription for the authenticated user', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $payload = [
        'endpoint' => 'https://push.example.test/sub/abc-123',
        'keys' => [
            'p256dh' => 'BExamplePublicKey1234567890',
            'auth' => 'AuthToken1234',
        ],
        'contentEncoding' => 'aes128gcm',
    ];

    $this->actingAs($userA)
        ->postJson('/push/subscriptions', $payload)
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect(PushSubscription::count())->toBe(1)
        ->and(PushSubscription::firstOrFail()->user_id)->toBe($userA->id);

    // El mismo navegador inicia sesión con otro usuario: reasigna sin duplicar.
    $this->actingAs($userB)
        ->postJson('/push/subscriptions', $payload)
        ->assertOk();

    expect(PushSubscription::count())->toBe(1)
        ->and(PushSubscription::firstOrFail()->user_id)->toBe($userB->id);

    // Otro usuario no puede borrar la suscripción ajena.
    $this->actingAs($userA)
        ->deleteJson('/push/subscriptions', ['endpoint' => $payload['endpoint']])
        ->assertOk();

    expect(PushSubscription::count())->toBe(1);

    // El dueño sí puede eliminar su suscripción.
    $this->actingAs($userB)
        ->deleteJson('/push/subscriptions', ['endpoint' => $payload['endpoint']])
        ->assertOk();

    expect(PushSubscription::count())->toBe(0);
});

it('rejects unauthenticated or invalid push subscription requests', function () {
    $this->postJson('/push/subscriptions', [])->assertUnauthorized();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/push/subscriptions', [
            'endpoint' => 'not-a-url',
            'keys' => ['p256dh' => '', 'auth' => ''],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['endpoint', 'keys.p256dh', 'keys.auth']);
});
