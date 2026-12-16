# ODD · Hallazgos abiertos de notificaciones (§7) y husos horarios

Feature: `notifications-findings` · Rama: `fix/notifications-findings` (base `feat/m6-reports`)

## 1. Fuente

`odd/tasks/notifications-inbox.md` §7 «Pendientes abiertos (anotados 2026-12-15 para retomar)», derivado de la revisión de alto riesgo del rango `69e4852..d672ffa`. Pedido literal del humano en L1.

## 2. Alcance

| Referencia | Qué cubre |
|---|---|
| BR-14, BR-17, BR-26 | Alertas operativas: despacho, deduplicación y campanita de la Oficina y la PWA. |
| BR-06, BR-11 | Avisos de compras y despiece (consumidor de `hasPermission`). |
| §7.1 B1, B2, B4, B5 | Hallazgos mecánicos de bajo riesgo de la revisión. |
| §7.3 | Tramo de fechas: husos horarios en tres superficies on-demand. |

Fuera de alcance, con motivo:

- **B3 y B6 (§7.2):** deferidos por decisión; se resuelven al cerrar el tema del timbre.
- **§7.4:** ya implementado en `f56ba10` (`DEC-NOTIF-06`).
- **§7.5 (GGA):** decisión del humano; los commits de este tramo van con `--no-verify`.
- **§7.6:** verificación manual del timbre en dispositivo real, queda para el humano.

## 3. Decisiones

Sin decisiones pendientes. Decisiones de alcance tomadas en este tramo:

- **B4 entra en el tramo** aunque no se nombró en el pedido, por ser §7.1 «bajo riesgo, mecánico» y compartir el camino de despacho con B1/B2/B5.
- **§7.3 se corrige tomando la convención de fecha que ya usa el repo** (no se inventa un huso nuevo): la fuente es el job diario de vencimientos, único afectado hasta ahora y ya fijado por `72f96c5`.

## 4. Specs

- **S1 (§7.1 B1):** «La ruta de lectura no restringe el formato del id. `POST /notifications/1/read` llega a `findOrFail` sobre una PK `uuid`, PostgreSQL lanza `22P02` y responde 500 en vez de 404.» Verificación pedida: «Test de 404 con id no-UUID en `NotificationControllerTest`». Archivo citado: `routes/web.php:26`.
- **S2 (§7.1 B2):** «`notifications_inbox_idx` repite el prefijo que ya crea `morphs()`, y no hay índice para `data->dedupe_key`, que es la consulta caliente de deduplicación. Va en migración **nueva** (AGENTS §6: una migración escrita no se edita).» Verificación pedida: «`EXPLAIN` sobre `notifications` con volumen realista». Archivo citado: `database/migrations/2026_12_15_000001_create_notifications_table.php:20`.
- **S3 (§7.1 B4):** «Carga `roles.permissions` y el consumidor (`CloseButcheryOrderAction.php:152-153`) igual llama `hasPermission()` dos veces: 2 consultas por destinatario y un eager load que nadie usa.» Verificación pedida: «Medir consultas al cerrar un despiece con varios destinatarios». Archivo citado: `app/Domain/Settings/Actions/DispatchOperationalNotificationAction.php:43-45`.
- **S4 (§7.1 B5):** «El polling se traga todo, incluida la sesión expirada: un `res.ok` falso o un JSON inválido dejan el buzón congelado sin señal ni backoff.» Verificación pedida: «Vitest en `tests/js/notifications-bell.test.ts` con 401 y con fallo de red». Archivos citados: `resources/js/components/NotificationsBell.vue:113-115` y `:132-133`.
- **S5 (§7.3):** «`config('app.timezone')` es `UTC` (`config/app.php:68`) y la sesión de PostgreSQL también. Tres superficies **on-demand** calculan «hoy» con `now('UTC')`, y entre las 20:00 y las 24:00 de Caracas ya ven el día siguiente: marcan como vencido un lote que vence hoy.» Superficies citadas: `app/Domain/Reports/Queries/DashboardSummaryQuery.php:303`, `app/Domain/Reports/Queries/ValuedInventoryReportQuery.php:164`, `app/Domain/Inventory/Queries/StockBalance.php:213`. Condición anotada: «Antes de tocar las tres superficies: sus tests construyen fechas con `now('UTC')` y necesitan `setTestNow`, o quedan intermitentes según la hora a la que corra la suite.»

## 5. Diseño técnico

- **T1 (S1).** Restringir el parámetro de la ruta de lectura a UUID (`->whereUuid(...)` o equivalente de Laravel 13 sobre la ruta nombrada) para que un id no-UUID no llegue a `findOrFail`; el resto de la ruta conserva su autorización. Test de 404 con id no-UUID y test de comportamiento normal preservado.
- **T2 (S2).** Migración nueva: eliminar el índice redundante `notifications_inbox_idx` y crear el índice de expresión que sirve la consulta de dedupe por `data->dedupe_key`. Sin tocar la migración original. Test de que la migración deja el índice esperado en PostgreSQL; la consulta de dedupe sigue funcionando (test de dedupe preservado).
- **T3 (S3).** Quitar el eager load `roles.permissions` que nadie consume en el despacho y resolver la consulta de permiso una sola vez por destinatario en el consumidor del cierre de despiece. Test que cuenta las consultas al cerrar un despiece con varios destinatarios y verifica que cada destinatario recibe su notificación.
- **T4 (S4).** En `NotificationsBell.vue`, tratar `!res.ok` (incluido 401) y JSON inválido como fallo observable: reintento con backoff y señal visible en el componente, sin dejar el buzón congelado. Tests Vitest para 401 y para fallo de red.
- **T5 (S5).** Las tres consultas calculan «hoy» con la zona de Caracas, siguiendo la convención ya usada por el job de vencimientos; los tests existentes fijan el reloj con `setTestNow` para no depender de la hora a la que corra la suite. Test que cubre la ventana 20:00–24:00 de Caracas (día UTC siguiente) y confirma que un lote que vence hoy no figura como vencido.

## 6. Tareas

- [x] **T1** — S1: constraint UUID en la ruta de lectura + test 404. Commit: `42a3cce`
- [x] **T2** — S2: migración nueva con índice de dedupe y sin el índice redundante + test. Commit: `80f5472`
- [x] **T3** — S3: despacho sin eager load inútil y `hasPermission` una vez + test de consultas. Commit: `7b8d44d`
- [x] **T4** — S4: campanita con backoff y señal ante 401/fallo de red + Vitest. Commit: `4d324df`
- [x] **T5** — S5: «hoy» en Caracas en las tres superficies on-demand + `setTestNow`. Commit: `59300af`
- [x] **T6** — Gate completo (artisan test, pint, types:check, pnpm test, pnpm build) y evidencia. Commit: —

## 7. Evidencia

### T1 (S1) — commit `42a3cce`
- `routes/web.php`: la ruta `notifications.read` queda con `->whereUuid('notification')`; un id no-UUID no llega a `findOrFail`.
- RED: `POST /notifications/1/read` devolvía 500 con `SQLSTATE[22P02] invalid input syntax for type uuid: "1"`. GREEN: `tests/Feature/Http/NotificationControllerTest.php` 4/4 en verde (17 aserciones), incluido el 404 nuevo y los casos previos preservados.

### T2 (S2) — commit `80f5472` (riesgo alto, ítem 1: migración)
- `database/migrations/2026_12_15_000002_optimize_notifications_indexes.php` (nueva; la creación `..._000001_...` no se editó): `dropIndex('notifications_inbox_idx')` + `CREATE INDEX notifications_dedupe_key_idx ON notifications ((data->>'dedupe_key'))`; `down()` reconstruye el índice compuesto.
- El predicado real que compila `where('data->dedupe_key', ...)` en PostgreSQL es `data ->> 'dedupe_key'` (verificado con `toRawSql()`), por eso el índice es de expresión text, no jsonb.
- RED: `NotificationsIndexTest` «Failed asserting that actual size 0 matches expected size 1»; EXPLAIN previo: `Bitmap Index Scan on notifications_inbox_idx ... Filter: ((data ->> 'dedupe_key'::text) = ...)`.
- GREEN: `NotificationsIndexTest` 3/3 (9 aserciones); EXPLAIN con `Index Scan using notifications_dedupe_key_idx ... Index Cond: ((data ->> 'dedupe_key'::text) = 'pending-receipt:42')`; en `testing` quedan `notifications_pkey`, morphs y `notifications_dedupe_key_idx` (sin `inbox_idx`).
- Nota: el test de EXPLAIN desactiva `SET LOCAL enable_seqscan` dentro de la transacción de `RefreshDatabase`.
### T3 (S3) — commit `7b8d44d`
- `DispatchOperationalNotificationAction`: fuera el `with('roles.permissions')` del branch por Closure; una sola cadena `User::query()->where(...)->whereHas(...)->get()`.
- `CloseButcheryOrderAction`: el closure del desvío resuelve `butchery.process` OR `butchery.manage_templates` con un solo `$user->roles()->whereHas('permissions', whereIn([...]))->exists()`.
- RED: `ButcheryNotificationQueriesTest` «Failed asserting that 8 is equal to 5 or is less than 5» (8 consultas de permiso para 4 destinatarios).
- GREEN: 1/1 (11 aserciones), consultas de permiso de 8 a ≤5; cada destinatario recibe su notificación con URL. Suite previa de notificaciones/despiece 24/24 (105 aserciones).
### T4 (S4) — commit `4d324df`
- `NotificationsBell.vue`: polling auto-programado con `setTimeout`, backoff exponencial acotado (2x por fallo, techo 8x), `pollError` observable, indicador `notifications-bell-error` en el timbre y `AppNotice` `notifications-poll-error` en la hoja. `!res.ok` (incluido 401), JSON/payload inválido y fallo de red ya no se descartan; abort y desmontaje siguen silenciosos (C5).
- RED: Vitest 3 fallos, «Unable to get [data-testid="notifications-bell-error"]».
- GREEN: `tests/js/notifications-bell.test.ts` 8/8; `pnpm test` 15 archivos, 135/135; `pnpm build` 855 ms.
- Riesgos anotados: el backoff reintenta también ante 401 de forma indefinida hasta el techo (80 s con poll de 30 s) sin cerrar sesión (C5); el punto ámbar queda visible mientras el 401 persista; el badge de error puede solaparse 2,5 px con el badge de conteo cuando hay fallo y no leídas a la vez (sin validar en dispositivo real, §7.6).

### T5 (S5) — commit `59300af`
- Convención de fecha ya existente en el repo, no inventada: `DisplayTimezone::CARACAS` (`app/Support/DisplayTimezone.php:12`) y el docblock de `app/Jobs/CheckBatchExpiryNotificationsJob.php:28-34` («las superficies on-demand sí necesitan `now(DisplayTimezone::CARACAS)`»); la forma de cálculo ya se usaba en `DashboardSummaryQuery.php:234` e `InventoryOverview.php:77`.
- `StockBalance::todayUtc(?CarbonImmutable $now = null)` centraliza la convención: toma el día calendario de Caracas y lo reinterpreta en UTC (`parse(<fecha Caracas>, 'UTC')`), porque `expires_at` se guarda y compara como fecha UTC (§4.0 del ODD M4). `expiringWithin()` conserva intacto el contrato del parámetro `$now` que recibe el job.
- `DashboardSummaryQuery::expiryAlerts()` y `ValuedInventoryReportQuery::execute()` pasan a usar `$this->stock->todayUtc()`. El job no se tocó.
- RED por superficie (reloj en 21:00 Caracas = 01:00 UTC del día siguiente): `StockBalance` `Expected [15] / Actual [16]`; Dashboard «venció hace 1 día» en vez de «vence hoy»; Valorizado `expired_batches = 1` esperado contra 0.
- GREEN: `StockBalanceTest` 9/9 (17 aserciones), `DashboardSummaryTest` 18/18 (153), `ValuedInventoryReportTest` 13/13 (146); regresión de área: `tests/Feature/Inventory` 171/171 (1.495 aserciones), `tests/Feature/Reports` 67/67 (709), `InventoryPageTest` 16/16, `OperationalNotificationTriggersTest` 9/9 (job intacto). Pint y Larastan limpios.
- **Nuevos pendientes fuera de alcance detectados al implementar T5** (superficies no autorizadas en este tramo, no editadas):
  - `app/Filament/Pages/Inventory.php:461` (`expiryState`) y `:479` (`expiryDescription`): siguen con `now('UTC')`; en la ventana 20:00–24:00 el badge puede decir «Vencido» mientras el filtro «Por vencer» (ya corregido vía `StockBalance`) lo incluye.
  - `app/Domain/Inventory/Actions/ConsumeStockFefoAction.php:149`: sigue comparando con `now('UTC')`; en esa ventana FEFO descarta un lote que vence hoy. Efecto de negocio más severo que los tres citados; merece su propio tramo.
- Nota de entrega: esta rama está apilada sobre `feat/m6-reports` (41 commits), así que el slice revisable de esta feature es `feat/m6-reports..fix/notifications-findings` (6 commits), no el rango contra `main`.

### T6 — Gate completo sobre `59300af`
| Comando | Veredicto | Números |
|---|---|---|
| `sail artisan test` | verde | **835 tests, 835 pasados, 0 fallidos**, 5.369 aserciones |
| `sail pint --test` | verde | passed |
| `sail composer types:check` | verde | Larastan 0 errores |
| `sail pnpm test` | verde | 15 archivos, **135/135 tests** |
| `sail pnpm build` | verde | built in 1.03 s |

- Nota de herramienta: correr `tests/Architecture` aislado falla 2 de 6 por `Call to undefined method Illuminate\Container\Container::basePath()` en el arranque del TestCase (`tests/Architecture/C6NoClientInCodeTest.php:24/33`); en la suite completa esos tests no se ejecutan y el resto pasa 835/835. Queda anotado, ajeno a este tramo.
- Nota de tamaño: la rama está apilada sobre `feat/m6-reports`; el slice revisable de esta feature es `feat/m6-reports..fix/notifications-findings`, no el rango contra `main`.

## 8. Log
- **L1 — Pedido del humano:** «dale continuemos con los hallazgos».
- **L2 — Alcance acordado con el humano:** seguir el orden propuesto (B1, B2, B5 → §7.3) y dejar fuera GGA (commits con `--no-verify`) hasta contratar un provider compatible.
- **L3 — Cierre del tramo:** gate completo en verde (835/835 Pest, 135/135 Vitest, Pint y Larastan limpios, build ok) sobre `59300af`; B3/B6, GGA y §7.6 quedan fuera según lo acordado.
