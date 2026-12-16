<?php

declare(strict_types=1);

use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Filament\Facades\Filament;

/*
 * Ayudantes de las pruebas de los botones de la barra superior de la Oficina
 * (timbre de notificaciones y avisos Web Push). El marcado se toma de la página
 * real del panel, no del archivo Blade: se prueba la interfaz pública.
 */

/** Renderiza la Oficina con un usuario que tiene un único permiso y devuelve el HTML. */
function notificationTopbarHtml(PermissionKey $permission): string
{
    $role = Role::create(['name' => 'topbar-'.uniqid()]);
    $role->permissions()->sync([Permission::where('name', $permission->value)->firstOrFail()->id]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    Filament::setCurrentPanel('admin');

    return test()->actingAs($user->fresh())->get('/admin')->assertOk()->getContent();
}

/** Devuelve la etiqueta <button> completa que contiene la marca indicada. */
function notificationTopbarButton(string $html, string $marker): string
{
    preg_match_all("/<button\b(?:[^>\"']|\"[^\"]*\"|'[^']*')*>/s", $html, $matches);

    foreach ($matches[0] as $tag) {
        if (str_contains($tag, $marker)) {
            return $tag;
        }
    }

    throw new RuntimeException("No hay botón con «{$marker}» en la barra superior de la Oficina.");
}

/**
 * Listas de clases de cada rama de un `x-bind:class` con literales (estado sí / estado no).
 *
 * @return list<string>
 */
function notificationTopbarBindClassBranches(string $tag): array
{
    preg_match('/x-bind:class="([^"]*)"/', $tag, $matched);

    // Se descarta la condición (`state === 'subscribed' ?`) y quedan solo las clases de cada rama.
    $value = $matched[1] ?? '';
    $value = str_contains($value, '?') ? substr($value, (int) strpos($value, '?') + 1) : $value;

    preg_match_all("/'([^']*)'/", $value, $branches);

    return $branches[1];
}

/**
 * Clases del marcado, sin atributos ni signos de puntuación.
 *
 * @return list<string>
 */
function notificationTopbarClassTokens(string $markup): array
{
    preg_match_all("/[^\\s\"'=]+/", $markup, $matched);

    return array_values(array_unique($matched[0]));
}

/**
 * Colores de interacción sin variante para el modo oscuro (docs/design.md §2.5: los tokens de
 * superficie no tienen variante oscura, así que el tema solo los sobrescribe en modo claro).
 *
 * @return list<string>
 */
function notificationTopbarMissingDarkCounterparts(string $markup): array
{
    $tokens = notificationTopbarClassTokens($markup);
    $sizeOrAlign = ['xs', 'sm', 'base', 'lg', 'xl', '2xl', '3xl', 'left', 'right', 'center', 'start', 'end'];
    $missing = [];

    foreach ($tokens as $token) {
        if (str_starts_with($token, 'dark:')) {
            continue;
        }

        if (preg_match('/^text-(.+)$/', $token, $value) === 1 && in_array($value[1], $sizeOrAlign, true)) {
            continue;
        }

        $required = match (true) {
            preg_match('/^hover:bg-(.+)$/', $token) === 1 => 'dark:hover:bg-',
            preg_match('/^hover:text-(.+)$/', $token) === 1 => 'dark:hover:text-',
            preg_match('/^text-(.+)$/', $token) === 1 => 'dark:text-',
            preg_match('/^focus-visible:ring-(.+)$/', $token) === 1 => 'dark:focus-visible:ring-',
            default => null,
        };

        if ($required === null) {
            continue;
        }

        foreach ($tokens as $candidate) {
            if (str_starts_with($candidate, $required)) {
                continue 2;
            }
        }

        $missing[] = $token;
    }

    return $missing;
}

/**
 * Usos de tokens de superficie con prefijo `dark:`: en el tema no existen (docs/design.md §2.5).
 *
 * @return list<string>
 */
function notificationTopbarDarkTokenLeaks(string $markup): array
{
    $lightOnly = 'line-soft|ink-muted|brand-soft|accent-soft|on-accent-soft|canvas|surface|line|ink|brand|accent';

    preg_match_all('/dark:(?:hover:|focus:|focus-visible:)*(?:bg|text|ring|border)-('.$lightOnly.')\b/', $markup, $matched);

    return array_values(array_unique($matched[0]));
}

/** Valor del fondo oscuro en reposo de una lista de clases (sin el prefijo `dark:bg-`). */
function notificationTopbarDarkBackground(string $classes): ?string
{
    preg_match('/(?<![\w:-])dark:bg-([^\s"]+)/', $classes, $matched);

    return $matched[1] ?? null;
}

/** Valor del fondo oscuro al pasar el cursor (sin el prefijo `dark:hover:bg-`). */
function notificationTopbarDarkHoverBackground(string $classes): ?string
{
    preg_match('/(?<![\w:-])dark:hover:bg-([^\s"]+)/', $classes, $matched);

    return $matched[1] ?? null;
}
