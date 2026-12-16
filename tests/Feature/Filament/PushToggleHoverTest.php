<?php

declare(strict_types=1);

use App\Domain\Settings\PermissionKey;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/Support/notificationTopbarHelpers.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    // El botón solo se dibuja con Web Push configurado (el Blade exige la clave VAPID).
    config(['services.webpush.vapid_public_key' => 'test-vapid-public-key']);
});

// S3 (pedido del humano, L1): «note que el boton de activar sonido el hover queda en letra blanca
// y no se ve». El botón «Activar avisos» conserva `dark:text-white` pero el hover aplicaba un fondo
// claro sin variante oscura, así que el texto blanco quedaba sobre un fondo casi blanco.

it('gives the idle push toggle a dark hover background that is not the light token [S3]', function () {
    $html = notificationTopbarHtml(PermissionKey::PurchasingReceive);
    $button = notificationTopbarButton($html, 'x-on:click="toggle"');

    $branches = notificationTopbarBindClassBranches($button);
    expect($branches)->toHaveCount(2);

    [$subscribed, $idle] = $branches;

    expect($idle)->toContain('hover:bg-line-soft')
        ->and(notificationTopbarDarkHoverBackground($idle))->not->toBeNull()
        ->and(notificationTopbarMissingDarkCounterparts($idle))->toBe([])
        ->and(notificationTopbarMissingDarkCounterparts($subscribed))->toBe([]);
});

it('keeps the push toggle dark hover distinct from its resting dark background [S3]', function () {
    $html = notificationTopbarHtml(PermissionKey::PurchasingReceive);
    $button = notificationTopbarButton($html, 'x-on:click="toggle"');

    [, $idle] = notificationTopbarBindClassBranches($button);

    expect(notificationTopbarDarkBackground($idle))->not->toBeNull()
        ->and(notificationTopbarDarkHoverBackground($idle))->not->toBe(notificationTopbarDarkBackground($idle));
});

it('never uses light-only surface tokens with a dark prefix in the push toggle [S3]', function () {
    $html = notificationTopbarHtml(PermissionKey::PurchasingReceive);
    $button = notificationTopbarButton($html, 'x-on:click="toggle"');

    expect(notificationTopbarDarkTokenLeaks($button))->toBe([]);
});

// PRESERVE: los tres estados y el gate del botón siguen como antes.

it('keeps the push toggle labels for its three states [PRESERVE]', function () {
    $html = notificationTopbarHtml(PermissionKey::PurchasingReceive);

    expect($html)->toContain('Activar avisos')
        ->and($html)->toContain('Avisos activos')
        ->and($html)->toContain('Avisos bloqueados');
});

it('still hides the push toggle when Web Push is not configured [PRESERVE]', function () {
    config(['services.webpush.vapid_public_key' => null]);

    expect(notificationTopbarHtml(PermissionKey::PurchasingReceive))->not->toContain('Activar avisos');
});
