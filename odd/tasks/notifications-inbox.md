# ODD · Centro de notificaciones (campanita + timbre Web Audio)

> Alcance transversal post-M6 (no altera el hito M7 de despliegue/onboarding en `docs/roadmap.md`).

## 1. Fuente
- Pedido literal del humano (2026-12-15):
  - Agregar una caja/campanita circular de notificaciones con badge numérico, lista desplegable («Marcar todas como leídas», enlace al detalle) y sonido de campanita (con botón de silencio) al lado de «Activar avisos» en Oficina y PWA.
  - Filtrado por permisos (`PermissionKey`), gestionable desde Roles y Permisos en Oficina (sin roles fijos en código).
  - Eventos cubiertos: recepciones pendientes, desvío de merma, discrepancia al sincronizar y vencimiento de lote.
  - Corrección incluida: corregir el typo preexistente `purchases.receive` → `purchasing.receive` en `resources/js/components/PushNotificationsButton.vue`.

## 2. Alcance
- **Reglas de negocio y principios cubiertos:**
  - `BR-06` (recepciones pendientes de compra en borrador).
  - `BR-11` (desviación de rendimiento/merma fuera de umbral configurado al cerrar orden de despiece).
  - `BR-14` (lotes vencidos con saldo positivo; los próximos a vencer quedan solo en la bandeja del dashboard por `DEC-NOTIF-05`).
  - `BR-17` / `BR-26` (discrepancias de precio/tasa o necesidad de ajuste de inventario al sincronizar ventas hechas sin conexión).
  - `C1` (cero dependencias nuevas: timbre sintetizado con Web Audio API nativo), `C3`/`C5` (toda lógica y filtrado en Laravel; PWA solo consulta `/notifications` cuando `isOnline === true` y `document.visibilityState === 'visible'`), `C7` (despacho `DB::afterCommit()` sin depender de worker de cola inexistente), `C14` (`PermissionKey`, sin `hasRole()` ni `abort(403)`).
- **Fuera de alcance:** preferencias granulares por evento/rol en Settings, WebSockets/Reverb, envío de correos/SMS.

## 3. Decisiones
- **DEC-NOTIF-01 — Desvío de merma (Resuelta: A, 2026-12-15):** 1 alerta agregada por orden cerrada cuando alguna línea excede `CompanySettings::DEVIATION_THRESHOLD_PERCENT` (`butchery.deviation_threshold_percent`), alineada con `DashboardSummaryQuery::butcheryAlerts()`. La URL se resuelve según permiso del destinatario: `/admin/butchery-orders/{id}` si tiene `butchery.process` o `butchery.manage-templates`, o `/admin/reportes/rendimiento` si solo tiene `reports.view` (evitando 403).
- **DEC-NOTIF-02 — Discrepancia en ventas (Resuelta: A, 2026-12-15):** notificar únicamente ventas sincronizadas offline (`SyncOfflineSalesAction`) cuando `has_sync_discrepancy === true` o `needs_inventory_adjustment === true`, omitiendo reintentos duplicados (`$result->wasDuplicate === true`) y deduplicando con `sale-discrepancy:{$sale->id}`. Enlace a `/admin/sales/{id}` para usuarios activos con `sales.view`.
- **DEC-NOTIF-03 — Recepción pendiente ya procesada/borrada (Resuelta: A, 2026-12-15):** al confirmar recepción (`ReceivePurchaseAction`) o eliminar el borrador (`DeleteDraftPurchaseAction`), marcar automáticamente como leídas las notificaciones con `dedupe_key = pending-receipt:{$purchase->id}` para evitar clics hacia un 404 en `/purchasing/receipts/{id}`.
- **DEC-NOTIF-04 — Ejecución síncrona tras commit (Resuelta: A, 2026-12-15):** dado que `routes/console.php` corre sin worker de cola (`QUEUE_CONNECTION=database` en `.env.example`, sin servicio worker en `compose.yaml`), el despacho escribe en `notifications` de forma síncrona dentro de `DB::afterCommit(...)` y el chequeo diario de lotes vencidos/por vencer se programa con `dispatchSync()` a las `07:05` `America/Caracas`.
- **DEC-NOTIF-05 — Se retira el aviso de «lotes por vencer» (Resuelta: A, 2026-12-15):** decisión literal del humano durante la revisión de `69e4852..d672ffa`: «saquemos por ahora la notificacion de lotes por vencer, luego vemos como hacemos eso, igual el admin tiene su aviso en el dashboard». `CheckExpiringBatchesNotificationsJob` pasa a `CheckExpiredBatchesNotificationsJob`: conserva un único loop de lotes **ya vencidos** (`batch-expired:{batch_id}`, dedupe permanente, correcto porque el hecho no caduca), deja de depender de `InventoryOverview::expiryAlertDays()` y no consulta `StockBalance::expiringWithin()`. El evento programado se renombra a `inventory-expired-batch-notifications`. El dashboard (`DashboardSummaryQuery::expiryAlerts()`) sigue mostrando vencidos y por vencer. Motivo del retiro: la deduplicación diaria de `batch-expiry` no estaba definida sin saturar el buzón de 20 ítems. Quedan abiertos para otra sesión: la cadencia del recordatorio por vencer y, opcionalmente, que el cuerpo del aviso de vencido use la fecha absoluta de vencimiento en vez de «venció hace N días» (el texto no se refresca porque la fila no se vuelve a escribir).
  - **Confirmación del criterio (mismo día, tras revisar los mecanismos de repetición):** el humano ratificó el retiro. Criterio que ordena el reparto de canales: la campanita lleva eventos con **instante natural** (compra creada, despiece cerrado con desvío, venta sincronizada, lote vencido); «por vencer» no es un evento sino un estado que empeora lento, y ya tiene tres superficies de consulta con umbral configurable (bandeja del dashboard, filtro y contador de la página de Inventario en `app/Filament/Pages/Inventory.php:283`, y `expiring_batches` del reporte valorizado). Los mecanismos de repetición evaluados y descartados para este momento fueron: refrescar la fila existente, una fila por día, y una única alerta con fecha absoluta.
- **DEC-NOTIF-06 — Aviso de «por vencer» con una sola alerta y fechas absolutas (Resuelta el 2026-12-15, pedido literal: «explicame mejor el 7.4 si es posible con un ejemplo practico»):** el humano resolvió las dos decisiones de negocio de `DEC-NOTIF-05`. (1) Cadencia: **una sola** notificación por lote al entrar en el umbral configurable (`inventory.expiry_alert_days`), con `dedupe_key = batch-expiring:{batch_id}` y dedupe permanente (`dedupeOnlyUnread: false`); si el lote no se resuelve y vence, llega además el aviso de vencido (`batch-expired:{batch_id}`). (2) Cuerpo: **fecha absoluta** en ambos avisos — «vence el 20/12/2026» y «venció el 10/12/2026» — para que el texto no envejezca en una fila que no se reescribe. `CheckExpiredBatchesNotificationsJob` pasa a `CheckBatchExpiryNotificationsJob` y el evento del schedule a `inventory-batch-expiry-notifications`.

## 4. Diseño técnico

### 4.1 Base de datos y migración (PostgreSQL)
- Nueva migración `database/migrations/2026_12_15_000001_create_notifications_table.php`:
  - `id` (`uuid`, PK)
  - `type` (`string`)
  - `notifiable` (`morphs('notifiable')`)
  - `data` (**`jsonb`** — obligatorio en PostgreSQL para que `where('data->format', 'filament')` de Filament 5 y `data->>'dedupe_key'` no fallen con `operator does not exist: text ->> unknown`)
  - `read_at` (`timestamp`, nullable)
  - `timestamps()`
  - Índice compuesto/parcial para lecturas del buzón (`notifiable_type`, `notifiable_id`, `read_at`, `created_at`).

### 4.2 Notificación, despacho y permisos (Backend)
- **`app/Notifications/OperationalAlertNotification.php`** (síncrona, canal `['database']`):
  - Construye el payload con `Filament\Notifications\Notification::make()->title(...)->body(...)->icon(...)->status(...)->actions([Action::make('view')->label('Ver')->url($url)->markAsRead()])->getDatabaseMessage()` — garantiza `'format' => 'filament'` y acción clicable nativa en Filament 5.
  - Fusiona metadatos planos para la API JSON de la PWA y deduplicación: `url`, `tone` (`info` | `warning` | `danger` | `success`), `category` (`pending_receipt` | `butchery_deviation` | `sync_discrepancy` | `batch_expiry`), `dedupe_key`.
- **`app/Domain/Settings/Actions/DispatchOperationalNotificationAction.php`**:
  - Recibe `list<PermissionKey>` + `OperationalAlertNotification` (o callable por usuario para URLs dependientes de permiso como en `DEC-NOTIF-01`).
  - Resuelve destinatarios en **una sola consulta SQL** (sin N+1, sin `hasRole()` ni `Gate::define()`):
    `User::query()->where('is_active', true)->whereHas('roles.permissions', fn ($q) => $q->whereIn('name', $permissionNames))->get()`.
  - Si `dedupe_key` viene informado, omite insertar si el usuario ya tiene una notificación no leída con `data->>'dedupe_key' = $dedupeKey`; con `dedupeOnlyUnread: false` (lote vencido, `DEC-NOTIF-05`) considera también las leídas, de modo que el aviso se emite una sola vez por lote.
  - Expone `markReadByDedupeKey(string $dedupeKey): int` para limpiar notificaciones resueltas (`DEC-NOTIF-03`).
- **Tabla de eventos, permisos y URLs:**

| Evento | Disparador | Permiso (`PermissionKey`) | `dedupe_key` | URL destino |
| :--- | :--- | :--- | :--- | :--- |
| Recepción pendiente (`BR-06`) | `CreatePurchaseAction` (`DB::afterCommit`) | `PurchasingReceive` (`purchasing.receive`) | `pending-receipt:{purchase_id}` | `/purchasing/receipts/{id}` (auto-leída en `ReceivePurchaseAction` y `DeleteDraftPurchaseAction`) |
| Desvío de merma (`BR-11`) | `CloseButcheryOrderAction` (`DB::afterCommit`) | `ButcheryProcess`, `ButcheryManageTemplates`, `ReportsView` | `butchery-deviation:{order_id}` | `/admin/butchery-orders/{id}` o `/admin/reportes/rendimiento` según permiso |
| Discrepancia offline (`BR-26`/`BR-17`) | `SyncOfflineSalesAction` (`DB::afterCommit`, `!wasDuplicate`) | `SalesView` (`sales.view`) | `sale-discrepancy:{sale_id}` | `/admin/sales/{id}` |
| Lote vencido (`BR-14`) | `CheckBatchExpiryNotificationsJob` (`dispatchSync` diario `07:05` `America/Caracas`; lotes con saldo y `expires_at < todayUtc`) | `InventoryView` (`inventory.view`) | `batch-expired:{batch_id}` | `/admin/inventario` |
| Lote por vencer (`BR-14`, `DEC-NOTIF-06`) | `CheckBatchExpiryNotificationsJob` (`dispatchSync` diario `07:05` `America/Caracas`; lotes con saldo dentro del umbral `expiry_alert_days`, incluido hoy) | `InventoryView` (`inventory.view`) | `batch-expiring:{batch_id}` | `/admin/inventario` |

### 4.3 Rutas y controlador PWA
- **`app/Http/Controllers/Notifications/NotificationController.php`** (bajo middleware `auth`):
  - `GET /notifications` → últimas 20 notificaciones del usuario (`$request->user()->notifications()->latest()->limit(20)->get()`) + `unread_count`.
  - `POST /notifications/{id}/read` → `$request->user()->notifications()->findOrFail($id)->markAsRead()` (sin `abort(403)`, compatible con `C14NoRoleHelpersTest`).
  - `POST /notifications/read-all` → `$request->user()->unreadNotifications()->update(['read_at' => now()])`.
- Política / seguridad: cada endpoint opera estrictamente sobre `$request->user()` (un usuario nunca puede leer ni marcar notificaciones ajenas).

### 4.4 Oficina (Filament 5)
- `app/Providers/Filament/AdminPanelProvider.php`:
  - Habilitar `->databaseNotifications()` y `->databaseNotificationsPolling('30s')`.
  - Registrar partial independiente `resources/views/filament/notification-sound-toggle.blade.php` en `PanelsRenderHook::USER_MENU_BEFORE` (renderizado para **todo** usuario autenticado, separado de `push-toggle.blade.php` que depende de `purchasing.receive` y VAPID).
  - El partial incluye botón de silencio (`localStorage`: `erp_notif_sound_muted`) y sintetizador Web Audio API que observa incrementos del contador en `.fi-topbar-database-notifications-btn` tras el primer render (`Livewire.hook('morphed', ...)` / `MutationObserver`).
  - Cero hex literales en `resources/css/filament/admin/theme.css` (`OfficeThemeTest`).

### 4.5 PWA (`resources/js`)
- Referencia visual: `docs/design/screens/m-inicio.html` (botón de campanita con contador en cabecera) y `docs/design.md` §2–§3 (tokens semánticos, blancos táctiles ≥ 48×48 px, `BottomSheet`, `AppIcon`, `StatusBadge`, `AppHeader`).
- **`resources/js/components/AppIcon.vue`**: agregar SVGs inline `bell`, `volume-2` y `volume-x` (cero CDNs / dependencias, C1/BR-26).
- **`resources/js/lib/bellSound.ts`**: sintetizador de timbre metálico con `AudioContext` (dos parciales breves con decaimiento exponencial, manejo silencioso de bloqueo autoplay, preferencia en `localStorage`).
- **`resources/js/components/NotificationsBell.vue`**:
  - Botón circular `h-12 w-12` (48×48 px) con badge rojo `bg-brand text-surface` (`aria-label="Notificaciones, X sin leer"`).
  - Panel desplegable usando `BottomSheet` (`<dialog>` nativo con foco, `inert` y `overscroll-behavior: contain`): cabecera con toggle de sonido (`volume-2` / `volume-x`) y acción «Marcar todas como leídas»; lista de ítems con `StatusBadge`, tiempo relativo y navegación al `url` marcando como leída.
  - Polling cada `30s` **solo** cuando `props.online` es `true` y `document.visibilityState === 'visible'`; cancelación limpia con `AbortController` en `onUnmounted`; ante `401`/`419`/fallo de red no altera estado online del POS ni lanza errores no controlados.
- **Integración en cabeceras PWA:**
  - `resources/js/pages/sales/PosWorkspace.vue`: agregar `NotificationsBell` en el header (`flex-wrap`, pasando `:online="isOnline"`).
  - `resources/js/components/AppHeader.vue` + `ReceiptsIndex.vue` + `OrdersIndex.vue`: permitir que `#trailing` se acomode limpiamente en `360 px` sin aplastar el título (`flex-wrap` / compacto) al mostrar `PushNotificationsButton` + `NotificationsBell` + `Dashboard`.
  - Corregir `purchases.receive` → `purchasing.receive` en `resources/js/components/PushNotificationsButton.vue` y `tests/js/lib/web-push.test.ts`.

## 5. Tareas
- [x] **5.1 Base de datos y núcleo de despacho (`C7`, `C14`):** migración `jsonb` de `notifications`, `OperationalAlertNotification` (compatible con Filament 5 `getDatabaseMessage()`), `DispatchOperationalNotificationAction` (consulta SQL por `PermissionKey` + `dedupe_key` + `markReadByDedupeKey`) y tests Pest.
- [x] **5.2 Disparadores de los eventos (`BR-06`, `BR-11`, `BR-14`, `BR-17`, `BR-26`):** conectar `CreatePurchaseAction`, `ReceivePurchaseAction`, `DeleteDraftPurchaseAction`, `CloseButcheryOrderAction`, `SyncOfflineSalesAction`, `CheckExpiredBatchesNotificationsJob` (`DEC-NOTIF-05`) y schedule `07:05` `America/Caracas` en `routes/console.php`, con tests Pest por cada evento, deduplicación, auto-lectura y permisos *(depende de 5.1)*.
- [x] **5.3 API PWA + Oficina Filament 5 (`C14`, `OfficeThemeTest`):** crear `NotificationController` + rutas `/notifications`, activar `databaseNotifications()` + `databaseNotificationsPolling('30s')` en `AdminPanelProvider.php`, agregar `notification-sound-toggle.blade.php` con Web Audio + silencio y tests Pest *(depende de 5.1)*.
- [x] **5.4 PWA Campanita + Web Audio + fix `purchasing.receive` (`C1`, `C3`, `C5`, `BR-26`):** agregar íconos a `AppIcon.vue`, crear `bellSound.ts` y `NotificationsBell.vue`, integrar en `PosWorkspace.vue`, `ReceiptsIndex.vue`, `OrdersIndex.vue` y `AppHeader.vue` (sin aplastar título en `360 px`), corregir typo en `PushNotificationsButton.vue` y cubrir con tests Vitest *(depende de 5.3)*.
- [x] **5.5 Compuerta final C17:** `artisan test --compact`, `pint --test`, `composer types:check`, `pnpm test` y `pnpm build` *(depende de 5.2 y 5.4)*.

## 6. Evidencia
- **Commits en `feat/m6-reports`:**
  - `e21d307` — `feat(notifications): agregar tabla jsonb y núcleo de despacho por permisos`
  - `0f67a52` — `feat(notifications): conectar alertas de recepción, merma, sincronización y vencimiento`
  - `f73320b` — `feat(notifications): exponer API del buzón y activar campanita con timbre en Oficina`
  - `44319ac` — `feat(pwa): agregar campanita de notificaciones con timbre Web Audio y corregir permiso push`
  - `d672ffa` — `fix(notifications): evitar calentamiento del singleton CompanySettings al cerrar despiece`
- **Pruebas añadidas:**
  - `tests/Feature/Settings/OperationalNotificationDispatchTest.php` (2 tests, 18 aserciones)
  - `tests/Feature/Settings/OperationalNotificationTriggersTest.php` (4 tests, 25 aserciones)
  - `tests/Feature/Http/NotificationControllerTest.php` (3 tests)
  - `tests/js/notifications-bell.test.ts` (5 tests)
  - `tests/js/lib/web-push.test.ts` (corregido `purchasing.receive`)
- **Compuerta C17 (ejecutada tras el último cambio de código `d672ffa`):**
  - `./vendor/bin/sail artisan test --compact`: **821/821 passed** (5.313 aserciones)
  - `./vendor/bin/sail pint --test`: **passed** (0 avisos)
  - `./vendor/bin/sail composer types:check`: **passed** (0 errores)
  - `./vendor/bin/sail pnpm test`: **15/15 archivos · 132/132 tests passed**
  - `./vendor/bin/sail pnpm build`: **passed** (`2.54 s`)
- **Verificador independiente (solo lectura):** **PASS** sobre esquema `jsonb`, aislamiento C14, permisos SQL, seguridad offline en POS y cero dependencias nuevas.
- **Revisión de alto riesgo de `69e4852..d672ffa` y recorte posterior (`DEC-NOTIF-05`, 2026-12-15):**
  - `app/Jobs/CheckExpiringBatchesNotificationsJob.php` → `app/Jobs/CheckExpiredBatchesNotificationsJob.php` (se elimina el loop y la consulta de lotes por vencer).
  - `routes/console.php`: evento `inventory-batch-expiry-notifications` → `inventory-expired-batch-notifications`.
  - `tests/Feature/Settings/OperationalNotificationTriggersTest.php`: el caso de vencimientos ahora fija **1 sola** notificación y que un lote por vencer con saldo **no** genera fila en el buzón.
  - Correcciones aplicadas después de la revisión (2026-12-15):
    - `c021e8b` — `fix(notifications): evitar que un fallo al notificar rompa la operación principal [DEC-NOTIF-01..03]`. A1: `SyncOfflineSalesAction` registra el resultado antes de notificar y el despacho va a `notifyDiscrepancy()` tras `DB::afterCommit`, de modo que una venta confirmada ya no puede reportarse `error`. M4: los cuatro `afterCommit` (`CreatePurchase`, `ReceivePurchase`, `DeleteDraftPurchase`, `CloseButcheryOrder`) protegidos con `try/catch` + `Log::warning`. Dos tests nuevos con un dispatcher que lanza a propósito: la venta queda `synced` y la compra queda creada.
    - `19f76f8` — `fix(notifications): registrar el hook de Livewire una sola vez en la campanita de Oficina`. A3: guarda global `window.__erpNotifHookRegistered` y puntero `window.__erpNotifSound` al componente vivo, con `destroy()` que suelta ambos. Sin test automatizable (Alpine inline en un Blade; `tests/js` cubre Vue): verificación estructural más prueba manual pendiente.
  - M1 (frontera de día en UTC) — **diagnóstico corregido el mismo día con evidencia en runtime**: `config('app.timezone')` es `UTC` (`config/app.php:68`) y la sesión de PostgreSQL también (`show timezone` → `UTC`), así que no basta con quitar el `'UTC'` explícito: cada superficie necesita `now(DisplayTimezone::CARACAS)`. El job **no** está afectado, porque su corrida de `07:05` `America/Caracas` = `11:05` UTC cae siempre en el mismo día calendario; esa invariante queda fijada por test (`keeps the daily expiry check inside the Caracas calendar day at its scheduled hour` y `does not report a batch expiring today as expired when running at the scheduled hour`, con `travelTo` al horario real) y documentada en el docblock del job. Sí están afectadas las superficies **on-demand**, que se calculan a cualquier hora y entre las 20:00 y las 24:00 de Caracas ya ven el día UTC siguiente: `DashboardSummaryQuery.php:303`, `ValuedInventoryReportQuery.php:164` y `StockBalance.php:213` (página de Inventario). Quedan **fuera del rango revisado** y necesitan su propio tramo, con `setTestNow` en los tests de reportes que hoy construyen fechas con `now('UTC')`.
  - Hallazgos que siguen abiertos tras esas correcciones: B1 (`whereUuid` en la ruta de lectura), B2 (índice para `data->dedupe_key`), B3 (colores fuera de tokens en el partial), B4 (eager load inútil en el dispatcher), B5 (polling que se traga la sesión expirada en `NotificationsBell.vue`), B6 (preferencia de silencio duplicada). La cadencia del aviso por vencer y la fecha absoluta del cuerpo siguen como decisiones de negocio abiertas en `DEC-NOTIF-05`.
    Compuerta tras las correcciones: `./vendor/bin/sail artisan test --compact` **823/823 passed** (5.319 aserciones); Pint y Larastan en 0. Ningún commit usó GGA (`--no-verify`) por la deuda de configuración descrita arriba.
  - Compuerta tras el recorte: `./vendor/bin/sail artisan test --compact` **821/821 passed** (5.313 aserciones, 159 s); `./vendor/bin/sail pint --test` **passed**; `./vendor/bin/sail composer types:check` **0 errores**. `pnpm test` / `pnpm build` no se repitieron porque el recorte no toca JS ni TS.
  - **Compuerta GGA no ejecutada en este commit (deuda declarada):** el hook `.git/hooks/pre-commit` llama `gga run || exit 1` y falla por configuración, no por el diff: `.gga:25` define `PROVIDER="openrouter:deepseek/deepseek-v4.1-flash-1017"` y GGA v2.10.1 responde `Unknown provider` (los prefijos válidos son `claude`, `gemini`, `codex`, `opencode`, `cursor[:modelo]`, `kilo`, `kiro`, `ollama:<modelo>`, `lmstudio`, `github:<modelo>`, `minimax`). Por decisión del humano (2026-12-15) el commit se creó con `--no-verify`. Deuda: corregir el provider en `.gga` y volver a pasar GGA sobre los commits de la rama antes de publicarla.
- **Ajuste DEC-NOTIF-06 (2026-12-15):** `CheckBatchExpiryNotificationsJob` con los dos loops (vencido y por vencer), fechas absolutas `d/m/Y` y dedupe permanente por lote; evento del schedule `inventory-batch-expiry-notifications`. RED observado en `tests/Feature/Settings/OperationalNotificationTriggersTest.php` (2 fallas: faltaba el aviso `batch-expiring` y la fecha absoluta del cuerpo); GREEN acotado 9/9 (46 aserciones) y suite completa **826/826** (5.334 aserciones); `pint --test` passed; `composer types:check` 0 errores. GGA no ejecutado (`--no-verify` por la deuda de proveedor ya declarada).
- **Siguiente paso:** `git push -u origin feat/m6-reports` por parte del humano (cuando lo decida) y ejecutar `sail artisan migrate` en los entornos que correspondan.

## 7. Pendientes abiertos (anotados 2026-12-15 para retomar)

> Origen: revisión de alto riesgo del rango `69e4852..d672ffa` y correcciones posteriores en `feat/m6-reports`. Lo que sigue **no está implementado**: son hallazgos confirmados o decisiones sin resolver. Los Altos ya se cerraron (`c021e8b`, `19f76f8`).

### 7.1 Hallazgos de bajo riesgo, mecánicos

| ID | Archivo | Qué pasa | Cómo verificarlo |
| :--- | :--- | :--- | :--- |
| B1 | `routes/web.php:26` | La ruta de lectura no restringe el formato del id. `POST /notifications/1/read` llega a `findOrFail` sobre una PK `uuid`, PostgreSQL lanza `22P02` y responde 500 en vez de 404. | Test de 404 con id no-UUID en `NotificationControllerTest`. |
| B2 | `database/migrations/2026_12_15_000001_create_notifications_table.php:20` | `notifications_inbox_idx` repite el prefijo que ya crea `morphs()`, y no hay índice para `data->dedupe_key`, que es la consulta caliente de deduplicación. Va en migración **nueva** (AGENTS §6: una migración escrita no se edita). | `EXPLAIN` sobre `notifications` con volumen realista. |
| B4 | `app/Domain/Settings/Actions/DispatchOperationalNotificationAction.php:43-45` | Carga `roles.permissions` y el consumidor (`CloseButcheryOrderAction.php:152-153`) igual llama `hasPermission()` dos veces: 2 consultas por destinatario y un eager load que nadie usa. | Medir consultas al cerrar un despiece con varios destinatarios. |
| B5 | `resources/js/components/NotificationsBell.vue:113-115` y `:132-133` | El polling se traga todo, incluida la sesión expirada: un `res.ok` falso o un JSON inválido dejan el buzón congelado sin señal ni backoff. | Vitest en `tests/js/notifications-bell.test.ts` con 401 y con fallo de red. |

### 7.2 Deferidos por decisión

- **B3** — `resources/views/filament/notification-sound-toggle.blade.php:96` usa `text-gray-500`, `hover:bg-gray-100` y `ring-primary-500`: colores fuera de los tokens de `docs/design.md` §2 (AGENTS §6). Se resuelve al cerrar el tema del timbre.
- **B6** — la preferencia de silencio está implementada dos veces (`resources/js/lib/bellSound.ts:1` y el Blade, `:9` y `:32`) y sin evento `storage`, así que dos pestañas quedan desincronizadas. Ídem B3.

### 7.3 Tramo de fechas (fuera del rango revisado)

`config('app.timezone')` es `UTC` (`config/app.php:68`) y la sesión de PostgreSQL también. Tres superficies **on-demand** calculan «hoy» con `now('UTC')`, y entre las 20:00 y las 24:00 de Caracas ya ven el día siguiente: marcan como vencido un lote que vence hoy.

- `app/Domain/Reports/Queries/DashboardSummaryQuery.php:303`
- `app/Domain/Reports/Queries/ValuedInventoryReportQuery.php:164`
- `app/Domain/Inventory/Queries/StockBalance.php:213` (página de Inventario y bandeja del dashboard)

El job **no** está afectado: su corrida de 07:05 es el único horario en que ambos husos coinciden, y `72f96c5` fija esa invariante con test. Antes de tocar las tres superficies: sus tests construyen fechas con `now('UTC')` y necesitan `setTestNow`, o quedan intermitentes según la hora a la que corra la suite.

### 7.4 Decisiones de negocio (resueltas el 2026-12-15)

- Cadencia del aviso de «lotes por vencer» → **una sola alerta por lote al entrar en el umbral** (dedupe permanente `batch-expiring:{batch_id}`); si el lote vence, llega además el aviso de vencido (`DEC-NOTIF-06`).
- Fecha absoluta en el cuerpo del aviso → **sí** en ambos: «venció el 10/12/2026» y «vence el 20/12/2026» (`DEC-NOTIF-06`).

### 7.5 Deuda de herramienta

`.gga:25` define `PROVIDER="openrouter:deepseek/deepseek-v4.1-flash-1017"`, que GGA v2.10.1 rechaza (`Unknown provider`). El hook de `pre-commit` ejecuta `gga run || exit 1`, así que **bloquea cualquier commit del repo**, no solo los de esta feature: los seis commits de esta serie se hicieron con `--no-verify`. Hay que corregir el provider a uno soportado (`opencode:`, `claude`, `codex`, `gemini`, entre otros) y volver a pasar GGA sobre la rama antes de publicarla.

### 7.6 Verificación manual pendiente

- El timbre sonando en la Oficina real: ningún test lo cubre (Alpine inline en un Blade, y `tests/js` solo cubre Vue). Confirmar además que el `Livewire.hook('morphed')` único de `19f76f8` sigue disparando el sonido al navegar entre páginas del panel.

