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
  - `BR-14` (lotes próximos a vencer y vencidos con saldo positivo).
  - `BR-17` / `BR-26` (discrepancias de precio/tasa o necesidad de ajuste de inventario al sincronizar ventas hechas sin conexión).
  - `C1` (cero dependencias nuevas: timbre sintetizado con Web Audio API nativo), `C3`/`C5` (toda lógica y filtrado en Laravel; PWA solo consulta `/notifications` cuando `isOnline === true` y `document.visibilityState === 'visible'`), `C7` (despacho `DB::afterCommit()` sin depender de worker de cola inexistente), `C14` (`PermissionKey`, sin `hasRole()` ni `abort(403)`).
- **Fuera de alcance:** preferencias granulares por evento/rol en Settings, WebSockets/Reverb, envío de correos/SMS.

## 3. Decisiones
- **DEC-NOTIF-01 — Desvío de merma (Resuelta: A, 2026-12-15):** 1 alerta agregada por orden cerrada cuando alguna línea excede `CompanySettings::DEVIATION_THRESHOLD_PERCENT` (`butchery.deviation_threshold_percent`), alineada con `DashboardSummaryQuery::butcheryAlerts()`. La URL se resuelve según permiso del destinatario: `/admin/butchery-orders/{id}` si tiene `butchery.process` o `butchery.manage-templates`, o `/admin/reportes/rendimiento` si solo tiene `reports.view` (evitando 403).
- **DEC-NOTIF-02 — Discrepancia en ventas (Resuelta: A, 2026-12-15):** notificar únicamente ventas sincronizadas offline (`SyncOfflineSalesAction`) cuando `has_sync_discrepancy === true` o `needs_inventory_adjustment === true`, omitiendo reintentos duplicados (`$result->wasDuplicate === true`) y deduplicando con `sale-discrepancy:{$sale->id}`. Enlace a `/admin/sales/{id}` para usuarios activos con `sales.view`.
- **DEC-NOTIF-03 — Recepción pendiente ya procesada/borrada (Resuelta: A, 2026-12-15):** al confirmar recepción (`ReceivePurchaseAction`) o eliminar el borrador (`DeleteDraftPurchaseAction`), marcar automáticamente como leídas las notificaciones con `dedupe_key = pending-receipt:{$purchase->id}` para evitar clics hacia un 404 en `/purchasing/receipts/{id}`.
- **DEC-NOTIF-04 — Ejecución síncrona tras commit (Resuelta: A, 2026-12-15):** dado que `routes/console.php` corre sin worker de cola (`QUEUE_CONNECTION=database` en `.env.example`, sin servicio worker en `compose.yaml`), el despacho escribe en `notifications` de forma síncrona dentro de `DB::afterCommit(...)` y el chequeo diario de lotes vencidos/por vencer se programa con `dispatchSync()` a las `07:05` `America/Caracas`.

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
  - Si `dedupe_key` viene informado, omite insertar si el usuario ya tiene una notificación no leída (o existente del mismo día/estado en `batch_expiry`) con `data->>'dedupe_key' = $dedupeKey`.
  - Expone `markReadByDedupeKey(string $dedupeKey): int` para limpiar notificaciones resueltas (`DEC-NOTIF-03`).
- **Tabla de eventos, permisos y URLs:**

| Evento | Disparador | Permiso (`PermissionKey`) | `dedupe_key` | URL destino |
| :--- | :--- | :--- | :--- | :--- |
| Recepción pendiente (`BR-06`) | `CreatePurchaseAction` (`DB::afterCommit`) | `PurchasingReceive` (`purchasing.receive`) | `pending-receipt:{purchase_id}` | `/purchasing/receipts/{id}` (auto-leída en `ReceivePurchaseAction` y `DeleteDraftPurchaseAction`) |
| Desvío de merma (`BR-11`) | `CloseButcheryOrderAction` (`DB::afterCommit`) | `ButcheryProcess`, `ButcheryManageTemplates`, `ReportsView` | `butchery-deviation:{order_id}` | `/admin/butchery-orders/{id}` o `/admin/reportes/rendimiento` según permiso |
| Discrepancia offline (`BR-26`/`BR-17`) | `SyncOfflineSalesAction` (`DB::afterCommit`, `!wasDuplicate`) | `SalesView` (`sales.view`) | `sale-discrepancy:{sale_id}` | `/admin/sales/{id}` |
| Vencimiento de lote (`BR-14`) | `CheckExpiringBatchesNotificationsJob` (`dispatchSync` diario `07:05` `America/Caracas`, usa `InventoryOverview::expiryAlertDays()` + consulta combinada vencidos `< todayUtc` y `StockBalance::expiringWithin`) | `InventoryView` (`inventory.view`) | `batch-expired:{batch_id}` / `batch-expiring:{batch_id}` | `/admin/inventario` |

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
- [x] **5.2 Disparadores de los 4 eventos (`BR-06`, `BR-11`, `BR-14`, `BR-17`, `BR-26`):** conectar `CreatePurchaseAction`, `ReceivePurchaseAction`, `DeleteDraftPurchaseAction`, `CloseButcheryOrderAction`, `SyncOfflineSalesAction`, `CheckExpiringBatchesNotificationsJob` y schedule `07:05` `America/Caracas` en `routes/console.php`, con tests Pest por cada evento, deduplicación, auto-lectura y permisos *(depende de 5.1)*.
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
- **Siguiente paso:** `git push -u origin feat/m6-reports` por parte del humano (cuando lo decida) y ejecutar `sail artisan migrate` en los entornos que correspondan.
