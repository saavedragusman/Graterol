# ODD · Timbre de notificaciones: tokens, preferencia única y hover del botón de avisos

Feature: `notification-sound-toggle` · Rama: `fix/notification-sound-toggle` (base `fix/inventory-expiry-day`)

## 1. Fuente

`odd/tasks/notifications-inbox.md` §7.2 (B3 y B6, deferidos al tema del timbre) y el reporte del humano en L1/L2 sobre el hover ilegible del botón «Activar avisos» en tema oscuro (imagen adjunta: píldora clara con texto blanco).

## 2. Alcance

| Referencia | Qué cubre |
|---|---|
| AGENTS §6, `docs/design.md` §2 | Colores solo por tokens; nada de `gray-*`/`primary-*` crudos en el Blade del timbre. |
| C6 | Tema configurable: los tokens vienen del tema de la Oficina (`resources/css/filament/admin/`), no se edita `docs/design.md`. |
| BR-26 / DEC-NOTIF | La preferencia de silencio sigue persistiendo en `localStorage` con la clave `erp_notif_sound_muted`. |

Fuera de alcance: `docs/design.md` y `docs/design/screens/` (no se editan), la lógica del timbre (sonido, hook de Livewire) y cualquier otro botón de la barra superior.

## 3. Decisiones

Sin decisiones pendientes. Se usan tokens que ya existan en el tema de la Oficina; si falta un token, se usa el más cercano de `docs/design.md` §2 (p. ej. `ink-muted` para el ícono en reposo) sin inventar colores ni hex.

## 4. Specs

- **S1 (B3):** «`resources/views/filament/notification-sound-toggle.blade.php:96` usa `text-gray-500`, `hover:bg-gray-100` y `ring-primary-500`: colores fuera de los tokens de `docs/design.md` §2 (AGENTS §6).»
- **S2 (B6):** «la preferencia de silencio está implementada dos veces (`resources/js/lib/bellSound.ts:1` y el Blade, `:9` y `:32`) y sin evento `storage`, así que dos pestañas quedan desincronizadas.»
- **S3 (hover del botón de avisos):** pedido literal del humano: «note que el boton de activar sonido el hover queda en letra blanca y no se ve». El botón «Activar avisos» (`resources/views/filament/push-toggle.blade.php`) en tema oscuro conserva `dark:text-white` pero el hover aplica `hover:bg-line-soft` (fondo claro) sin variante oscura, así que el texto blanco queda sobre fondo casi blanco.

## 5. Diseño técnico

- **T1 (S1):** el botón del timbre toma color, hover y anillo de foco de los tokens del tema de la Oficina (los que el CSS del panel mapea a `--color-*`), con su variante de tema oscuro coherente con el resto del panel.
- **T2 (S2):** un solo dueño de la preferencia en `resources/js/lib/bellSound.ts` (lectura, escritura y suscripción), con listener del evento `storage` de `window` para que dos pestañas se mantengan sincronizadas; el Blade deja de leer/escribir `localStorage` por su cuenta y consume ese módulo (o un wrapper mínimo). Test Vitest de la suscripción/sincronización.
- **T3 (S3):** el botón «Activar avisos» recibe variante de hover para tema oscuro (y para el estado «Avisos activos» si también queda ilegible), manteniendo legibles los tres estados.
- **T4:** gate completo (Pest, Pint, Larastan, Vitest, build) y evidencia en este documento.

## 6. Tareas

- [x] **T1** — S1: tokenizar colores del botón del timbre (claro y oscuro). Commit: `39bd69b`
- [x] **T2** — S2: preferencia de silencio única con sincronización entre pestañas + Vitest. Commit: `88bda09`
- [x] **T3** — S3: hover legible de «Activar avisos» en tema oscuro. Commit: `a85d8da`
- [x] **T4** — Gate completo y evidencia. Commit: —

## 7. Evidencia

### T1 (S1) — commit `39bd69b`
- `notification-sound-toggle.blade.php`: `text-ink-muted`, `hover:bg-line-soft`, `hover:text-ink`, `focus-visible:ring-brand` y variantes oscuras con blanco en opacidad (`dark:text-white/70`, `dark:hover:bg-white/10`, `dark:hover:text-white`, `dark:focus-visible:ring-white/40`), convención del panel porque `docs/design.md` §2.5 dice que los tokens de superficie no tienen variante oscura.
- RED: 3 fallos — no existe `text-ink-muted`, regex de paletas crudas (`gray-*`/`primary-*`) coincide, y faltan contrapartes oscuras. GREEN: `NotificationSoundToggleTest` + `PushToggleHoverTest` 9/9 (33 aserciones); `NotificationControllerTest` + `OfficeThemeTest` 17/17.

### T3 (S3) — commit `a85d8da`
- `push-toggle.blade.php`: la rama de reposo de `x-bind:class` suma `dark:hover:bg-white/20 dark:hover:text-white`; la rama «Avisos activos» queda intacta (ya legible).
- RED: no había `dark:hover:bg-*` en la rama de reposo. GREEN: `PushToggleHoverTest` 5/5, con PRESERVE de los tres rótulos y del ocultamiento sin VAPID.
- Contraste fino del hover (`white/20`) no medido con herramienta automática; verificación visual pendiente en dispositivo real.

### T2 (S2) — commit `88bda09`
- `resources/js/lib/bellSound.ts`: dueño único de la clave `erp_notif_sound_muted`; `subscribeNotificationSoundMuted(cb)` con listener `storage` (alta perezosa al primer suscriptor y baja al último), aviso local en `setNotificationSoundMuted` y aislamiento de suscriptores que lanzan. Tests: `tests/js/lib/bell-sound.test.ts` 5/5 (RED: `subscribeNotificationSoundMuted is not a function`).
- `resources/js/filament/notification-sound-prefs.ts` (nuevo): entry de Vite que importa `bellSound.ts` y publica el puente `window.erpNotificationSoundPrefs = { muted(), set(muted), subscribe(cb) }`; instalación idempotente y `CustomEvent('erp-notification-sound-prefs-ready')`. `vite.config.js` suma ese entry al `input` de `laravel({...})`; `resources/js/app.ts` (PWA) intacto. Tests: `tests/js/filament/notification-sound-prefs.test.ts` 4/4.
- `notification-sound-toggle.blade.php`: `@vite(['resources/js/filament/notification-sound-prefs.ts'])`, `attachPrefs()`/`destroy()` con handshake por evento (cubre ambos órdenes de arranque Alpine/módulo diferido), `toggleMute()` delega en `prefs.set(...)`; ya no hay `localStorage.getItem/setItem` en el Blade. `NotificationSoundToggleTest` 7/7 (27 aserciones), con el PRESERVE del hook único de Livewire, `checkUnreadIncrease`, `playBell` y `x-cloak`.
- `pnpm build` emite `notification-sound-prefs-*.js` (0,27 kB) + chunk `bellSound-*.js` (1,27 kB); `pnpm test` 17 archivos / 144 tests.
- Riesgos anotados: `public/build` es gitignored, así que el entorno debe compilar antes de Pest (misma dependencia que ya tenía `theme.css`); si el entry no carga, el timbre no persiste ni alterna (se eligió fallar visible en lugar de duplicar la preferencia); el handshake no se probó en navegador real (verificación manual con dos pestañas pendiente).

- `bellSound.ts`: dueño único de la lectura/escritura/suscripción, con `subscribeNotificationSoundMuted(cb)` y listener `storage` (alta perezosa del listener al primer suscriptor); RED Vitest: `subscribeNotificationSoundMuted is not a function`; GREEN `tests/js/lib/bell-sound.test.ts` 5/5.
- El consumo desde el Blade quedó bloqueado por superficie: el panel Filament no carga entries JS de Vite (solo `theme-*.css`), así que no puede importar `bellSound.ts`. El padre autorizó la opción B: un entry `resources/js/filament/notification-sound-prefs.ts` en `vite.config.js` que expone `window.erpNotificationSoundPrefs` para Alpine y el Blade lo carga con `@vite(...)`.


### T4 — Gate completo sobre `88bda09`
| Comando | Veredicto | Números |
|---|---|---|
| `sail pnpm build` | verde | entry `notification-sound-prefs` emitido; built in 781 ms |
| `sail artisan test` | verde | **849 tests, 849 pasados, 0 fallidos**, 5.426 aserciones |
| `sail pint --test` | verde | passed |
| `sail composer types:check` | verde | Larastan 0 errores |
| `sail pnpm test` | verde | 17 archivos, **144/144** |

- Nota de entrega: rama `fix/notification-sound-toggle` apilada sobre `fix/inventory-expiry-day`; slice revisable `fix/inventory-expiry-day..fix/notification-sound-toggle` (4 commits).

## 8. Log

- **L1 — Pedido del humano:** «si, arreglemos eso B3 y B6 adicionalemente note que el boton de activar sonido el hover queda en letra blanca y no se ve» (con imagen del botón «Activar avisos» en tema oscuro).
- **L2 — Lectura del pedido:** el botón con el hover ilegible es «Activar avisos» (push) en la barra superior de la Oficina, no el del timbre (que es el ícono de parlante).
- **L3 — Cierre del tramo:** S1, S2 y S3 implementados con RED/GREEN observados; gate completo en verde sobre `88bda09`. Queda verificación manual con dos pestañas en navegador real (handshake Alpine/módulo diferido y sincronización `storage`).
