# ODD · Aviso de recepción pendiente que no se limpia y hoja de notificaciones en escritorio/tablet

Feature: `notifications-pending-sheet` · Rama: `fix/notifications-pending-sheet` (base `fix/notification-sound-toggle`)

## 1. Fuente

Reporte del humano en L1, con dos capturas: la bandeja de notificaciones de la Oficina con «Nueva recepción pendiente / hace 6 horas / Carniceria Felix · Factura 65859 (1 línea) / Ir a recibir» cuando esa recepción ya fue procesada, y la hoja «Notificaciones» de la PWA en `/purchasing/receipts` a 1920 px, que ocupa todo el ancho abajo.

## 2. Alcance

| Referencia | Qué cubre |
|---|---|
| BR-26, BR-06 | Aviso de recepción pendiente: ciclo de vida del aviso cuando la recepción se procesa o se borra. |
| DEC-NOTIF-01..03 | Despacho por permisos y dedupe por `dedupe_key`. |
| `docs/design.md` §2 y §3, `d-inventario.html` / `m-inicio.html` | Hoja de notificaciones responsive: en móvil sigue siendo hoja inferior; en escritorio/tablet no puede ocupar todo el ancho. |

Fuera de alcance: rediseñar la bandeja, cambiar el mecanismo del timbre (ya cerrado en el tramo anterior) y la verificación manual en dispositivo real.

## 3. Decisiones

Sin decisiones pendientes. El diagnóstico del porqué persiste el aviso lo confirma el implementador con una prueba que lo reproduzca antes de tocar código: `ReceivePurchaseAction.php:97` y `DeleteDraftPurchaseAction.php:36` ya llaman `markReadByDedupeKey("pending-receipt:{id}")`, así que hay que determinar si el aviso no se está marcando o si se marca y la bandeja lo sigue mostrando (el endpoint `NotificationController::index` devuelve las últimas 20 sin filtrar leídas, y la bandeja de Filament muestra no leídas).

## 4. Specs

- **S1 (aviso de recepción pendiente):** texto literal del humano: «esa notificacion de recepcion persiste aun cuando esa recpcion no existe, ya se proceso».
- **S2 (hoja de notificaciones en escritorio/tablet):** texto literal del humano: «ademas se ve horrible en desktop y tablet queda ancho completo en el centro, en mobile si se ve bien».

## 5. Diseño técnico

- **T1 (S1):** reproducir con un test el caso: se crea una compra en borrador (dispara el aviso) y se recibe (o se borra); el aviso «pending-receipt:{id}» no debe quedar visible para el usuario destinatario en ninguna de las dos bandejas (Oficina y PWA). Corregir en el punto que resulte culpable: el marcado al procesar/borrar o el listado de la bandeja que muestra leídas. No inventar borrado físico si el diseño del inbox es marcar leída (DEC-NOTIF-01..03): preferir ocultar/marcar y preservar el historial salvo que el diagnóstico muestre lo contrario.
- **T2 (S2):** la hoja de notificaciones de la PWA en escritorio/tablet deja de ocupar todo el ancho: usar los tokens y patrones de `docs/design.md` §2/§3 (hoja anclada o panel acotado), manteniendo la hoja inferior a ancho completo en móvil. No copiar estilos en línea ni hex; sin tocar `docs/design.md`.
- **T3:** gate completo y evidencia.

## 6. Tareas

- [x] **T1** — S1: reproducir y corregir el aviso de recepción pendiente que persiste. Commit: `dd4c403`
- [x] **T2** — S2: hoja de notificaciones acotada en escritorio/tablet, hoja inferior en móvil. Commit: `7ddd67a`
- [x] **T3** — Gate completo y evidencia. Commit: —

## 7. Evidencia

### T1 (S1) — commit `dd4c403`
- **Causa raíz:** el marcado funcionaba (`ReceivePurchaseAction.php:97` y `DeleteDraftPurchaseAction.php:36` llamaban `markReadByDedupeKey` y `unread_count` quedaba en 0), pero **ninguna de las dos bandejas filtra por `read_at`**: la Oficina lista todas las filas `data->format = filament` y `NotificationController::index` devuelve las últimas 20 sin filtrar. Sonda previa sobre la bandeja real de Filament: `COUNT=1 UNREAD=0`.
- **Corrección:** nuevo `DispatchOperationalNotificationAction::resolveByDedupeKey()` que retira del buzón el aviso cuya tarea ya no existe; `ReceivePurchaseAction` y `DeleteDraftPurchaseAction` lo usan en lugar de solo marcar leída. `markReadByDedupeKey` se conserva para el resto de categorías.
- **Filas huérfanas ya creadas:** nuevo `PruneResolvedPendingReceiptAlertsAction` reconcilia los avisos `pending-receipt:{id}` con `purchases.status = 'draft'`; `NotificationController::index` lo ejecuta best-effort (try/catch + `Log::warning`) antes de listar, así desaparecen también de la Oficina al primer poll de la PWA.
- RED: `PendingReceiptAlertLifecycleTest` 3 de 5 fallan («Expected [] / Actual ['Nueva recepción pendiente']» en la bandeja de la Oficina para recepción confirmada y borrador borrado; fila huérfana visible en la PWA). GREEN: 5/5 (35 aserciones); con `DatabaseNotificationsInboxTest`, `OperationalNotificationTriggerTest`, `OperationalNotificationDispatchTest`, `NotificationsIndexTest` y `NotificationControllerTest`: 24/24 (133 aserciones); `tests/Feature/Purchasing` 35/35.
- **PRESERVE:** aviso vivo mientras la compra sigue en borrador (dos lecturas del buzón no lo tocan), otras categorías (`butchery_deviation`, `batch_expiry`, leídas incluidas) con `read_at` intacto, y el contrato de la bandeja de Filament (`DatabaseNotificationsInboxTest`).
- `NotificationControllerTest` cambió de fixture (de `pending_receipt` a `butchery_deviation` con otra URL) porque un aviso de recepción pendiente de una compra inexistente es exactamente la fila que ahora se reconcilia; las aserciones (unread_count 1, 1 ítem, título, url, categoría) no cambiaron.

### T2 (S2) — commit `7ddd67a`
- **Causa raíz:** `BottomSheet.vue` declaraba `max-width: none` en su `<style>` sin capa, que gana a `@layer utilities` y anulaba `md:max-w-lg`/`md:max-w-2xl`; con `w-full` y `margin: auto` en `md`, la hoja quedaba a ancho completo centrada.
- **Corrección:** el ancho lo resuelven los utilitarios: móvil `w-full max-w-none` (equivale al `max-width: none` anterior y vence al ancho nativo de `<dialog>`), escritorio/tablet por `md:max-w-lg` (32rem) o `md:max-w-2xl` con `maxWidth="lg"`, centrado por el `margin: auto` existente; el `<style>` del componente ya no declara `max-width`. Sin tocar `docs/design.md` ni tokens.
- RED: `pnpm test` 3 fallos (contrato del `BottomSheet`, `max-w-none` de la hoja de notificaciones, y regex de `max-width:` en el `<style>`). GREEN: 17 archivos, 147/147; `pnpm build` con `max-w-none{max-width:none}` y `md\:max-w-lg{max-width:var(--container-lg)}` en el CSS emitido.

### Riesgos anotados
- S1 cambia el mecanismo de DEC-NOTIF-03 para `pending-receipt` de «marcar leída» a «retirar la fila»: la bandeja de Filament no se puede filtrar por `read_at` desde las superficies autorizadas y una fila leída seguiría enlazando a un 404.
- La reconciliación es una escritura best-effort en `GET /notifications` (poll cada 30 s); si falla, se registra y el buzón se devuelve igual.
- El `SELECT` de reconciliación por prefijo `LIKE 'pending-receipt:%'` no usa el índice de expresión; en régimen estable el conjunto es el de borradores pendientes.
- Las filas huérfanas se retiran cuando alguien abre el buzón de la PWA; si solo se usa la Oficina, quedan hasta el primer poll o hasta «Limpiar notificaciones».


### T3 — Gate completo sobre `7ddd67a`
| Comando | Veredicto | Números |
|---|---|---|
| `sail pnpm build` | verde | built in 1.51 s |
| `sail artisan test` | verde | **855 tests, 855 pasados, 0 fallidos**, 5.469 aserciones |
| `sail pint --test` | verde | passed |
| `sail composer types:check` | verde | Larastan 0 errores |
| `sail pnpm test` | verde | 17 archivos, **147/147** |

- Nota de entrega: rama `fix/notifications-pending-sheet` apilada sobre `fix/notification-sound-toggle`; slice revisable `fix/notification-sound-toggle..fix/notifications-pending-sheet` (2 commits).

## 8. Log

- **L1 — Reporte del humano:** «estaba haciendo una pruebita y surgio algo esa notificacion de recepcion persiste aun cuando esa recpcion no existe, ya se proceso, ademas se ve horrible en desktop y tablet queda ancho completo en el centro, en mobile si se ve bien» (dos capturas: bandeja de la Oficina y hoja de la PWA a 1920 px).
- **L2 — Cierre del tramo:** S1 y S2 corregidos con RED/GREEN observados; gate completo en verde sobre `7ddd67a`. Pendiente: verificación manual del humano (avisar la recepción desde la PWA, confirmar que el aviso desaparece de Oficina y PWA; abrir la hoja de notificaciones a 1920 px y en tablet).
