# ODD · Día de vencimiento en Caracas: FEFO y badges de Inventario

Feature: `inventory-expiry-day` · Rama: `fix/inventory-expiry-day` (base `fix/notifications-findings`)

## 1. Fuente

Continuación de `odd/tasks/notifications-findings.md` §7.3. Al corregir T5 quedaron dos superficies con la misma causa sin tocar (anotadas en la evidencia de T5). Pedido literal del humano en L1, aprobando la propuesta de encarar FEFO y los badges de Inventario con la convención `DisplayTimezone::CARACAS`.

## 2. Alcance

| Referencia | Qué cubre |
|---|---|
| BR-14, BR-17, DEC-09 A, DEC-02 A | Vencimiento de lotes en consumo FEFO y en los badges de la página de Inventario. |
| §4.0 del ODD M4 | `expires_at` se guarda y compara como fecha UTC; la convención de «hoy» queda en `StockBalance::todayUtc()`. |

Fuera de alcance: el job diario de vencimientos (no se toca), y cualquier otra superficie de vencimiento no citada abajo.

## 3. Decisiones

Sin decisiones pendientes. Se reutiliza `StockBalance::todayUtc()` (creado en `59300af`), que toma el día calendario de `DisplayTimezone::CARACAS` y lo reinterpreta como medianoche UTC.

## 4. Specs

- **S1 (badges de Inventario):** «`app/Filament/Pages/Inventory.php:461` (`expiryState`, badge «Vencido»/«Por vencer») y `:479` (`expiryDescription`, «Vence hoy») siguen con `now('UTC')`: en la ventana 20:00–24:00 el badge del lote puede decir «Vencido» mientras el filtro «Por vencer» (ya corregido vía `StockBalance`) lo incluye.»
- **S2 (FEFO):** «`app/Domain/Inventory/Actions/ConsumeStockFefoAction.php:149` sigue comparando con `now('UTC')`: en esa ventana FEFO descarta un lote que vence hoy. Es un efecto de negocio más severo que los tres citados y merece su propio tramo.»
- **S3 (convención, heredada de `notifications-findings` S5):** «Toma la fecha de `DisplayTimezone::CARACAS` y la reinterpreta en UTC, que es la convención de fecha que ya usa el job diario de vencimientos (`CheckBatchExpiryNotificationsJob`, `DEC-NOTIF-05`); el job no se toca. La convención queda en un solo lugar: `StockBalance::todayUtc()`.»

## 5. Diseño técnico

- **T1 (S1):** `Inventory::expiryState()` y `Inventory::expiryDescription()` toman la fecha con `app(StockBalance::class)->todayUtc()` en lugar de `CarbonImmutable::now('UTC')->startOfDay()`. Se actualizan los docblocks que dicen «en UTC». Sin cambio de firma ni de textos. Test en `tests/Feature/Filament/InventoryPageTest.php` con el reloj en 21:00 de Caracas (01:00 UTC del día siguiente): el lote que vence hoy muestra «Vence hoy» y estado «Por vencer», no «Vencido»; se preserva el caso de un lote vencido ayer.
- **T2 (S2):** `ConsumeStockFefoAction::lockUsableBatches()` toma `$today = $this->stock->todayUtc()->toDateString()` en lugar de `CarbonImmutable::now('UTC')->toDateString()`. Test en `tests/Feature/Inventory/ConsumeStockFefoActionTest.php` con el reloj en 21:00 de Caracas: un lote que vence hoy sigue siendo consumible y se consume antes que uno que vence después; se preserva que un lote vencido ayer se salta.
- **Riesgo:** toca código compartido por todos los consumos (ventas, despiece) → ítem 3; verificación independiente con `gentle-ai-verify` al cerrar.

## 6. Tareas

- [x] **T1** — S1: badges/descripción de vencimiento con `todayUtc()` + test de la ventana 20:00–24:00. Commit: `1e4b153`
- [x] **T2** — S2: FEFO con `todayUtc()` + test de la ventana 20:00–24:00. Commit: `cf66444`
- [x] **T3** — Gate completo y evidencia. Commit: —

## 7. Evidencia

### T1 (S1) — commit `1e4b153`
- `app/Filament/Pages/Inventory.php`: `expiryState()` y `expiryDescription()` toman `app(StockBalance::class)->todayUtc()`; docblocks actualizados («hoy» = día de Caracas, DEC-09 A). Sin cambio de textos ni firmas.
- RED: `InventoryPageTest` con reloj en 21:00 de Caracas del 23/11 (01:00 UTC del 24/11), lote que vence el 23/11 → `status` daba `['Vencido']` en vez de `['Por vencer']`.
- GREEN: `InventoryPageTest` 17/17 (152 aserciones), incluidos «Vence hoy», «Venció hace 3 días», «Vence en 2 días» y el lote vencido ayer que sigue en `['Vencido']`.

### T2 (S2) — commit `cf66444`
- `app/Domain/Inventory/Actions/ConsumeStockFefoAction.php`: `lockUsableBatches()` usa `$this->stock->todayUtc()->toDateString()`.
- RED: con reloj en 21:00 de Caracas, `consumeFefo` lanzaba «Stock insuficiente: se piden 12.000 y solo hay 10.000 disponibles y vigentes» porque el lote que vence hoy quedaba descartado como vencido.
- GREEN: `ConsumeStockFefoActionTest` 30/30 (815 aserciones), con el lote que vence hoy consumido primero, el vencido ayer saltado y los saldos exactos.
- Barrido posterior: `grep -rn "now('UTC')" app/` solo devuelve timestamps de eventos (correctos como instantes), el docblock de `StockBalance::todayUtc()` y el job diario (no se toca). No quedan superficies de cálculo de «hoy» por vencimiento.


### T3 — Gate sobre `cf66444` y estilo en `0364278`
| Comando | Veredicto | Números |
|---|---|---|
| `sail artisan test` | verde | **837 tests, 837 pasados, 0 fallidos**, 5.382 aserciones |
| `sail pint --test` | falló en `tests/Feature/Filament/InventoryPageTest.php` (import en línea) | corregido con `sail pint` en `0364278`; `pint --test` pasa después |
| `sail composer types:check` | verde | Larastan 0 errores |
| `sail pnpm test` | verde | 15 archivos, 135/135 |
| `sail pnpm build` | verde | built in 1.94 s |

Tras `0364278` (solo ordena imports del test): `InventoryPageTest` 17/17 (152 aserciones) y `pint --test` limpio.

### Verificación independiente (gentle-ai-verify, sobre `0364278`, copia scratch aislada)
- **S1 cubierto:** `Inventory.php:461`/`:479` usan `todayUtc()`; `expiryDate()` sigue parseando `expires_at` como fecha UTC; el filtro «Por vencer» (`:283` vía `expiringWithin()`) usa el mismo «hoy». RED reproducido en base (`['Vencido']`); sondas propias verdes: 20:00 exacto, giro en la medianoche de Caracas (03:59→04:00 UTC), 15:00 Caracas igual que en base, vencido ayer, frontera del umbral (hoy+3 / hoy+4), filtro coherente con el badge.
- **S2 cubierto:** `ConsumeStockFefoAction.php:150` usa `todayUtc()`; RED reproducido en base («Stock insuficiente: se piden 12.000 y solo hay 10.000 disponibles y vigentes»). Sondas verdes: 23:59 Caracas consume primero el lote que vence hoy; 00:00 Caracas (04:00 UTC) lo salta y no escribe ningún movimiento (saldo byte-idéntico antes/después del rechazo); vencido ayer se salta. Único llamador real: `CreateSaleAction.php:318` (despiece no pasa por FEFO; `OpenButcheryOrderAction.php:90` elige lote directo por `StockExitWriter`, diseño preexistente).
- **S3 cubierto:** `git diff fix/notifications-findings..HEAD -- app/Jobs/` vacío; el job entra por la rama pass-through de `todayUtc($now)`. Barrido: el `now('UTC')` restante en `app/` son timestamps de eventos y el job.
- Gate del verificador en scratch: 848/848 (837 + 11 sondas propias), Larastan 0, Vitest 135/135, build ok.
- **Advertencia preexistente (de `59300af`, no de este tramo):** `StockBalance::todayUtc(?CarbonImmutable $now)` tiene doble semántica — sin parámetro aplica Caracas; con `$now` es pass-through UTC. Es intencional (el job inyecta su «hoy») pero conviene documentarlo mejor o partirla en dos métodos.
- Las 11 sondas del verificador quedan en su scratch y no se adoptan: la regla es un test por regla pedida más el pin del comportamiento previo.

## 8. Log

- **L1 — Pedido del humano:** «dale» (aprobando el tramo FEFO + badges de Inventario propuesto).
- **L2 — Criterio acordado con el humano:** misma convención recién cerrada en `59300af` (`DisplayTimezone::CARACAS` reinterpretada en UTC vía `StockBalance::todayUtc()`), sin tocar el job.
- **L3 — Cierre del tramo:** T1 y T2 en verde, gate completo pasado (837/837 Pest, 135/135 Vitest, Pint y Larastan limpios, build ok) y verificación independiente con los tres S cubiertos; sin bloqueadores.
