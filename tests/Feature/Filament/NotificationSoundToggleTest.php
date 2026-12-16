<?php

declare(strict_types=1);

use App\Domain\Settings\PermissionKey;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;

require_once __DIR__.'/Support/notificationTopbarHelpers.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

// S1 (B3, AGENTS §6 y docs/design.md §2.1/§2.5): el timbre de la barra superior solo usa tokens
// del tema de la Oficina, con su variante de tema oscuro coherente con el resto del panel.

it('paints the notification sound toggle with office theme tokens [S1]', function () {
    $html = notificationTopbarHtml(PermissionKey::PosSell);
    $button = notificationTopbarButton($html, 'data-testid="filament-notification-sound-toggle"');

    // Token de reposo, hover y anillo de foco tomados de resources/css/app.css (@theme inline),
    // que es el mapa que resources/css/filament/admin/theme.css aplica al panel.
    expect($button)->toContain('text-ink-muted')
        ->and($button)->toContain('hover:bg-line-soft')
        ->and($button)->toContain('hover:text-ink')
        ->and($button)->toContain('focus-visible:ring-brand');
});

it('keeps raw Tailwind palettes out of the notification sound toggle [S1]', function () {
    $html = notificationTopbarHtml(PermissionKey::PosSell);
    $button = notificationTopbarButton($html, 'data-testid="filament-notification-sound-toggle"');

    expect($button)->not->toMatch('/\b(?:dark:)?(?:hover:|focus:|focus-visible:)*(?:bg|text|ring|border)-(?:gray|primary|slate|zinc|neutral|stone)-\d{2,3}\b/');
});

it('gives every notification sound toggle interaction color a dark variant [S1]', function () {
    $html = notificationTopbarHtml(PermissionKey::PosSell);
    $button = notificationTopbarButton($html, 'data-testid="filament-notification-sound-toggle"');

    expect(notificationTopbarMissingDarkCounterparts($button))->toBe([])
        ->and(notificationTopbarDarkTokenLeaks($button))->toBe([]);
});

// PRESERVE: el comportamiento accesible previo del timbre no cambia al tokenizar sus colores.

it('keeps the accessible state and both icons of the notification sound toggle [PRESERVE]', function () {
    $html = notificationTopbarHtml(PermissionKey::PosSell);
    $button = notificationTopbarButton($html, 'data-testid="filament-notification-sound-toggle"');

    expect($button)->toContain(':aria-pressed="muted')
        ->and($button)->toContain(':aria-label="muted')
        ->and($button)->toContain('x-on:click="toggleMute()"')
        ->and($html)->toContain('x-show="!muted"')
        ->and($html)->toContain('x-show="muted"');
});

// S2 (B6): un solo dueño de la preferencia de silencio. El panel no puede importar módulos desde
// Alpine, así que el entry de Vite publica el puente en window y el Blade deja de tocar localStorage.

it('loads the shared preference entry from the office page [S2]', function () {
    $html = notificationTopbarHtml(PermissionKey::PosSell);

    expect($html)->toContain(Vite::asset('resources/js/filament/notification-sound-prefs.ts'));
});

it('consumes the shared bridge instead of reading localStorage itself [S2]', function () {
    $blade = (string) file_get_contents(resource_path('views/filament/notification-sound-toggle.blade.php'));

    expect($blade)->not->toContain('localStorage.getItem')
        ->and($blade)->not->toContain('localStorage.setItem')
        ->and($blade)->not->toContain('window.localStorage')
        ->and($blade)->toContain('window.erpNotificationSoundPrefs')
        ->and($blade)->toContain('resources/js/filament/notification-sound-prefs.ts');
});

// PRESERVE: la lógica del timbre (un solo hook de Livewire, observación del contador y limpieza).

it('keeps the bell wiring while sharing the mute preference [PRESERVE]', function () {
    $blade = (string) file_get_contents(resource_path('views/filament/notification-sound-toggle.blade.php'));

    expect($blade)->toContain('__erpNotifHookRegistered')
        ->and($blade)->toContain('checkUnreadIncrease()')
        ->and($blade)->toContain('playBell()')
        ->and($blade)->toContain('x-cloak');
});
