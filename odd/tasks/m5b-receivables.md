# M5b — Cuentas por cobrar con abonos

> Documento ODD del hito M5b. Rama: `feat/m5b-receivables` (creada desde `main` tras la aprobación).
> Copia en Engram: `odd/m5b-receivables/tasks`.
> **Estado: APROBADO por el humano el 2026-12-04, con DEC-01 a DEC-06 resueltas.** Puerta 1 de AGENTS §4.3 cumplida.

## 1. Fuente

- **Roadmap, M5b:** «Cuentas por cobrar con abonos» · 12 h (Clientes autorizados + venta a crédito: 4 h · Abonos multimoneda: 4 h · Estado de cuenta, antigüedad y alertas: 4 h) · ODD: **feature + verificador + 4R** · Hecho cuando: «BR-29 a BR-35 en verde; venta a crédito con límite opcional, abono en Bs convertido a la tasa del día en oficina y reporte de antigüedad».
- **Pedido literal del humano (2026-12-04):** «antes de de M6 entonces ejecutemos M5b».
- **Constitution:**
  - **C1.** Stack actual sin dependencias nuevas (0 librerías JS/PHP nuevas; se reutiliza `SaleCalculator`, Filament 5 y Vue 3).
  - **C2.** Código, tablas, columnas y permisos en inglés; textos visibles y documentación interna en español (sin exponer IDs internos `BR-xx`/`DEC-xx`/`C-xx` en pantalla).
  - **C3 / C4.** Toda regla y transacción vive en Actions de `app/Domain/Sales/Actions/` (módulo `Sales`, que ya posee `customers`, `sales` y `cash_sessions`).
  - **C5.** El servidor es la autoridad: saldo pendiente, disponibilidad de crédito, vencimiento, conversión Bs → USD del abono y asignación a facturas se calculan y validan en backend.
  - **C6.** Cero datos del piloto en código.
  - **C9.** Deuda y abonos en `numeric(18,2)`, tasas en `numeric(18,2)`, cero `float`/`double`, `BcMath\Number` / `Money`, sin fuga de centavos al repartir un abono entre múltiples ventas (la suma de aplicaciones = monto USD del abono exacto).
  - **C11.** Transacciones con `lockForUpdate` sobre el cliente/ventas afectadas para serializar ventas concurrentes contra el límite y abonos simultáneos.
  - **C12.** Lo cerrado no se edita; nada con historial se borra físicamente (anulación auditada si aplica).
  - **C13.** Todo monto guarda moneda y tasa BCV usada; timestamps en UTC, visualización y fechas de vencimiento en `America/Caracas`.
  - **C14.** Autorización solo con Policies y permisos `module.action` en `PermissionKey`; prohibidos `hasRole()`, `Gate::before` y `abort(403)`.
  - **C15.** Auditoría inmutable (`AuditLog`) obligatoria en: aprobaciones de exceso de límite (BR-32), anulaciones de abonos (DEC-04 A) y cambios de límite/autorización/plazo de crédito del cliente.
  - **C16 / C17.** TDD estricto en riesgo alto (C18), al menos un test Pest con el ID de cada regla `BR-29` a `BR-35` contra PostgreSQL `testing`; Larastan nivel 6, Pint, `pnpm build`, `pnpm test` y GGA en verde.
  - **C18.** Riesgo alto (saldo de crédito, abonos y migraciones): requiere verificador independiente y review 4R antes de cerrar el hito (Puerta 2).
- **Costuras ya preparadas en M5 (verificadas en el repo):**
  - `sales.payment_condition` ya existe (`string(20)->default('cash')`).
  - `Customer` y `CustomerResource` ya gestionan clientes con `type`, `document_id`, `name`, `phone`, `address`, `is_active`.

---

## 2. Alcance

Texto literal de `docs/business/business-rules.md` (con enmiendas aprobadas de BR-29, BR-32 y BR-34):

| BR | Texto literal | Qué cubre M5b |
|---|---|---|
| **BR-29** | «Solo se vende a crédito a clientes registrados y autorizados, cada uno con días de plazo y un límite de crédito en USD opcional (si no se fija, no bloquea por monto). La venta puede ser a crédito total o con un pago inicial. Vender a crédito requiere un permiso propio. La venta a crédito necesita conexión: sin internet solo se vende de contado.» | Campos de crédito en `customers` (`credit_authorized`, `credit_limit_usd` nullable, `credit_term_days`); venta a crédito total o con pago inicial en `CreateSaleAction` y POS; permiso `sales.credit-sell`; bloqueo explícito de venta a crédito sin conexión (tanto en UI como en backend). |
| **BR-30** | «La deuda se registra en USD. Un abono en Bs se convierte a la tasa BCV del día del abono, y esa tasa queda guardada en el abono.» | Saldo por venta y total del cliente siempre en USD (`credit_amount_usd`, pagado derivado de aplicaciones); abono guarda `currency`, `amount`, `exchange_rate`, `exchange_rate_date`, `amount_usd` convertido a la tasa BCV del día del abono. |
| **BR-31** | «Los abonos pueden ser parciales, con cualquier método de pago y en cualquier moneda, hasta saldar la deuda. Se aplican primero a la venta a crédito más antigua, salvo que se elija una venta específica. Un abono no puede superar el saldo pendiente del cliente.» | `RegisterCustomerPaymentAction` con cualquier método activo y moneda (Bs o USD), distribución FIFO automática (venta más antigua primero, `sold_at ASC, id ASC`) o aplicación a una venta específica elegida, y validación estricta `amount_usd ≤ saldo_pendiente_usd`. |
| **BR-32** | «Si el cliente tiene límite de crédito configurado y una venta a crédito haría superarlo, se bloquea; solo un usuario con el permiso de autorización puede aprobarla, y la aprobación queda auditada. Al vencer el plazo se genera una alerta, sin bloquear al cliente.» | Validación `saldo_actual_usd + nuevo_credito_usd ≤ credit_limit_usd` cuando `credit_limit_usd !== null`; bloqueo por defecto + flujo de autorización con permiso `sales.credit-override` y `AuditLog` inmutable; cálculo de `credit_due_at` y alertas visuales de vencimiento sin bloquear nuevas ventas. |
| **BR-33** | «No hay intereses ni recargos por mora.» | El saldo adeudado es estrictamente el capital financiado menos los abonos aplicados; cero intereses ni recargos automáticos (verificado por test). |
| **BR-34** | «Los abonos se registran únicamente desde la oficina (con conexión) y no entran en el cierre de caja del POS, manteniendo separada la cobranza de clientes de las operaciones de mostrador.» | Registro de abonos exclusivamente desde Filament (oficina), sin impacto en `CashSessionExpectedCalculator` ni `CloseCashSessionAction` ni cola offline del POS. |
| **BR-35** | «Cada cliente tiene estado de cuenta (ventas a crédito, abonos y saldo). El reporte de cuentas por cobrar agrupa los saldos por antigüedad: al día, 1–15, 16–30 y más de 30 días vencidos.» | Estado de cuenta por cliente en Filament (ventas a crédito, abonos, saldo corriente y alertas de vencimiento) + Reporte de Cuentas por Cobrar por Antigüedad en Filament con los 4 tramos exactos (`Al día`, `1–15 días`, `16–30 días`, `> 30 días vencidos`). |

**Fuera de alcance explícito de M5b:**
- Venta a crédito sin conexión (BR-29 lo prohíbe; es Backlog fase 3).
- Registro de abonos desde el POS o sin conexión (excluido por DEC-02 / BR-34).
- Intereses, recargos por mora o notas de débito por atraso (prohibido por BR-33).
- Cuentas por pagar a proveedores (Backlog fase 3).
- Reportes generales de ventas, margen por corte, rendimiento e inventario valorizado (quedan en **M6**, que se ejecutará inmediatamente después de M5b).

---

## 3. Decisiones

```text
[DEC-PENDIENTE] M5b/BR-32, C14, C15 — DEC-01 Autorización de exceso de límite en mostrador (POS)
Contexto: BR-32 indica «solo un usuario con el permiso de autorización puede aprobarla, y la aprobación queda auditada». docs/design.md §4 indica reemplazar «Confirmar venta» por «Pedir autorización».
Duda: Cuando un cajero (con `sales.credit-sell` pero sin `sales.credit-override`) atiende una venta que supera el límite en la tablet del POS, ¿cómo otorga la aprobación el supervisor/administrador?
Opciones:
  A) Modal en el mismo POS «Autorizar exceso de límite» donde el supervisor ingresa su correo, contraseña y motivo (opcional); el backend verifica credenciales activas + permiso `sales.credit-override`, guarda `credit_override_by` y `credit_override_reason` en la venta y escribe `AuditLog` inmutable (C15). Si el usuario autenticado ya posee `sales.credit-override`, aprueba directamente sin reingresar contraseña (también auditado).
  B) Obligar a cerrar la sesión del cajero y que el supervisor inicie sesión en su propia cuenta para vender.
```
Resuelta: A, 2026-12-04.

```text
[DEC-PENDIENTE] M5b/BR-21, BR-34 — DEC-02 Superficie de abonos y relación con el cierre de caja del POS
Contexto: Se evaluó si los abonos se cobraban en POS/oficina entrando al cierre de caja o si quedaban separados.
Duda: ¿Dónde se registran los abonos y si entran en el cierre de caja del POS?
Opciones:
  A) POS y oficina con abonos entrando al cierre de caja.
  B) Exigir caja abierta incluso en oficina.
  C) Los abonos se registran únicamente en oficina (Filament) y no entran en el cierre de caja del POS; el POS queda solo para operaciones básicas de venta (contado y crédito online) y cierre de caja.
```
Resuelta: C (decisión del humano), 2026-12-04. BR-34 enmendada en su propio commit previo.

```text
[DEC-PENDIENTE] M5b/BR-30, BR-31, BR-34, C5 — DEC-03 Sincronización de abonos offline
Contexto: Aplicaba únicamente si los abonos se registraban sin conexión en el POS.
```
Descartada: por DEC-02 (2026-12-04), los abonos se registran únicamente en oficina con conexión, validando tasa BCV del día y saldo en tiempo real en servidor.

```text
[DEC-PENDIENTE] M5b/C12, C15, BR-03 — DEC-04 Anulaciones y devoluciones sobre ventas a crédito y abonos
Contexto: En M5 existen `VoidSaleAction` (`sales.void`) y `ReturnSaleAction` (`sales.return`). Por C12 nada con historial se borra físicamente; todo error se corrige con anulación auditada.
Duda: ¿cómo interactúan las anulaciones y devoluciones con las ventas a crédito y los abonos?
Opciones:
  A) (1) No se puede anular (`VoidSaleAction`) una venta a crédito que tenga abonos activos aplicados: primero deben anularse esos abonos. (2) Una devolución (`ReturnSaleAction`) sobre venta a crédito rebaja el saldo pendiente en USD de esa venta (si el monto devuelto supera el saldo pendiente de la venta, se rechaza con mensaje claro para evitar inconsistencias de reembolso). (3) Crear `VoidCustomerPaymentAction` (permiso `sales.void`, solo administrador): marca el abono como `voided` con motivo obligatorio y auditoría inmutable (C15), liberando las aplicaciones sobre las ventas afectadas (reabriendo su saldo).
  B) Bloquear por completo devoluciones sobre ventas a crédito y no implementar anulación de abonos.
```
Resuelta: A, 2026-12-04.

```text
[DEC-PENDIENTE] M5b/BR-20, BR-29, BR-30, BR-33 — DEC-05 Comportamiento de IGTF en ventas a crédito y abonos
Contexto: BR-20 marca IGTF como `[abierto]`, desactivado por defecto (`sales.igtf_enabled = false`).
Duda: Si una distribuidora activa IGTF en Settings, ¿cómo se aplica en ventas a crédito y abonos?
Opciones:
  A) En la venta a crédito con pago inicial, `SaleCalculator` aplica IGTF únicamente sobre el pago inicial cobrado en método sujeto a IGTF (si `sales.igtf_enabled = true`). En los abonos posteriores en oficina no se suma recargo de IGTF sobre la deuda en USD (el abono amortiza capital exacto según BR-30 y BR-33).
  B) Calcular y cobrar un IGTF separado en cada abono pagado en divisa cuando `sales.igtf_enabled = true`.
```
Resuelta: A, 2026-12-04.

```text
[DEC-PENDIENTE] M5b/BR-29, BR-32 — DEC-06 Límite de crédito en USD opcional y plazo obligatorio
Contexto: Un cliente puede acumular varias cuentas por pagar y establecer un límite en USD debe ser opcional.
Duda: Al autorizar crédito a un cliente (`credit_authorized = true`), ¿qué regla exacta aplicamos para límite y días de plazo?
Opciones:
  A) `credit_limit_usd` es opcional (`nullable`): vacío = sin límite por monto (no bloquea por límite, pero sí acumula saldo y alertas de vencimiento); con valor `> 0` = aplica bloqueo y autorización auditada de BR-32 cuando `saldo actual + nuevo crédito > límite`. `credit_term_days` sigue siendo obligatorio (`> 0` días) para calcular el vencimiento y el reporte por antigüedad (BR-35). Se enmiendan BR-29 y BR-32 en su commit previo.
  B) Tanto `credit_limit_usd` como `credit_term_days` son opcionales.
```
Resuelta: A, 2026-12-04. BR-29 y BR-32 enmendadas en su propio commit previo.

---

## 4. Diseño técnico

### 4.1 Migraciones (C9, C11, C13)
1. **`add_credit_columns_to_customers_table`:**
   - `credit_authorized` (`boolean`, default `false`)
   - `credit_limit_usd` (`decimal(18, 2)`, `nullable`) — opcional (DEC-06 A)
   - `credit_term_days` (`unsignedSmallInteger`, default `0`)
   - Índice en `credit_authorized`.
2. **`add_credit_columns_to_sales_table`:**
   - `credit_amount_usd` (`decimal(18, 2)`, default `0`) — porción financiada a crédito en USD (BR-30): `0.00` en contado; `total_usd − initial_paid_usd` en crédito.
   - `credit_due_at` (`date`, `nullable`) — fecha de vencimiento en `America/Caracas` (`sold_at(Caracas)->toDateString() + credit_term_days`), solo en ventas a crédito.
   - `credit_override_by` (`foreignId`, `nullable`, `constrained('users')`)
   - `credit_override_reason` (`text`, `nullable`)
   - Índice compuesto `['customer_id', 'payment_condition', 'status']` y `credit_due_at`.
3. **`create_customer_payments_tables`:**
   - **`customer_payments`:**
     - `id`, `code` (`string(20)->unique()`, formato `AB-000001`)
     - `customer_id` (`foreignId->constrained('customers')`)
     - `payment_method_id` (`foreignId->constrained('payment_methods')`)
     - `user_id` (`foreignId->constrained('users')`)
     - `status` (`string(20)->default('confirmed')`: `confirmed | voided`)
     - `currency` (`char(3)`: `VES | USD`)
     - `amount` (`decimal(18, 2)`) — monto cobrado en la moneda del método
     - `exchange_rate` (`decimal(18, 2)`) — tasa BCV del día del abono (BR-30, C13)
     - `exchange_rate_date` (`date`)
     - `amount_usd` (`decimal(18, 2)`) — monto aplicado a deuda en USD
     - `amount_ves` (`decimal(18, 2)`) — equivalente en Bs
     - `reference` (`string(60)->nullable()`), `notes` (`text->nullable()`)
     - `paid_at` (`timestamp`)
     - `voided_at` (`timestamp->nullable()`), `voided_by` (`foreignId->nullable()->constrained('users')`), `void_reason` (`text->nullable()`)
     - `timestamps`
     - Índice: `['customer_id', 'status', 'paid_at']`.
   - **`customer_payment_allocations`:**
     - `id`
     - `customer_payment_id` (`foreignId->constrained('customer_payments')->cascadeOnDelete()`)
     - `sale_id` (`foreignId->constrained('sales')`)
     - `amount_usd` (`decimal(18, 2)`) — cuánto de este abono amortizó esta venta (C9: `Σ allocations.amount_usd == payment.amount_usd` exacto)
     - `timestamps`
     - Índice: `['sale_id', 'customer_payment_id']`.

### 4.2 Permisos y Políticas (C14, BR-29, BR-32)
Agregar en `app/Domain/Settings/PermissionKey.php` (grupo `'Ventas'`):
- `SalesCreditSell = 'sales.credit-sell'` → `'Vender a crédito en el POS'`
- `SalesCreditOverride = 'sales.credit-override'` → `'Autorizar exceso de límite de crédito'`
- `ReceivablesView = 'receivables.view'` → `'Ver cuentas por cobrar y antigüedad'`
- `ReceivablesCollect = 'receivables.collect'` → `'Registrar abonos de clientes'`

Policies (registradas en `AppServiceProvider`):
- `SalePolicy`: agregar `sellOnCredit(User $user): bool` (`sales.credit-sell`) y `overrideCreditLimit(User $user): bool` (`sales.credit-override`).
- `CustomerPaymentPolicy` (sobre `CustomerPayment`):
  - `viewAny(User $user): bool` → `receivables.view` o `receivables.collect`
  - `view(User $user): bool` → `receivables.view` o `receivables.collect`
  - `create(User $user): bool` → `receivables.collect`
  - `void(User $user): bool` → `sales.void`
- `CustomerPolicy`: mantener `customers.manage` para editar límite/plazo/autorización de crédito (auditado con C15 en `UpsertCustomerAction`).

### 4.3 Modelos, Queries, Servicios y Actions (`app/Domain/Sales/`)
- **Enums:**
  - `PaymentCondition`: `Cash = 'cash'`, `Credit = 'credit'`
  - `CustomerPaymentStatus`: `Confirmed = 'confirmed'`, `Voided = 'voided'`
- **Modelos:**
  - `Customer` (ampliado con campos de crédito y relaciones `sales()`, `customerPayments()`)
  - `Sale` (ampliado con `payment_condition` cast a `PaymentCondition`, `credit_amount_usd`, `credit_due_at`, `credit_override_by`, `credit_override_reason`, `creditOverrideByUser()`, `paymentAllocations()`)
  - `CustomerPayment` y `CustomerPaymentAllocation`
- **Excepción:** `CreditLimitExceededException` (expone `currentBalanceUsd`, `creditLimitUsd`, `projectedBalanceUsd`, `excessUsd`).
- **Queries (`CustomerReceivablesQuery` — C5, C9, saldo nunca desnormalizado):**
  - `balanceForCustomer(int $customerId): Money`
  - `pendingForSale(Sale $sale): Money`
  - `openCreditSalesForCustomer(int $customerId, ?CarbonImmutable $asOf = null)` — ventas a crédito con saldo `> 0` ordenadas `sold_at ASC, id ASC`, con `credit_amount_usd`, `returned_usd`, `paid_usd`, `pending_usd`, `due_at`, `days_overdue`, `is_overdue`.
  - `statementForCustomer(int $customerId, ?CarbonImmutable $asOf = null)` — cronología completa para estado de cuenta (BR-35): ventas a crédito, devoluciones, abonos aplicados y saldo acumulado.
  - `agingReport(?CarbonImmutable $asOf = null, bool $onlyOverdue = false, ?string $search = null)` — reporte por antigüedad (BR-35) en `America/Caracas`: `current` (`<= 0` días), `days_1_15` (`1..15`), `days_16_30` (`16..30`), `days_over_30` (`> 30`) con totales por cliente y gran total (C9).
  - `summaryForCustomers(array $customerIds, ?CarbonImmutable $asOf = null)` — consulta batch sin N+1 para `PosBootstrapBuilder` y `CustomerResource`.
- **Actions (`app/Domain/Sales/Actions/`, C3, C11, C15):**
  - `UpsertCustomerAction` (ampliado): persiste `credit_authorized`, `credit_limit_usd` (nullable), `credit_term_days` (obligatorio `> 0` si autorizado); si cambian condiciones de crédito de un cliente existente, escribe `AuditLog` (`auditable_type = 'customer'`, `action = 'credit_updated'`).
  - `CreateSaleAction` (ampliado para `payment_condition = 'credit'`):
    - Rechaza si `created_offline = true` (BR-29).
    - Valida permiso `sales.credit-sell`.
    - Bloquea `Customer` con `lockForUpdate()` (C11).
    - Verifica `customer.is_active && customer.credit_authorized && customer.credit_term_days > 0`.
    - Permite `payments = []` (crédito total) o pagos iniciales menores al total (`paid_total_ves < total_ves`, BR-19/BR-29); rechaza si `paid_total_ves >= total_ves`; calcula `credit_amount_usd` exacto (`total_usd` si pago inicial 0, o `Money::rounded((totalVes - paidTotalVes) / rateStr)`).
    - Si `customer.credit_limit_usd !== null` y `saldo_actual + credit_amount_usd > credit_limit_usd`, exige autorización con `sales.credit-override` (verificando credenciales del supervisor si aplica, DEC-01 A) y escribe `AuditLog` (`auditable_type = 'sale'`, `action = 'credit_limit_overridden'`); si no, lanza `CreditLimitExceededException`.
    - Calcula `credit_due_at` en `America/Caracas` (`sold_at(Caracas)->addDays(credit_term_days)->toDateString()`).
  - `RegisterCustomerPaymentAction`:
    - Bloquea `customer` con `lockForUpdate()` (C11).
    - Código secuencial `AB-000001` protegido por `pg_advisory_xact_lock`.
    - Determina tasa BCV para la fecha de `paid_at` en Caracas (BR-30): última tasa con `effective_at <= fin_del_dia(paid_at)` o tasa vigente actual; convierte `VES -> USD` (`Money::rounded($amount->div($rate, 10))`).
    - Valida `amount_usd > 0` y `amount_usd <= saldo_pendiente_cliente` (BR-31).
    - Si se indicó `target_sale_id`, aplica a esa venta (validando pertenencia al cliente y `amount_usd <= saldo_venta`); si no, aplica FIFO de la más antigua a la más nueva (`sold_at ASC, id ASC`).
    - Registra `CustomerPayment` + `CustomerPaymentAllocation`(s) verificando invariante C9: `Σ allocations.amount_usd === amount_usd`.
  - `VoidCustomerPaymentAction` (DEC-04 A): revierte aplicaciones, marca `voided`, motivo obligatorio, escribe `AuditLog` C15.
  - `VoidSaleAction` y `ReturnSaleAction` (DEC-04 A): `VoidSaleAction` bloquea si la venta tiene abonos `confirmed`; `ReturnSaleAction` en venta a crédito verifica que `$totalUsd <= pendingUsd` de la venta.
  - `CashSessionExpectedCalculator` y `CloseCashSessionAction` permanecen intactos (DEC-02 / BR-34: los abonos de oficina no entran en caja).

### 4.4 Rutas y Controladores POS PWA (`/pos`)
- `GET /pos/customers/{customer}/receivables` (`CustomerController@receivables`, autoriza `create` sobre `Sale::class`, consulta saldo actual, límite opcional, disponible y estado vencido).
- `PosBootstrapBuilder`: incluye `permissions` (`can_sell_credit`, `can_override_credit`), campos de crédito y saldo en `customers` (sin N+1 vía `summaryForCustomers`), y `payment_condition`, `credit_amount_usd`, `credit_due_at` en `serializeSale()`.

### 4.5 Pantallas y trazabilidad con `docs/design.md` §4 (Cuentas por cobrar)
No existen HTML estáticos para M5b (`docs/design.md` §5); se siguen estrictamente los patrones de `docs/design.md` §4 y los tokens/componentes de §2 y §3 (sin IDs internos BR/DEC/C en textos de pantalla):
1. **POS PWA (`resources/js/pages/sales/PosWorkspace.vue` y `SaleReceipt.vue`):**
   - **Cobro a crédito (BR-29, BR-32):** el selector «Contado / Crédito» aparece en cobro solo cuando el cliente seleccionado tiene `credit_authorized = true`, el usuario tiene `sales.credit-sell` y hay conexión (`isOnline`). Si se pierde la conexión o se cambia de cliente, vuelve automáticamente a «Contado». Muestra saldo actual, límite («Sin límite» si es null) y disponible con `MoneyAmount`, y alerta `StatusBadge` en `warning` si tiene saldo vencido (sin bloquear). Permite crédito total (0 pagos iniciales) o pago inicial parcial `< total`. Si tiene límite configurado y la venta lo supera, reemplaza «Confirmar venta» por «Pedir autorización» (o «Autorizar y confirmar» si ya posee `sales.credit-override`) con aviso en `brand-soft` + `brand` y abre modal de autorización del supervisor (DEC-01 A).
   - **Recibo (`SaleReceipt.vue`):** muestra condición «Crédito», pago inicial si hubo, saldo financiado en USD y fecha de vencimiento, manteniendo BR-22 (nunca dice «factura»).
2. **Oficina — Filament (`app/Filament/`):**
   - **`CustomerResource` (ampliado):** sección «Crédito» en formulario (autorizado, límite USD opcional, días de plazo), columnas de límite («Sin límite» / monto / «—»), saldo pendiente USD y `StatusBadge` vencido/al día en tabla, filtro «Con saldo pendiente» y acción **«Estado de cuenta»** (`ViewCustomerStatement` / `/admin/customers/{record}/estado-de-cuenta`, BR-35) con 4 KPIs, movimientos cronológicos, alertas de vencimiento, acción **«Registrar abono»** (`receivables.collect`) y acción **«Anular abono»** (`sales.void`, DEC-04 A).
   - **`ReceivablesAgingReport` (`/admin/cuentas-por-cobrar`, BR-35):** página Filament bajo grupo `Ventas` (autorizada por `receivables.view`) con 4 KPIs (`Total por cobrar`, `Al día`, `Vencido`, `Clientes con saldo`), filtro «Solo vencidos», búsqueda por cliente, tabla con los 4 tramos exactos (`Al día`, `1–15 días`, `16–30 días`, `> 30 días`), enlace a «Estado de cuenta» y acción rápida «Registrar abono».
   - **`SaleResource`:** muestra condición de pago, monto financiado a crédito, vencimiento, abonos aplicados y datos de autorización de exceso de límite si existió.

---

## 5. Tareas

Ordenadas por dependencia y tramos revisables (TDD estricto en dominio/crédito por C18):

- [x] **5b.1 Migraciones, permisos, enums, modelos y políticas base** *(BR-29, BR-30, C9, C14)*
  - Migraciones (`customers` crédito con `credit_limit_usd` nullable, `sales` crédito, `customer_payments`, `customer_payment_allocations`), `PermissionKey` (`sales.credit-sell`, `sales.credit-override`, `receivables.view`, `receivables.collect`), enums, modelos y `CustomerPaymentPolicy` / `SalePolicy`.
  - Tests: permisos y políticas C14, arquitectura C9/C14.
- [x] **5b.2 Crédito en clientes y venta a crédito con límite opcional y autorización** *(BR-29, BR-32, BR-33, C11, C15)* — *depende de 5b.1*
  - `CustomerReceivablesQuery`, `CreditLimitExceededException`, `UpsertCustomerAction` (límite opcional + auditoría C15), `SaleCalculator` y `CreateSaleAction` (crédito total o con pago inicial, bloqueo offline, límite opcional, autorización con `sales.credit-override` + `AuditLog`, cero intereses BR-33).
  - Tests Pest (`BR-29`, `BR-32`, `BR-33`).
- [x] **5b.3 Abonos multimoneda en oficina, aplicación FIFO/específica, anulación y antigüedad** *(BR-30, BR-31, BR-34, BR-35, C9, C11, C12, C15)* — *depende de 5b.2*
  - `RegisterCustomerPaymentAction`, `VoidCustomerPaymentAction`, actualización de `VoidSaleAction` / `ReturnSaleAction` y validación de no afectación a `CashSessionExpectedCalculator`.
  - Tests Pest (`BR-30`, `BR-31`, `BR-34`, `BR-35`).
- [x] **5b.4 Oficina Filament: crédito en clientes, estado de cuenta y reporte por antigüedad** *(BR-29, BR-32, BR-35, C14)* — *depende de 5b.3*
  - Extender `CustomerResource` (`CreateCustomer`, `EditCustomer`), página `ViewCustomerStatement` (registrar/anular abono), página `ReceivablesAgingReport` (`/admin/cuentas-por-cobrar` con los 4 tramos de BR-35) y detalle en `SaleResource`.
  - Tests Pest (`BR-35`, Livewire + permisos C14).
- [x] **5b.5 POS PWA: venta a crédito online y autorización de límite** *(BR-29, BR-32, C5)* — *depende de 5b.2*
  - `StoreSaleRequest`, `SaleController@store`, `CustomerController@receivables`, `PosBootstrapBuilder`, `posTypes.ts`, `posCalculator.ts`, `PosWorkspace.vue` y `SaleReceipt.vue` (selector Contado/Crédito solo online/autorizado, modal «Autorizar exceso de límite», ocultamiento offline).
  - Tests Pest HTTP + Vitest (`tests/js/pos-credit.test.ts`).
- [x] **5b.6 Verificación C18, revisión 4R y cierre de calidad** *(C16, C17, C18, AGENTS §8)* — *depende de 5b.4 y 5b.5*
  - Suite completa (`artisan test`, `composer types:check`, `pint --test`, `pnpm build`, `pnpm test`, arquitectura C6/C9/C14), verificador independiente y review 4R sobre `main..HEAD`, registro de Evidencia en §6 y espera de confirmación del humano (Puerta 2).

---

## 6. Evidencia

- **Tests por BR (`BR-29` a `BR-35`):**
  - **BR-29:** `tests/Feature/Sales/ReceivablesPermissionsTest.php` (`assigns M5b receivables and credit permissions only to administrador`), `tests/Feature/Sales/CreditSalesTest.php` (autorización de cliente con plazo obligatorio y límite opcional, crédito total y con pago inicial, rechazo offline/no autorizado/sin permiso/pago completo), `tests/Feature/Sales/CreditSalesHttpTest.php` (`POST /pos/sales` 201 y 403), `tests/Feature/Sales/ReceivablesFilamentTest.php` (`CustomerResource` crear/editar crédito), `tests/js/pos-credit.test.ts` (Crédito solo con conexión, ocultamiento offline y límite opcional).
  - **BR-30:** `tests/Feature/Sales/CustomerPaymentTest.php` (conversión Bs → USD a la tasa BCV del día del abono guardando `exchange_rate` y `exchange_rate_date`), `tests/Feature/Sales/ReceivablesFilamentTest.php`.
  - **BR-31:** `tests/Feature/Sales/CustomerPaymentTest.php` (abono parcial/total FIFO a la venta más antigua o a venta específica elegida, rechazo si supera el saldo pendiente del cliente, suma exacta C9), `tests/Feature/Sales/ReceivablesFilamentTest.php`.
  - **BR-32:** `tests/Feature/Sales/CreditSalesTest.php` (límite opcional `null`, bloqueo `CreditLimitExceededException` cuando excede límite, aprobación auditada `sales.credit-override` + `AuditLog` C15, alerta de vencido sin bloquear ventas), `tests/Feature/Sales/CreditSalesHttpTest.php` (422 `credit_limit_exceeded` + override 201), `tests/js/pos-credit.test.ts` (botón «Pedir autorización» y modal supervisor).
  - **BR-33:** `tests/Feature/Sales/CreditSalesTest.php` (saldo pendiente tras vencimiento sin intereses ni recargos por mora).
  - **BR-34:** `tests/Feature/Sales/CustomerPaymentTest.php` (abonos registrados en oficina sin alterar `CashSessionExpectedCalculator`).
  - **BR-35:** `tests/Feature/Sales/CustomerPaymentTest.php` (estado de cuenta cronológico y reporte por antigüedad en los 4 tramos exactos `Al día`, `1–15`, `16–30`, `> 30` en `America/Caracas`), `tests/Feature/Sales/ReceivablesFilamentTest.php` (`ViewCustomerStatement`, `ReceivablesAgingReport` y autorización C14).
  - **C9 / C12 / C14 / C15 / BR-22:** `tests/Feature/Settings/UserHistoryForeignKeysTest.php`, `tests/Architecture/{C6NoClientInCodeTest,C9NoFloatTest,C14NoRoleHelpersTest}.php`, `tests/js/pos-credit.test.ts` (`SaleReceipt` sin palabra «factura»).
- **Comandos de verificación (`AGENTS.md` §2, ejecutados tras el último cambio de código `0333a89`):**
  - `./vendor/bin/sail artisan test`: **PASSED** (662 tests, 4049 assertions, PostgreSQL `testing`).
  - `./vendor/bin/sail composer types:check`: **PASSED** (Larastan nivel 6, 0 errors).
  - `./vendor/bin/sail pint --test`: **PASSED**.
  - `./vendor/bin/sail pnpm build`: **PASSED** (637 módulos compilados).
  - `./vendor/bin/sail pnpm test`: **PASSED** (12 archivos, 90 tests Vitest).
  - `grep -ri graterol app/ database/migrations`: **0** coincidencias.
  - **GGA:** omitido explícitamente por instrucción del humano el 2026-12-04 («obvia la verficacion de agg»; el hook fallaba con código 41 por falta de credenciales `gemini` CLI en el entorno).
- **Verificación independiente C18 (revisión ciega dual):**
  - Dos revisores ciegos independientes (`jd-judge-a` y `jd-judge-b`) sobre `main..688824d` confirmaron: (1) orden de bloqueos disjunto `Customer` vs `Sale` en `RegisterCustomerPaymentAction`/`VoidSaleAction`/`ReturnSaleAction`/`VoidCustomerPaymentAction`, (2) N+1 en `CustomerResource::table()`, (3) fracción en Bs cuyo saldo USD redondeaba a `0.00` en `SaleCalculator`, (4) truncamiento potencial a 255 caracteres en `audit_logs.reason` y (5) redondeo por línea de `$0.01` en devolución 100 % de venta a crédito multilínea. Todos corregidos y cubiertos con tests en `0333a89` junto a `UserHistoryForeignKeysTest`.
  - **Recomendación de revisión externa (`gentle-review`):** **SÍ (riesgo alto C18)** — M5b agrega migraciones, saldos por cobrar, autorización de límite y anulaciones.
- **Commits en `feat/m5b-receivables`:**
  - `49be768` `docs(M5b): enmendar BR-29, BR-32 y BR-34 y aprobar ODD de cuentas por cobrar`
  - `a40022d` `feat(M5b): migraciones, permisos, modelos y politicas de cuentas por cobrar [BR-29][C14]`
  - `b99a508` `feat(M5b): ventas a credito con limite opcional y autorizacion auditada [BR-29][BR-32][BR-33]`
  - `34dcf8e` `feat(M5b): abonos multimoneda en oficina, FIFO, anulacion y antiguedad [BR-30][BR-31][BR-34][BR-35]`
  - `406ff9a` `feat(M5b): oficina de cuentas por cobrar, estado de cuenta y antiguedad [BR-32][BR-35]`
  - `688824d` `feat(M5b): venta a credito online y autorizacion de limite en POS PWA [BR-29][BR-32]`
  - `0333a89` `fix(M5b): registrar claves foraneas de usuarios y corregir hallazgos C18`
- **Siguiente paso:** revisión con `gentle-review` y confirmación de cierre del humano (Puerta 2) antes de integrar `feat/m5b-receivables` y retomar M6.

---

## 7. Correcciones de la revisión de cierre (2026-12-04)

La revisión exhaustiva sobre `main..b9e0612` (4 auditorías read-only + lectura directa del orquestador) concluyó **Puerta 2 NO PASA**. La revisión nativa 4R no pudo ejecutarse sobre el rango completo: `review.start` → `lens_context_budget_exceeded` (preflight, sin autoridad creada); el rango se revisará encadenado commit por commit una vez aplicadas estas correcciones.

### 7.1 Hallazgos que originan las tareas

| ID | Severidad | Hallazgo | Evidencia |
|---|---|---|---|
| C-1 | CRITICAL | El USD de la devolución se redondea por línea y la reconciliación contra `credit_amount_usd` está condicionada a `paid_total_ves = 0`, `tax_total_ves = 0`, `igtf = 0` y sin devoluciones previas. Con IVA (caso normal) nunca reconcilia: si Σ líneas USD < pendiente queda un céntimo fantasma permanente y la venta no cierra nunca; si Σ líneas USD > pendiente y la diferencia excede la última línea, el ajuste da negativo y lanza excepción, impidiendo la devolución del 100 %. | `app/Domain/Sales/Actions/ReturnSaleAction.php:138`, `:160-184` |
| W-1 | WARNING | Sin tasa con `effective_at <= fin del día del abono`, cae en `ExchangeRate::current()` y guarda esa tasa posterior como `exchange_rate_date`. Viola BR-30 («la tasa BCV del día del abono»). | `app/Domain/Sales/Actions/RegisterCustomerPaymentAction.php:242-253` |
| W-2 | WARNING | `total_usd` se redondea del total Bs y `credit_amount_usd` del saldo Bs por separado: 1,67 + 1,67 = 3,34 contra `total_usd` 3,33. Viola C9 («la suma de las partes es exactamente el total»). | `app/Domain/Sales/Services/SaleCalculator.php:148`, `:156-158`, `:326` |
| W-3 | WARNING | Con tasa 0 o ausente el preview calcula a 100,00 ficticios mientras el servidor lanza. | `resources/js/lib/posCalculator.ts:160` |
| W-4 | WARNING | `LOCK TABLE … SHARE ROW EXCLUSIVE` sostenido durante todo el checkout serializa los INSERT/UPDATE de `sales` y `customer_payments`; diverge del diseño aprobado (§4.3). | `CreateSaleAction.php:664`, `RegisterCustomerPaymentAction.php:258` |
| W-5 | WARNING | El lock de `Customer` se decide sobre la instancia en memoria y `exists()` de abonos activos corre sin `lockForUpdate`. | `app/Domain/Sales/Actions/VoidSaleAction.php:41-42`, `:60-63` |
| W-6 | WARNING | El endpoint de saldos autoriza con `create` sobre `Sale` (`pos.sell`) en vez de `view` sobre el `Customer`. | `app/Http/Controllers/Sales/CustomerController.php:49-51` |
| W-7 | WARNING | Rutas POS sin throttle y respuestas distinguibles permiten probar contraseñas de supervisores una por request. | `routes/web.php:57-62`, `SaleController@store` |
| W-8 | WARNING (corregido) | `sold_at` viaja en el request y el servidor lo acepta sin acotar (`StoreSaleRequest`: `nullable\|date`), pero el POS lo genera solo con `new Date().toISOString()` al confirmar: no hay campo, picker ni parámetro editable, y Filament no tiene alta/edición de ventas. El riesgo real no es que el cajero elija la fecha, sino que el servidor confía en el reloj del dispositivo y en el campo tal como llega: un reloj desfasado fechas la venta mal, y un request armado fuera de la pantalla permite cualquier fecha. | `PosWorkspace.vue:898,933`, `StoreSaleRequest.php:64`, `CreateSaleAction.php:222-225` |
| W-9 | WARNING | `paid_at` sin offset se interpreta como UTC; un llamador que pase hora de Caracas desplaza 4 h. | `RegisterCustomerPaymentAction.php:76-78` |
| W-10 | WARNING | Ninguna prueba de concurrencia para las cinco Actions que mueven dinero, pese a existir `tests/Concurrency/Harness.php`. | `tests/Feature/Sales/*` |

Sin cambios (verificado limpio): cero `float`/`double` en `app/Domain` y migraciones, cero N+1, cero identificadores internos en texto visible, C14 sin `hasRole`/`Gate::before`/`abort(403)` en `app/`, sin saldo desnormalizado, FIFO exacto con invariante de suma.

### 7.2 Decisiones resueltas en esta ronda

- **[DEC-07]** Autorización del endpoint de saldos del POS. **Resuelta: A** (humano, 2026-12-04). Se autoriza con `view` sobre el `Customer`; el cajero con `pos.sell` conserva exactamente el alcance que tiene hoy y sólo se corrige la semántica C14. No se restringe el vencido a `receivables.view`.
- **[DEC-08]** Estrategia de bloqueo del correlativo. **Resuelta: A** (humano, 2026-12-04). Se alinea el código al diseño aprobado: `pg_advisory_xact_lock` por recurso de correlativo, sin `LOCK TABLE`. Se actualiza la Evidencia de §4.3 si el texto difiere de la implementación final.
- **[DEC-09]** Ventana de sanidad de `sold_at`. **Resuelta: A** (humano, 2026-12-04). Se rechaza `sold_at` futuro (tolerancia de reloj incluida). **Enmendada el 2026-12-04** tras verificarse que el POS no permite editar la fecha: la cota inferior deja de depender del último cierre de caja (rompía la sincronización legítima de una venta hecha sin conexión y sólo era alcanzable armando el request a mano) y pasa a ser una antigüedad máxima de 7 días, que cubre el mismo riesgo de reloj desfasado sin depender del turno de otro cajero.
- **[DEC-10]** Alcance del reintegro en una devolución. **Resuelta: A** (humano, 2026-12-04). La devolución reintegra **base + IVA de la línea**, no sólo `line_subtotal_ves`; una devolución del 100 % de una venta a crédito con IVA cierra la deuda. El IGTF no se reintegra: BR-20 lo tiene `[abierto]` y desactivado por defecto, y el crédito no genera IGTF; si se habilita, esta decisión debe revisarse.
- **[DEC-11]** Devolución total de una venta a crédito con pago inicial. **Resuelta: A** (humano, 2026-12-04). Se reintegra el pago inicial al cliente y se cierra la deuda a crédito; la devolución total deja de lanzar. El reintegro se entrega hoy fuera del sistema y no toca la sesión de caja (ver 7.4); el flujo general de egresos queda diferido al hito de caja.
- **[DEC-12]** Nada hardcodeado en la ventana de sanidad de `sold_at`. **Resuelta: A** (humano, 2026-12-04). La antigüedad máxima y la tolerancia de reloj dejan de ser constantes privadas y pasan a configuración por instalación (C6), con los valores actuales como valor por defecto: 7 días y 5 minutos. Aplica el mismo criterio a cualquier umbral nuevo de esta regla. Límites técnicos (sanidad, no regla de negocio): antigüedad 1..365 días y tolerancia 0..120 minutos; fuera de rango se rechaza al guardar y, si la fila se manipula por fuera, el getter cae al valor por defecto.

### 7.3 Tareas

- [x] **5b.7 Devolución total a crédito sin fuga ni creación de centavos** *(BR-31, C9)* — `ReturnSaleAction`: redondear el USD **una sola vez sobre el total Bs de la devolución** y asignar el residuo a una sola línea, quitando la dependencia de `tax_total_ves`/`igtf`/`paid_total_ves` para reconciliar. Tests RED primero: (a) venta a crédito con IVA y 2 líneas de Bs 3,33 a tasa 233,50 devuelta al 100 % deja `pendingForSale = '0.00'`; (b) 4 líneas de Bs 0,50 a tasa 100,00 devueltas al 100 % no lanzan y dejan pendiente `'0.00'`.
- [x] **5b.8 Tasa del abono sin fallback al presente** *(BR-30, C13)* — `RegisterCustomerPaymentAction`: exigir una tasa con `effective_at <= fin del día (America/Caracas) del abono` y lanzar excepción de dominio si no existe, sin usar `ExchangeRate::current()`; interpretar `paid_at` con zona explícita. Test del caso «no hay tasa para la fecha» y del desplazamiento horario.
- [x] **5b.9 `total_usd` como suma exacta de sus partes** *(C9)* — `SaleCalculator`: garantizar que `Σ pagos USD + credit_amount_usd = total_usd` exactamente, con el residuo en una sola parte. Test con tasa 3,00 y total Bs 10,00 con pago inicial de Bs 5,00.
- [x] **5b.10 Autorización y throttle del POS** *(C14, C5)* — `CustomerController@receivables`: `Gate::authorize('view', $customer)`; throttle en las rutas POS para cortar el oráculo de credenciales. Tests de denegación (usuario sin `pos.sell` y sin `receivables.view`) y de 429.
- [x] **5b.11 Preview del POS sin tasa ficticia** *(C5, C9)* — `posCalculator.ts`: no calcular con 100,00 cuando la tasa falta o es 0; exponer el estado «sin tasa» y cubrirlo en Vitest.
- [x] **5b.12 Disciplina de bloqueos y ventana de `sold_at`** *(C11, C5)* — `pg_advisory_xact_lock` para los correlativos de venta y abono (reemplaza `LOCK TABLE`); `VoidSaleAction` toma el `Customer` desde la fila persistida antes de bloquear la venta y verifica los abonos activos dentro del lock; `CreateSaleAction` rechaza `sold_at` futuro o anterior al último cierre de caja (DEC-09).
- [x] **5b.13 Pruebas de concurrencia de las rutas de dinero** *(C18, C11)* — `tests/Concurrency/`: carrera de límite de crédito entre dos ventas simultáneas y carrera entre abono y anulación de venta, usando el `Harness` existente.

- [x] **5b.14 Devolución reintegra base + IVA de la línea** *(BR-31, BR-24, C9)* — `ReturnSaleAction`: el monto reintegrado por línea incluye su IVA, manteniendo el reparto telescópico de USD de 5b.7 (un solo redondeo sobre el total, residuo en una sola línea). Tests: venta a crédito con IVA devuelta al 100 % deja `pendingForSale = '0.00'`; devolución parcial reintegra la proporción de IVA de la cantidad devuelta.
- [x] **5b.15 Devolución total con pago inicial** *(BR-31, C12, C15)* — `ReturnSaleAction`: una devolución total de una venta a crédito con pago inicial deja de lanzar, reintegra el pago inicial y cierra la deuda, con el alcance de 7.4 (constancia del reintegro en la venta, sin mover caja). Requiere registro del reintegro y su auditoría (C15).
- [x] **5b.16 Ventana de `sold_at` configurable** *(C5, C6, DEC-09, DEC-12)* — la antigüedad máxima y la tolerancia de reloj salen de `CreateSaleAction` y pasan a la configuración existente del proyecto, con 7 días y 5 minutos por defecto; la Action sólo lee. Tests: el valor por defecto conserva el comportamiento actual; un valor distinto cambia el rechazo; un valor inválido no rompe la venta.

Cada tarea cierra con sus pruebas en verde y su tramo en un commit revisable. La Evidencia de §6 se actualiza al final, con los comandos de `AGENTS.md` §2 y la revisión nativa encadenada.

### 7.4 Decisiones pendientes

- **Ninguna pendiente.** **[DEC-11 cerrada]** (humano, 2026-12-04) — reintegro del pago inicial en una devolución total:
  - El efectivo que se le debe al cliente por una parte ya pagada se entrega **hoy fuera del sistema** y **no toca la sesión de caja**: no genera egreso, ni movimiento de caja, ni cambia el esperado del arqueo.
  - **DEC-11 queda cerrada con ese alcance:** 5b.15 sólo deja constancia del reintegro en la venta, con su auditoría (C15), sin mover caja.
  - **Requisito nuevo para el hito de caja:** el flujo general de **egresos** —varios egresos por sesión de caja, cada uno con nota obligatoria y auditoría, válido para cualquier causa— queda diferido a ese hito y no se implementa en M5b.
  - **Consecuencia aceptada:** si el cajero entrega efectivo del cajón, el arqueo de la sesión no lo reflejará hasta que exista ese flujo de egresos. El humano lo aceptó explícitamente.

---

## 8. Evidencia de la corrección (2026-12-04)

### 8.1 Commits

- `beacd1d` `fix(M5b): integridad monetaria en devoluciones y abonos [BR-30][BR-31][C9][C11]`
- `7dbd195` `fix(M5b): autorizacion, throttle y preview de tasa del POS [C5][C14]`
- `081b4af` `fix(M5b): ventana de sold_at y bloqueo de anulacion [C5][C11]`
- `4dea786` `test(M5b): concurrencia en las rutas de dinero [C11][C18]`
- `a1c0054` `docs(M5b): registrar correcciones de la revision de cierre`
- `aa19b36` `fix(M5b): acotar el aviso de tasa y documentar el borde de credito [C5][C9]` (corrección acotada pedida por la revisión nativa)

Quedan **fuera del commit** a propósito: `.gga` (provider cambiado por el humano, rompe el pre-commit de GGA) y `odd/tasks/m6-reports.md` (borrador de M6, fuera de alcance).

### 8.2 Comandos de verificación (`AGENTS.md` §2, sobre el árbol corregido `aa19b36`)

- `./vendor/bin/sail artisan test`: **PASSED** (682 tests, 4221 assertions, PostgreSQL `testing`, incluye `tests/Concurrency`).
- `./vendor/bin/sail composer types:check`: **PASSED** (Larastan nivel 6, 0 errores).
- `./vendor/bin/sail pint --test`: **PASSED**.
- `./vendor/bin/sail pnpm build`: **PASSED**.
- `./vendor/bin/sail pnpm test`: **PASSED** (12 archivos, 96 tests Vitest).
- `tests/Concurrency`: 21 tests en dos corridas consecutivas, sin flakiness observada.
- **GGA:** no corrió. El pre-commit aborta con `Unknown provider: openrouter:deepseek/deepseek-v4.1-flash-1017` por la configuración de `.gga`; el humano autorizó commitear con `--no-verify`.

### 8.3 Revisión nativa 4R (C18)

- Lineage `review-8f2a3c0fbda242ca`, rango `b9e0612..aa19b36`, tier **high** (escalado por el orquestador al ítem 1), 4 lentes (risk, resilience, readability, reliability) + refutador.
- Resultado: `correction_required` con **6 hallazgos bloqueantes** y presupuesto de corrección 200.
- Corrección aplicada y contrato de validación dirigida presentado: `original_criteria.passed = true`, `correction_regression.passed = true`.
- Estado final: **`approved`**, autoridad quemada (`gentle-ai.review-acknowledged/v1`, revisión consumida `sha256:db27004e…`, target `sha256:d0064bfa…`).
- Observaciones de la revisión atendidas: R4-002 (aviso acotado a la falta de tasa), R3-002 (borde de crédito menor a un centavo fijado como comportamiento intencional y con test), R1-001/R3-003/R4-001 (DEC-11 cerrada y §7.4 sin pendientes), R3-001 **refutado** con evidencia (`Money::toNumber(): BcMath\Number`, `Money.php:87-90`).

### 8.4 Corte de revisión y forma de entrega

La rama acumula **7693 líneas autoradas en 14 commits** desde `main`, muy por encima de un tramo revisable de ~400. Antes de publicar hay que **elegir la forma de entrega** (PR encadenado por tramo, con su frontera declarada) — decisión del humano, no del agente.

### 8.5 Puerta 2

- Rango `b9e0612..aa19b36`: revisión 4R de riesgo alto **aprobada** y autoridad quemada.
- Rango `0b2d0f0..5da70ba` (ventana de `sold_at` configurable): el `assess` nativo devolvió `risk: high` / `nativeRisk: high`, `reviewDue: true` con `reviewDueReason: high_risk`, por `executable_change` en `CreateSaleAction.php` y por escalada del orquestador al ítem 3 (contratos que otros ya consumen: `CompanySettings` y la rama compartida de `ManageCompanySettings::save()`).
- **Decisión del humano (2026-12-04):** publicar ese tramo con **assess + verificador independiente**, sin correr la 4R. Es una brecha declarada, no un olvido: el tramo queda con verificación independiente en verde (8/8 claims) y **sin revisión 4R**. Si se quiere cerrar formalmente más adelante, la 4R se corre sobre ese mismo rango ya commiteado.
- Bloqueante de código del hito: **cumplido** para el rango revisado; la suite completa está en verde (693 tests).

**Puerta 2 APROBADA — hito M5b CERRADO el 2026-12-04** por confirmación explícita del humano. El humano seguirá probando el ERP y cualquier hallazgo se tratará como corrección posterior sobre este hito ya cerrado, no como reapertura.

Condiciones al momento del cierre: BR-29 a BR-35 con test en verde (693 tests / 4.252 aserciones), Evidencia registrada en §6 y §8, revisión 4R aprobada en `b9e0612..aa19b36` y verificador independiente en verde para el tramo final.

Brechas declaradas al cierre, no ocultas: el tramo `0b2d0f0..5da70ba` no tiene 4R por decisión del humano (assess high + verificador 8/8); GGA no corrió en ningún tramo; `.gga` y `odd/tasks/m6-reports.md` quedaron fuera de la rama; el PR #17 queda abierto a la espera de la decisión de entrega (§8.4).

**Siguiente paso del roadmap: M6 — reportes.**

### 8.6 Tramo configurable de `sold_at` (DEC-12, tarea 5b.16)

- Mecanismo: la tabla `settings` preexistente vía `CompanySettings` (singleton con memoización por request), validada y auditada por `UpdateSettingsAction`, sembrada por `SettingSeeder` y editable en `ManageCompanySettings`. Sin tabla, config, migración ni dependencia nuevas.
- Claves: `sales.sold_at_max_age_days` (7 por defecto, válido 1..365) y `sales.sold_at_clock_tolerance_minutes` (5 por defecto, válido 0..120).
- Fallback: un valor inválido en la fila devuelve el default y nunca rompe una venta; mismo patrón que `defaultCurrency()` y `scaleEan13Prefix()`.
- Commit: `5da70ba`. Verificación: suite completa 693 tests / 4.252 aserciones, Pint, Larastan 6 y Vitest en verde.
- **Verificador independiente** sobre `0b2d0f0..5da70ba`: 8/8 claims cumplidos, sin bloqueantes. Comprobó de forma adversarial que la rama `is_int()` nueva de `ManageCompanySettings::save()` no cambió la persistencia de ninguno de los otros 15 campos (dump byte-idéntico contra el baseline) y que un valor inválido no escribe ninguna fila.
- Advisories abiertos del verificador: docblock huérfano en `CompanySettings` (cosmético) y el fallback silencioso de una fila manipulada por SQL, que ni registra ni repara.
