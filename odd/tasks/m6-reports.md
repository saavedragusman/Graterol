# M6 — Reportes: ventas, margen por corte, rendimiento e inventario valorizado

> Documento ODD del hito M6. Rama prevista: `feat/m6-reports` (se creará desde `main` tras la aprobación).
> Copia en Engram: `odd/m6-reports/tasks`.
> **Estado: Puerta 1 aprobada el 2026-12-04 con el pedido «arranquemos M6»; en implementación sobre la rama `feat/m6-reports`.**
> Cortes de revisión: 6.0 (fundación, commit `0c78e0c`) y un commit por reporte (6.1 a 6.5), más el cierre de 6.6.

## 1. Fuente

- **Roadmap, M6:** «Reportes: ventas, margen por corte, rendimiento, inventario valorizado» · 8 h · ODD: **directo, uno por reporte** · Hecho cuando: «BR-28 en verde; el dueño los consulta desde el teléfono».
- **Sobre las «8 h» del roadmap:** la estimación horaria es referencial y solo sirve para valorar el precio del trabajo; no limita el alcance. El hito se implementa completo según este documento.
- **Pedido literal del humano (2026-12-04):** «necesito planificar M6 de acuerdo al roadmap y contexto de constitution,business-rules y M-previos generar el borrador para revisarlo y aplicarlo».
- **Constitution:**
  - **C1.** Stack actual sin dependencias nuevas (gráficos con HTML/CSS/SVG nativo y exportación CSV con PHP nativo).
  - **C2.** Código, identificadores, rutas internas y permisos en inglés (`Reports`, `reports.view`); textos de pantalla y documentación interna en español (sin exponer IDs internos `BR-xx`/`DEC-xx`/`C-xx` en textos visibles).
  - **C3 / C4.** Módulo `Reports` en `app/Domain/Reports/` (solo lectura): consultas y agregaciones en `app/Domain/Reports/Queries/` y Actions de lectura/exportación en `app/Domain/Reports/Actions/`; sin escribir tablas de otros módulos y reutilizando `StockBalance` e `InventoryOverview` de `Inventory`.
  - **C5.** Todo cálculo (ventas netas, márgenes, rendimientos, valorización y totales por método) se ejecuta en el servidor.
  - **C6.** Cero datos del piloto en código; moneda por defecto, umbral de desviación y días de vencimiento se leen de `CompanySettings` / `InventoryOverview`.
  - **C9.** Cero `float`/`double` en `app/Domain/Reports/` y `app/Support/`; aritmética exacta con `BcMath\Number`, `Money` (2 dec), `UnitAmount` (4 dec) y `Weight` (3 dec), sin fuga de centavos.
  - **C13.** Cada monto conserva moneda y tasa; fechas guardadas en UTC y filtradas/mostradas en `America/Caracas`.
  - **C14.** Autorización exclusiva por Policy (`ReportPolicy`) y permiso `reports.view` en `PermissionKey`; prohibidos `hasRole()`, `Gate::before` y `abort(403)`.
  - **C15.** No aplica auditoría de mutaciones (M6 es solo lectura).
  - **C16 / C17.** Tests Pest con `BR-28` y pruebas por cada reporte contra PostgreSQL `testing`; Larastan nivel 6, Pint, `pnpm build`, `pnpm test` y GGA en verde.
  - **C18.** Riesgo bajo/medio (solo lectura, sin migraciones de datos ni mutaciones de kardex/caja/fiscal); no requiere review 4R obligatorio.
  - **C19 / C22.** No inventar negocio; el agente no hace push ni merge.
- **Herencia de hitos previos (M0–M5):**
  - **M1:** `CompanySettings` (`defaultCurrency`, `deviationThresholdPercent`), `ExchangeRate::current()`, `PermissionKey`, `RolePermissionSeeder` (el rol `administrador` con `is_system = true` absorbe nuevos permisos con `syncWithoutDetaching`), `EsVeNumberFormatter`, `DisplayTimezone::CARACAS`, `Money` / `UnitAmount`.
  - **M2:** `purchases` y `purchase_lines` con `weight_difference_kg` (BR-06) y costo de lote `batches` (BR-07).
  - **M3:** `butchery_orders` (`input_weight_kg`, `expected_shrinkage_percent`, `actual_shrinkage_kg`, `butcher_id`, `status`, `closed_at`) y `butchery_order_lines` (`cut_product_id`, `expected_yield_percent`, `expected_weight_kg`, `actual_weight_kg`, `reference_price_per_kg`, `allocated_cost`, `deviation_percent`, `output_batch_id`) (BR-08 a BR-13).
  - **M4:** `StockBalance` (`batchesWithTotals`, `listedBatches`, `expiringWithin`, `valueForBatch`) e `InventoryOverview` (`activeBatchCount`, `valueByCurrency`, `expiringCount`, `shrinkageKgThisMonth`, `expiryAlertDays`), más componente Blade `resources/views/filament/inventory/kpi-card.blade.php`.
  - **M5:** `sales` (`total_ves`, `total_usd`, `exempt_subtotal_*`, `taxable_subtotal_*`, `tax_total_*`, `igtf_amount_*`, `total_cost`, `change_*`, `status`, `sold_at`, `has_sync_discrepancy`, `needs_inventory_adjustment`), `sale_lines` (`product_id`, `unit`, `quantity`, `unit_price_usd`, `unit_price_ves`, `line_subtotal_ves`, `line_subtotal_usd`, `cost_total`), `sale_payments` (`payment_method_id`, `currency`, `amount`, `equivalent_ves`, `equivalent_usd`), `sale_returns` y `sale_return_lines`, `CashSessionExpectedCalculator`, y `App\Filament\Pages\Dashboard` dejado explícitamente vacío esperando M6.

---

## 2. Alcance

Texto literal de `docs/business/business-rules.md` y `docs/roadmap.md`:

| Referencia | Texto literal | Qué cubre M6 |
|---|---|---|
| **BR-28** | «Margen por corte = precio de venta − costo asignado (BR-12). El rendimiento real se compara con la plantilla por orden, por materia prima y por carnicero.» | Reporte de **Margen por corte** (precio de venta vs costo asignado) y reporte de **Rendimiento de despiece** con las 3 agrupaciones obligatorias: por orden, por materia prima y por carnicero. |
| **Roadmap M6 — Ventas** | «Reportes: ventas, margen por corte, rendimiento, inventario valorizado» | Reporte de **Ventas** por período: totales en USD y Bs, tickets, kg/piezas vendidas, desglose por alícuota/IVA/IGTF, devoluciones/anulaciones, desglose cobrado por método de pago y tendencia diaria. |
| **Roadmap M6 — Inventario valorizado** | «Reportes: ventas, margen por corte, rendimiento, inventario valorizado» | Reporte gerencial de **Inventario valorizado**: resumen por producto y tipo de producto reutilizando `StockBalance` / `InventoryOverview`, valorización al costo por moneda, lotes activos, vencimientos y mermas del período. |
| **Roadmap M6 — Teléfono** | «BR-28 en verde; el dueño los consulta desde el teléfono» | Diseño responsive móvil-amigable en Filament (tarjetas apilables, filtros compactos y tablas adaptables a 390 px) + portada `Dashboard` (`/admin`) con resumen ejecutivo según `d-dashboard.html`. |

**Transversales reutilizadas (no reimplementadas):** BR-01 (decimales), BR-02 (tasa BCV guardada), BR-03 (`PermissionKey` y roles iniciales), BR-06 (diferencias de pesaje en recepción), BR-11 (umbral de desviación en despiece), BR-12 (costo asignado por valor relativo), BR-14/BR-15/BR-17 (kardex, mermas y saldos negativos), BR-19/BR-21/BR-24/BR-26 (pagos mixtos, vuelto, totales por alícuota y discrepancias offline).

**Fuera de alcance explícito de M6:**
- «Panel móvil del dueño» como aplicación/inicio PWA dedicado aparte (Backlog fase 3 según `docs/roadmap.md:38` y `docs/design.md` §5 `m-inicio.html`).
- Reporte de cuentas por cobrar por antigüedad y estado de cuenta de crédito (BR-29 a BR-35 → **M5b**, ya ejecutado y fusionado en `main`; M6 no lo repite).
- Control o alerta de «quedan N facturas en talonario» dibujado en `d-dashboard.html` / `m-inicio.html` (contradice BR-25; excluido según `docs/design.md` §5).
- Desglose fijo por especie («Pollo 58 % · Res 24 % · Cerdo 18 %») dibujado en `d-dashboard.html` (`ProductCategory` solo tiene `natural_meat`, `charcuteria`, `other`; no se inventan especies).
- Buscador global multi-módulo dibujado en el encabezado de `d-dashboard.html` (no tiene BR).
- Reportes offline en la PWA (`docs/design.md` §4: «Las pantallas que necesitan servidor (reportes, oficina) muestran «Necesita conexión» en lugar de datos viejos»).
- Exportación PDF o librerías externas de gráficos (requerirían dependencias nuevas, C1).

### 2.1 Hallazgos de consistencia entre las fuentes (para revisión del humano)

1. **M5b (Cuentas por cobrar) ya está integrado en `main`:** el hito se cerró y se fusionó (PR #17 desde `feat/m5b-receivables`). De esa base toma M6, y da por existentes, `CustomerReceivablesQuery`, el reporte `ReceivablesAgingReport`, las tres migraciones de crédito y cobranzas del 2026-12-04 (`add_credit_columns_to_customers`, `add_credit_columns_to_sales`, `create_customer_payments_tables`) y `RegisterCustomerPaymentAction`. Los 4 reportes de M6 no las modifican: siguen trabajando sobre compras, despieces, inventario y ventas. Ni el reporte de antigüedad (BR-35) ni el filtro `Contado / Crédito` del Reporte de Ventas forman parte de este alcance.
2. **Moneda del costo en `sale_lines.cost_total`:** `CreateSaleAction` guarda en `sale_lines.cost_total` la suma de `ConsumeStockFefoAction` sin columna propia de moneda. Cuando los lotes nacen en `USD` (moneda por defecto en `CompanySettings`), `cost_total` está en `USD` y se compara directo contra `line_subtotal_usd`. Sin embargo, `batches` admite `currency = 'VES'` (con `batches.exchange_rate` guardado). Para no mezclar monedas silenciosamente (C9/C13), el cálculo de margen debe leer la moneda del lote consumido desde `inventory_movements` (`reference_type = 'sale'`) + `batches.currency` / `batches.exchange_rate` y convertir lotes en `VES` a `USD` con la tasa histórica del lote.
3. **Permiso `reports.view` inexistente:** `PermissionKey` hoy no incluye ningún permiso del módulo `Reports` (C4). Se crea `PermissionKey::ReportsView = 'reports.view'` («Ver reportes», grupo `'Reportes'`) y `ReportPolicy` (C14), asignado automáticamente al rol `administrador` vía `RolePermissionSeeder` sin alterar `cajero` ni `carnicero`.
4. **Diferencia entre `/admin/inventario` (M4) y el Reporte de Inventario valorizado (M6):** M4 ya cubre la pantalla operativa por lote con kardex y registro de merma. El reporte de M6 complementa esa vista con el **resumen gerencial agrupado por producto y tipo de producto** (stock total, costo promedio ponderado, valorizado por moneda, alertas de vencimiento y mermas del período elegido), reutilizando las consultas de `StockBalance` e `InventoryOverview`.
5. **Pendientes marcados en `docs/design.md` §5 para M6:** las variaciones porcentuales contra períodos anteriores (`+12 %`), la bandeja unificada «Requiere atención» y la definición exacta del «Rendimiento por carnicero» fueron marcados explícitamente como `[DEC-PENDIENTE]` en `docs/design.md` §5 y se someten abajo.

---

## 3. Decisiones

Las siguientes decisiones cierran lo no especificado en `docs/business/business-rules.md` y `docs/design.md` §5 antes de escribir la primera línea de código (Puerta 1).

```text
[DEC-01] M6/BR-28, C9, C13 — Cálculo del reporte «Margen por corte», devoluciones y moneda del costo — Resuelta: C, 2026-12-04 (humano).
Contexto: BR-28 define «Margen por corte = precio de venta − costo asignado (BR-12)». En la base de datos existen ventas reales (sale_lines con ingreso sin IVA y costo FEFO consumido, como muestra d-dashboard.html) y también precios de lista vigentes vs último costo de despiece. Además, una venta confirmada puede tener devoluciones parciales (sale_return_lines) o faltante offline sin lote (costo 0,00 con needs_inventory_adjustment = true), y un lote podría haber sido comprado en VES en lugar de USD.
Duda: ¿qué base, alcance de productos y tratamiento de devoluciones/moneda usamos en el reporte «Margen por corte»?
Opciones:
  A) Margen realizado sobre ventas confirmadas del período (neto de IVA, excluyendo anuladas y descontando devoluciones parciales de cantidad, ingreso y costo proporcional), expresado en USD (normalizando lotes en VES a USD con batches.exchange_rate, C13): muestra por producto cantidad vendida, ingreso USD/Bs, precio promedio/kg, costo total USD, costo promedio/kg, margen USD y margen % = (ingreso − costo) / ingreso × 100. Filtro por tipo de producto con «Derivados (cortes)» por defecto y opción «Todos» (incluye reventa y materia prima, como d-dashboard.html). Las líneas con ajuste de inventario pendiente (costo incompleto) se señalan con aviso visual.
  B) Margen teórico únicamente: precio vigente de lista (detal/mayor) − último costo asignado en despiece (BR-12), sin usar ventas.
  C) Igual que A, pero sumando también una pestaña secundaria «Referencia de catálogo» (precio lista detal actual vs último costo asignado de despiece) para evaluar cortes que aún no se han vendido en el período.
Consecuencias: A refleja la rentabilidad real vendida en el período y cuadra con d-dashboard.html. B no muestra cuánto se ganó realmente al vender. C añade valor cuando se cierra un despiece y el dueño quiere verificar si el precio de lista actual cubre el costo nuevo antes de vender, con poco código extra.
Recomendación técnica: C (o A si se prefiere mínimo alcance). La pestaña principal es el margen realizado (A), y la pestaña secundaria de referencia (precio detal vigente vs último costo BR-12) cumple literalmente BR-28 incluso para cortes recién despiezados sin ventas todavía.

Resolución: el reporte abre en la pestaña «Margen realizado», que toma solo ventas confirmadas del período, neto de IVA y sin anuladas, descuenta las devoluciones parciales de cantidad con su ingreso y su costo proporcional, y normaliza a USD los lotes comprados en VES con la tasa de su lote; la pestaña secundaria «Referencia de catálogo» compara el precio detal vigente contra el último costo asignado de despiece (BR-12).
```

```text
[DEC-02] M6/BR-28, BR-11 — Fórmula de rendimiento real vs plantilla por orden, materia prima y carnicero — Resuelta: A, 2026-12-04 (humano).
Contexto: BR-28 exige comparar «el rendimiento real con la plantilla por orden, por materia prima y por carnicero». docs/design.md §5 dejó pendiente cómo expresar el «Rendimiento por carnicero» (d-dashboard.html muestra «96,8 %» como cumplimiento global). En butchery_orders cerradas (excluyendo abiertas y anuladas) tenemos input_weight_kg, expected_shrinkage_percent, actual_shrinkage_kg y, por cada corte, expected_yield_percent, expected_weight_kg, actual_weight_kg y deviation_percent.
Duda: ¿cómo se expresa el porcentaje de rendimiento en las tres vistas (por orden, por materia prima y por carnicero)?
Opciones:
  A) Rendimiento aprovechable sobre entrada: Real % = (Σ kg salida / Σ kg entrada) × 100 comparado con Plantilla % = (Σ kg esperados / Σ kg entrada) × 100 (equivalente a 100 % − merma esperada % en una orden), mostrando Desviación en puntos (Real % − Plantilla %), Merma real (kg y %) y cantidad de cortes que superaron el umbral configurado (BR-11). En las vistas agrupadas por materia prima y por carnicero se pondera siempre por kg de entrada (C9), con desglose por corte al desplegar/consultar.
  B) Índice de cumplimiento relativo sobre lo esperado: Cumplimiento % = (Σ kg salida / Σ kg esperados) × 100 (donde 100 % significa igualar la plantilla, como el «96,8 %» ilustrativo de d-dashboard.html).
Consecuencias: A usa el mismo lenguaje que la plantilla de despiece (BR-08) y las desviaciones en puntos (BR-11), y deja visible la merma real. B puede confundirse con % de carne aprovechable (un 98 % de cumplimiento sobre una plantilla de 80 % es en realidad 78,4 % de rendimiento sobre entrada).
Recomendación técnica: A. Es la métrica estándar de carnicería, coincide con los campos ya guardados en M3 y evita confusiones entre % de rendimiento y % de cumplimiento.

Resolución: el rendimiento se expresa sobre la entrada (kg de salida / kg de entrada) contra la plantilla, con la desviación en puntos, la merma real y el conteo de cortes sobre el umbral (BR-11), y las vistas por materia prima y por carnicero se ponderan por kg de entrada.
```

```text
[DEC-03] M6/BR-06, BR-11, BR-21, BR-28 — Contenido del Dashboard (/admin) y pendientes de d-dashboard.html — Resuelta: A, 2026-12-04 (humano).
Contexto: app/Filament/Pages/Dashboard.php está vacío esperando M6. docs/design.md §5 dejó como [DEC-PENDIENTE] en d-dashboard.html / m-inicio.html: (1) las píldoras de variación contra períodos anteriores («+12 %», «+1,2 pts vs semana pasada») y (2) la bandeja unificada «Requiere atención».
Duda: ¿qué bloques incluimos en el Dashboard de oficina (/admin)?
Opciones:
  A) Dashboard completo según d-dashboard.html (solo para usuarios con reports.view; los demás roles ven saludo y accesos rápidos de su rol): 4 KPIs (Ventas de hoy USD/Bs + tickets, Margen bruto últimos 7 días, Kg vendidos hoy, Inventario valorizado + lotes activos), gráfico de barras de ventas últimos 14 días (selector USD / Bs / Kg), tabla resumida «Margen por corte · últimos 7 días», bloque «Cobrado por método · hoy», bloque «Rendimiento por carnicero · últimos 30 días» y bandeja «Requiere atención» con alertas reales ya respaldadas por BR (lotes por vencer/vencidos M4, despieces con cortes sobre el umbral BR-11 en los últimos 7 días, recepciones con diferencia de peso BR-06 en los últimos 7 días, y ventas con ajuste de stock/discrepancia offline M5; sin conteo de talonario por BR-25). SIN píldoras de variación vs período anterior.
  B) Igual que A, incluyendo píldoras de variación porcentual (Ventas de hoy vs ayer en Caracas; Margen últimos 7 días vs 7 días previos) solo cuando el período base tiene ventas > 0.
  C) Dashboard mínimo: solo los 4 KPIs y accesos directos a los 4 reportes (sin gráfico ni bandeja de alertas).
Consecuencias: A entrega toda la utilidad de d-dashboard.html sin ruido ni comparaciones engañosas en días feriados/cerrados. B añade las píldoras de variación cuando hay histórico. C reduce el trabajo pero deja vacía la experiencia visual de d-dashboard.html.
Recomendación técnica: A. Cubre todo el valor operativo y gerencial de d-dashboard.html con datos 100 % reales y sin introducir comparaciones arbitrarias.

Resolución: el Dashboard se implementa completo según el mockup, sin píldoras de variación contra períodos anteriores, y sus bloques ejecutivos solo se muestran a los usuarios con permiso de reportes.
```

```text
[DEC-04] M6 — Superficie móvil para el dueño y exportación CSV — Resuelta: A, 2026-12-04 (humano).
Contexto: El roadmap cierra M6 cuando «BR-28 en verde; el dueño los consulta desde el teléfono», mientras «panel móvil del dueño» es Backlog fase 3. docs/design.md §5 indica que en M6 los datos salen como reportes responsive. Además, en el repo ya existe exportación CSV nativa en productos (0 dependencias).
Duda: (1) ¿Confirmamos que los 4 reportes y el Dashboard viven en Filament (/admin) optimizados para móvil (390 px), sin duplicar páginas en Vue/Inertia? (2) ¿Agregamos botón «Exportar CSV» en los 4 reportes?
Opciones:
  A) (1) Todo en Filament responsive (tarjetas KPI apilables, filtros compactos y tablas adaptadas a móvil, con aviso de «Necesita conexión» del navegador/SW cuando no hay red); (2) Sí, botón «Exportar CSV» nativo (UTF-8 con BOM, 0 dependencias) en los 4 reportes.
  B) (1) Todo en Filament responsive; (2) Sin exportación CSV.
  C) Crear además pantallas Vue dedicadas en /reports para móvil.
Consecuencias: C duplica mantenimiento y adelanta alcance del backlog («panel móvil del dueño»). A resuelve la consulta móvil del dueño y entrega exportación lista para Excel/contador sin agregar dependencias (C1).
Recomendación técnica: A.

Resolución: los 4 reportes y el Dashboard viven solo en Filament, responsive a 390 px y sin pantallas Vue duplicadas, y los 4 reportes incorporan el botón «Exportar CSV» nativo.
```

```text
[DEC-05] M6/BR-19, BR-21, BR-24 — Criterio del Reporte de Ventas (devoluciones y cobrado por método) — Resuelta: A, 2026-12-04 (humano).
Contexto: En M5 existen ventas confirmadas, ventas anuladas (status = voided), devoluciones parciales o totales (sale_returns) y pagos mixtos con vuelto en otra moneda (sales.change_*).
Duda: ¿cómo consolida el Reporte de Ventas las devoluciones y el desglose «Cobrado por método»?
Opciones:
  A) Excluir ventas anuladas de los totales (mostrar solo contador informativo de anuladas del período); mostrar Ventas brutas, Devoluciones y Ventas netas (brutas − devoluciones) en USD y Bs; en «Cobrado por método» mostrar el neto en caja por método (Σ pagos recibidos − Σ vueltos entregados, igual que el cierre de caja BR-21) en la moneda propia del método y su equivalente USD/Bs. Presets de período: Hoy, Últimos 7 días, Este mes, Rango personalizado (en America/Caracas, C13).
  B) Mostrar únicamente ventas confirmadas brutas (sin descontar devoluciones) y pagos recibidos sin restar vueltos.
Consecuencias: B genera diferencias entre el Reporte de Ventas y el Cierre de Caja (BR-21) cuando hubo vueltos en otra moneda o devoluciones. A mantiene consistencia exacta con caja y control gerencial.
Recomendación técnica: A.

Resolución: las ventas anuladas quedan fuera de los totales y solo se informan como contador, las devoluciones se descuentan y «Cobrado por método» muestra el neto real en caja (pagos menos vueltos), igual que el cierre de caja de BR-21.
```

```text
[DEC-06] M6 — Criterio de «Inventario valorizado» — Resuelta: A, 2026-12-04 (humano).
Contexto: ninguna BR definía este reporte, sólo el nombre en el roadmap.
Resolución: se valúa al costo de los lotes vivos, es decir el stock restante de cada lote por su costo unitario, cada lote en su moneda y normalizado a USD con la tasa con la que se compró (C13), consistente con el consumo FEFO de BR-14. Base ya existente: InventoryOverview::valueByCurrency(). Agrupación por tipo de producto (derivados, reventa, materia prima).
```

```text
[DEC-07] M6 — Dependencias y gráficos — Resuelta: A, 2026-12-04 (humano).
Resolución: cero dependencias nuevas (C1). Los gráficos se generan como SVG en Blade, sin librería de charting, y la única exportación es CSV nativo con BOM UTF-8 siguiendo el precedente de ExportProductsToCsvAction. Nada de PDF ni Excel.
```

```text
[DEC-08] M6/BR-28, BR-21 — Período de las devoluciones en los reportes — Resuelta: C, 2026-12-04 (humano).
Contexto: ninguna BR fija a qué período pertenece una devolución y la decisión anterior (DEC-05 A) sólo decía «devoluciones descontadas» sin fijar el período. En M5 la devolución guarda su propia fecha (sale_returns.returned_at) y referencia la venta que la originó (sale_return_lines.sale_line_id), y una venta puede devolverse total o parcialmente en un mes posterior al de la venta; BR-21, en cambio, exige que el Reporte de Ventas cuadre con el cierre de caja, que registra el dinero devuelto el día en que se devolvió.
Duda: ¿con qué fecha entra una devolución en cada reporte?
Resolución: criterio por reporte (opción C). El reporte de **margen por corte** atribuye siempre cada devolución a la venta que la originó, sin importar cuándo se devolvió: el margen del período mide la rentabilidad de lo vendido en ese período, ya neto de lo que se devolvió después. El **reporte de ventas** cuenta las devoluciones por su propia fecha (las del período) y agrega una línea separada de «devoluciones de ventas de períodos anteriores», de modo que sus totales cuadran con la caja sin que un mes cerrado cambie retroactivamente.
```

---

## 4. Diseño técnico

### 4.1 Base de datos y migraciones
- **0 migraciones nuevas.** Todos los datos necesarios ya están persistidos e indexados en `sales`, `sale_lines`, `sale_payments`, `sale_returns`, `sale_return_lines`, `butchery_orders`, `butchery_order_lines`, `butchery_templates`, `batches`, `inventory_movements`, `purchases`, `purchase_lines`, `products` y `payment_methods`.
- Al no tocar esquema ni datos existentes, M6 mantiene riesgo bajo/medio fuera de C18.

### 4.2 Permisos y Políticas (C14)
- **Permiso:** agregar `PermissionKey::ReportsView = 'reports.view'` en `app/Domain/Settings/PermissionKey.php`:
  - `label()`: `'Ver reportes'`
  - `module()`: `'Reportes'`
- **Seeder:** `RolePermissionSeeder` ya ejecuta `syncWithoutDetaching` de todos los permisos al rol `administrador` (`is_system = true`), sin tocar `cajero` ni `carnicero`.
- **Policy:**
  - `app/Domain/Reports/Report.php` (clase marcador de dominio, sin tabla).
  - `app/Domain/Reports/Policies/ReportPolicy.php` con método `viewAny(User $user): bool` delegando en `$user->hasPermission(PermissionKey::ReportsView->value)`.
  - Registro en `AppServiceProvider::boot()`: `Gate::policy(Report::class, ReportPolicy::class)`.
- **Autorización en páginas:**
  - Las 4 páginas de reportes implementan `canAccess(): bool => Gate::allows('viewAny', Report::class)`.
  - `Dashboard` sigue accesible a todo usuario autenticado del panel, pero los bloques ejecutivos/reportes solo se renderizan cuando `Gate::allows('viewAny', Report::class)` (los demás roles ven saludo + accesos rápidos permitidos por sus propias Policies).

### 4.3 Módulo `app/Domain/Reports` (C3, C4, C5, C9, C13)
Todo cálculo usa `BcMath\Number`, `Money`, `UnitAmount` y `DecimalScale` (cero `float`/`double`, vigilado por `tests/Architecture/C9NoFloatTest.php`). Toda ventana de fechas se construye en `DisplayTimezone::CARACAS` (`startOfDay()` / `endOfDay()` o límite exclusivo `[from, to)`) y se convierte a `UTC` antes de consultar PostgreSQL (C13).

```text
app/Domain/Reports/
├── Report.php
├── Policies/
│   └── ReportPolicy.php
├── Data/
│   └── DateRange.php                          # Rango inclusivo en America/Caracas -> límites UTC [fromUtc, toExclusiveUtc)
├── Queries/
│   ├── SalesReportQuery.php                   # Reporte 1: KPIs, serie diaria (USD/Bs/Kg), alícuotas/IVA/IGTF, cobrado neto por método, tabla de ventas
│   ├── CutMarginReportQuery.php               # Reporte 2 (BR-28, DEC-01 C): pestaña «Margen realizado» — margen por corte/producto sobre ventas confirmadas del período
│   ├── CatalogReferenceMarginQuery.php        # Reporte 2 (BR-28, DEC-01 C): pestaña «Referencia de catálogo» — precio detal vigente vs último costo asignado de despiece
│   ├── ButcheryYieldReportQuery.php           # Reporte 3 (BR-28): rendimiento real vs plantilla por orden, por materia prima y por carnicero
│   ├── ValuedInventoryReportQuery.php         # Reporte 4: inventario valorizado por producto y tipo + mermas del período (reutiliza StockBalance e InventoryOverview)
│   └── DashboardSummaryQuery.php              # Resumen ejecutivo y alertas reales (BR-06, BR-11, BR-14/17, BR-26) para Dashboard (/admin)
└── Actions/
    └── ExportReportToCsvAction.php            # Exportación CSV UTF-8 con BOM y formato es-VE (0 dependencias, DEC-04 A)
```

**Detalles clave de cálculo (C9 / C13):**
1. **`SalesReportQuery`:**
   - Filtra `sales.sold_at >= fromUtc AND sales.sold_at < toExclusiveUtc` y `sales.status = 'confirmed'`. Cuenta aparte `status = 'voided'` en el rango.
   - Devoluciones (DEC-08): se cuentan por su propia fecha, `sale_returns.returned_at` en `[fromUtc, toExclusiveUtc)` (índice existente `sale_returns(sale_id, returned_at)`), y se separan en dos líneas: **«Devoluciones de ventas del período»** (la venta original tiene `sold_at` dentro del período) y **«Devoluciones de ventas de períodos anteriores»** (la venta original tiene `sold_at < fromUtc`). `Ventas netas = Ventas brutas del período − Devoluciones de ventas del período`, así un mes ya cerrado no cambia retroactivamente; la línea de períodos anteriores se informa aparte y explica el dinero devuelto del período. Σ de ambas líneas = devoluciones registradas en el período, que es la cifra que cuadra con el cierre de caja (BR-21). Los montos salen de `sale_returns.total_ves` / `total_usd` y de `sale_return_lines.amount_ves` / `amount_usd`. Las devoluciones de ventas anuladas no existen: `ReturnSaleAction` rechaza devolver una venta anulada.
   - Cobrado por método: `Σ sale_payments.amount` de ventas confirmadas del período menos `Σ sales.change_amount` donde `change_payment_method_id` coincide, calculando tanto en moneda nativa del método como su equivalente USD/Bs (`equivalent_usd` / `equivalent_ves` menos `change_equivalent_usd` / `change_equivalent_ves`).
   - Serie diaria: agrupa por fecha en `America/Caracas` (`AT TIME ZONE 'America/Caracas'`) rellenando días sin ventas con `0.00` / `0.000` para barras continuas.
2. **`CutMarginReportQuery` (BR-28):**
   - Costo en USD por línea de venta: si el producto consumió lotes en `USD`, coincide exactamente con `sale_lines.cost_total`; si algún movimiento `sale_out` consumió un lote con `batches.currency = 'VES'`, convierte `abs(inventory_movements.total_cost)` a USD dividiendo por `batches.exchange_rate` (half-up, C9/C13). Así nunca se restan bolívares de dólares.
   - Ingreso de cada línea: `line_subtotal_usd` (neto de IVA, pues el IVA no es margen) y `line_subtotal_ves`.
   - Devoluciones (DEC-08): cada devolución se atribuye a la venta que la originó, **sin filtrar por `sale_returns.returned_at`**: una venta confirmada del período queda neta de todo lo que se le devolvió, aunque la devolución se haya registrado en un mes posterior. Se restan `sale_return_lines.quantity` y el costo proporcional (`cost_total × returned_qty / quantity`, exacto cuando se devolvió el 100 % de la línea, C9).
   - Ingreso devuelto neto de IVA (DEC-01): `sale_return_lines.amount_usd` / `amount_ves` incluyen la cuota de IVA reintegrada (DEC-10) y el ingreso del margen es neto de IVA, por lo que el ingreso devuelto se toma de la base de la venta: `line_subtotal_usd × returned_qty / quantity` (y su equivalente en `line_subtotal_ves`), con el mismo redondeo telescópico de C9 —el residuo cae en la última devolución de la línea—, de modo que devolver el 100 % resta exactamente `line_subtotal_usd` y Σ devoluciones no gana ni pierde centavos.
   - `margin_usd = net_revenue_usd − net_cost_usd`; `margin_percent = (margin_usd / net_revenue_usd) × 100` redondeado a 2 decimales (null / `—` si `net_revenue_usd == 0`).
   - `avg_price_per_unit_usd = net_revenue_usd / net_quantity` (4 dec) y `avg_cost_per_unit_usd = net_cost_usd / net_quantity` (4 dec).
   - Marca `has_incomplete_cost = true` si alguna venta del corte tuvo `needs_inventory_adjustment = true` (costo 0 por faltante offline sin lote).
   - **Pestaña «Referencia de catálogo» (DEC-01 C) — `CatalogReferenceMarginQuery`,** solo lectura, sin ventas ni devoluciones: sirve para verificar si el precio de lista actual cubre el costo del último despiece, incluso en cortes que todavía no se vendieron en el período.
     - Universo: `products.active = true` con el mismo filtro de tipo de producto de la pestaña realizada («Derivados (cortes)» por defecto, «Todos» opcional); una fila por producto.
     - **Precio de venta vigente:** fila de `product_prices` con `price_list = 'detail'` (BR-04), leída como `Product::priceFor(PriceList::Detail::value)`. La tabla tiene `unique (product_id, price_list)` y **no tiene columnas de vigencia**: existe una sola fila por lista y su valor es el vigente (se reescribe con `SetProductPriceAction`, que no guarda histórico). Se toman `amount` (`UnitAmount`, 4 decimales) y `currency` (VES o USD; `SetProductPriceAction` usa `CompanySettings::defaultCurrency()` cuando la pantalla no indica otra). Si el producto no tiene precio detal, la fila se muestra con «—» y no entra en los totales; no se asume precio 0.
     - **Normalización a USD del precio (C13):** si `currency = 'USD'` el precio ya está en USD; si es `'VES'` se divide por `ExchangeRate::current()->rate` (BR-02, la tasa vigente al consultar), la misma operación VES → USD de `SaleCalculator`. `product_prices` no guarda tasa propia, así que un precio fijado en VES no tiene tasa histórica y solo puede mostrarse a la tasa vigente.
     - **Último costo asignado (BR-12):** última línea de despiece cerrada del producto: `butchery_order_lines` unida a `butchery_orders` con `status = 'closed'` (deja fuera abiertas y anuladas), `actual_weight_kg > 0`, ordenada por `butchery_orders.closed_at DESC, butchery_order_lines.id DESC`. Costo por unidad = `allocated_cost / actual_weight_kg` (`UnitAmount`, 4 decimales).
     - **Moneda y tasa de ese costo:** `allocated_cost` es un monto de 2 decimales **sin columna de moneda**; la moneda y la tasa son las de su lote de salida, que el cierre crea copiando las del lote de entrada: `butchery_order_lines.output_batch_id → batches.currency` / `batches.exchange_rate` (`CreateLotFromButcheryOutputAction`). Si ese lote está en VES, el costo se divide por `batches.exchange_rate` para expresarlo en USD (C13). Las líneas con `actual_weight_kg = 0` quedan con `allocated_cost = 0.00` y sin lote de salida, y se excluyen: no hay costo por unidad que mostrar. Si el producto no tiene ninguna línea cerrada con peso real, la fila muestra «—» y no se asume costo 0.
     - `butchery_order_lines.reference_price_per_kg` guarda el precio detal **congelado al cierre** de esa orden (unidad de 4 decimales, sin moneda propia); no es la fuente del precio vigente y no se usa en esta pestaña.
     - **Columnas:** producto, unidad, tipo, precio detal vigente con su moneda original, precio detal en USD, último costo asignado en USD, margen de referencia USD = precio vigente USD − último costo USD, margen de referencia % (null / «—» si el precio es 0), fecha de cierre de la orden que aportó el costo (trazabilidad) y marca cuando falta el precio o el costo.
3. **`ButcheryYieldReportQuery` (BR-28):**
   - Considera únicamente `butchery_orders.status = 'closed'` con `closed_at` dentro del rango `[fromUtc, toExclusiveUtc)`.
   - **Por orden:** código, fecha cierre (Caracas), materia prima (`template.rawMaterial` / `batch.product`), carnicero, `input_weight_kg`, `total_output_kg`, `actual_shrinkage_kg`, `actual_yield_percent`, `expected_yield_percent` (`100 − expected_shrinkage_percent`), `deviation_points`, cantidad de cortes fuera del umbral BR-11 (`|line.deviation_percent| > threshold`), y detalle expandible de cada corte (`expected_yield_percent`, `actual_yield_percent`, `expected_weight_kg`, `actual_weight_kg`, `deviation_percent`, `allocated_cost`).
   - **Por materia prima:** agrupa por `butchery_templates.raw_material_product_id`, ponderado por `Σ input_weight_kg` (órdenes, kg entrada, kg salida, merma real kg/%, rendimiento real %, rendimiento plantilla %, desviación en pts, órdenes con alerta BR-11), con **desglose por corte al desplegar o consultar la materia prima** (DEC-02).
   - **Por carnicero:** agrupa por `butchery_orders.butcher_id`, ponderado por `Σ input_weight_kg` (órdenes, kg entrada, kg salida, merma real kg/%, rendimiento real %, rendimiento plantilla %, desviación en pts, órdenes con alerta BR-11), con **desglose por corte al desplegar o consultar el carnicero** (DEC-02).
   - **Desglose por corte en las tres vistas (DEC-02):** en «por orden» es una fila por corte de esa orden; en «por materia prima» y en «por carnicero» es la misma tabla consolidada sobre las órdenes del grupo, con una fila por `cut_product_id` y las mismas columnas: kg esperados (`Σ expected_weight_kg`), kg reales (`Σ actual_weight_kg`), rendimiento real % = `Σ actual_weight_kg / Σ input_weight_kg × 100`, rendimiento plantilla % = `Σ expected_weight_kg / Σ input_weight_kg × 100` (la base es la entrada de las órdenes del grupo, no la salida, para no cambiar la métrica de DEC-02), desviación en puntos = real − plantilla (coincide con `butchery_order_lines.deviation_percent`, BR-11), participación del corte en el grupo (`Σ actual_weight_kg / Σ kg de salida del grupo`) y marca cuando `|deviation_percent|` superó el umbral configurado (BR-11). Todo se pondera por kg de entrada y con aritmética exacta (C9).
4. **`ValuedInventoryReportQuery` (DEC-06):**
   - Reutiliza `StockBalance::batchesWithTotals()` e `InventoryOverview` (sin duplicar la fórmula de saldo ni valorización C9). El valor de cada lote es el mismo que ya suma `InventoryOverview::valueByCurrency()`: `batches.total_cost + balances.value_adjustment`, en `batches.currency`.
   - Agrupa lotes con saldo `> 0` (y reporta aparte saldos negativos BR-17 si los hay) por **producto** y **moneda del lote**: producto, tipo (`ProductType`: materia prima / derivado / reventa), unidad (`kg / pieza`), lotes activos, stock total, costo promedio ponderado (`valor_total / stock_total`, 4 dec), valor total en su moneda, cantidad de lotes por vencer y vencidos.
   - **Normalización a USD (DEC-06, C13):** cada lote se valúa primero en su moneda y luego se normaliza a USD con la **tasa con la que se compró el lote**, `batches.exchange_rate` (el lote de salida de un despiece hereda la tasa del lote de entrada): si `batches.currency = 'USD'` el monto ya está en USD; si es `'VES'` se divide por `batches.exchange_rate`, igual que la conversión VES → USD de `SaleCalculator`. Un lote en VES sin `exchange_rate` **no se normaliza**: se informa en su moneda y la fila queda marcada; no se asume una tasa.
   - El reporte muestra las dos cifras: el valor por moneda del lote (desglose USD / VES tal como está guardado en `InventoryOverview::valueByCurrency()`) y el valor total normalizado a USD; el costo promedio ponderado por producto se calcula sobre el valor normalizado a USD.
   - **Agrupación por tipo de producto (DEC-06):** resumen por `products.product_type` — derivados, reventa y materia prima — con stock, valor por moneda y valor normalizado a USD, más el detalle por producto dentro de cada tipo, según el `SegmentedControl` `Todos / Materia prima / Derivado / Reventa` de §4.4.
   - Incluye el resumen de **mermas del período seleccionado** (por tipo de merma BR-15: deshidratación, rebanado, vencimiento/decomiso, ajuste por conteo negativo, en kg y valor al costo por moneda, más su equivalente normalizado a USD).

### 4.4 Pantallas Filament (oficina + responsive móvil) y trazabilidad con `docs/design.md`

| Pantalla / Ruta | Referencia `docs/design/screens/` | Componentes de `docs/design.md` §3 | Autorización |
|---|---|---|---|
| `Dashboard` (`/admin`) | `d-dashboard.html` (y densidad móvil de `m-inicio.html`) | `KpiCard` (incluye variante `hero` sobre `brand`), `SegmentedControl` (USD/Bs/Kg), `ProgressBar` / `StackedBar`, `ListRow`, `StatusBadge`, `MoneyAmount` | Autenticado; widgets ejecutivos solo con `reports.view` |
| `SalesReport` (`/admin/reportes/ventas`) | `d-dashboard.html` + `m-inicio.html` | `KpiCard` (`hero` + estándar), `SegmentedControl` (presets de fecha y moneda gráfico), `StackedBar` (cobrado por método), `MoneyAmount`, `StatusBadge` | `reports.view` |
| `CutMarginReport` (`/admin/reportes/margen-por-corte`) | `d-dashboard.html` (sección «Margen por corte») | `KpiCard`, pestañas «Margen realizado» / «Referencia de catálogo», `SegmentedControl` (filtro tipo producto), `ProgressBar` (barra de margen), `StatusBadge` (alerta costo incompleto), `MoneyAmount` | `reports.view` |
| `ButcheryYieldReport` (`/admin/reportes/rendimiento`) | `d-dashboard.html` (sección «Rendimiento») + `m-despiece.html` | `KpiCard`, `SegmentedControl` (Por orden / Por materia prima / Por carnicero), `DeviationIndicator`, `StatusBadge` | `reports.view` |
| `ValuedInventoryReport` (`/admin/reportes/inventario-valorizado`) | `d-inventario.html` + `d-dashboard.html` | `KpiCard`, `SegmentedControl` (Todos / Materia prima / Derivado / Reventa), `StatusBadge`, `MoneyAmount` | `reports.view` |

**Reglas de diseño móvil-responsive (`docs/design.md` §2 y §2.5):**
- Todos los colores, tipografías (`Baloo 2` display, `Figtree` interfaz, `tabular-nums`) y radios salen de los tokens de `resources/css/app.css` y `resources/css/filament/admin/theme.css` (cero hex sueltos ni estilos en línea; soporte modo claro y modo oscuro de oficina).
- Reutilizar/promover `resources/views/filament/inventory/kpi-card.blade.php` a un componente Blade compartido `resources/views/components/office/kpi-card.blade.php` (añadiendo variante `hero` en `bg-brand text-white` según `docs/design.md` §3) y componentes Blade pequeños (`stacked-bar`, `deviation-badge`) para evitar duplicación.
- En pantallas pequeñas (`< 640px`, 390 px):
  - KPIs en 1 columna (o 2 columnas compactas para contadores).
  - Presets de fecha en botones táctiles `min-h-10` con wrap limpio.
  - Tablas con `overflow-x-auto` y columnas prioritarias visibles sin romper el layout, o tarjetas apiladas en `sm:hidden` donde aporte mayor legibilidad al dueño desde el teléfono.
- Gráficos de barras (ventas 14 días / tendencia del período) y barras apiladas construidos en Blade + Tailwind + `role="img"` con `aria-label` descriptivo (`docs/design.md` §4 Accesibilidad) — 0 dependencias JS nuevas (C1).
- Sin conexión en `/admin`: el Service Worker existente (`public/sw.js`) ya sirve network-only fuera de `/pos`; verificaremos que muestre el aviso claro de «Necesita conexión» y nunca datos viejos (`docs/design.md` §2.5 y §4).

---

## 5. Tareas

Organizadas según `docs/roadmap.md` (**directo, uno por reporte**) en tramos revisables y con pruebas en verde antes de cada commit:

- [x] **6.0 Fundación de `Reports` y autorización** *(C3, C4, C14, BR-03)* — **Hecho:** commit `0c78e0c`.
  - Agregar `PermissionKey::ReportsView` (`reports.view`), verificar `RolePermissionSeeder`, crear `Report`, `ReportPolicy`, registro en `AppServiceProvider`, `DateRange` (Caracas → UTC), componentes Blade compartidos de reportes y `ExportReportToCsvAction` (DEC-04 A).
  - Tests: política `ReportPolicy` (admin sí, cajero y carnicero no, sin permiso no), `DateRange` en `America/Caracas` (incluyendo cambio de día UTC vs Caracas), arquitectura C9/C14 en verde.
- [x] **6.1 Reporte 1: Ventas** *(BR-01, BR-02, BR-19, BR-21, BR-24, C9, C13)* — **Hecho:** commit `8f0af3d` (depende de 6.0).
  - Implementar `SalesReportQuery` + página Filament `SalesReport` (`/admin/reportes/ventas`, responsive móvil) + exportación CSV (DEC-04 A).
  - Tests Pest: ventas confirmadas vs anuladas excluidas, devoluciones contadas por su propio `returned_at` y separadas en «del período» y «de períodos anteriores», con `Ventas netas = brutas − devoluciones de ventas del período` (DEC-05, DEC-08) y sin mover un mes ya cerrado, cobrado neto por método con pagos mixtos y vuelto en otra moneda (cuadrando con `CashSessionExpectedCalculator`), serie diaria en zona `America/Caracas`, alícuotas/IVA/IGTF, acceso autorizado/denegado y render Livewire.
- [x] **6.2 Reporte 2: Margen por corte** *(BR-28, BR-12, BR-13, C9, C13)* — **Hecho:** commit `e82f508` (depende de 6.0).
  - Implementar `CutMarginReportQuery` + página Filament `CutMarginReport` (`/admin/reportes/margen-por-corte`, responsive móvil) con la pestaña «Margen realizado» + exportación CSV (DEC-04 A).
  - Tests Pest con ID `BR-28`: margen por corte usando el caso dorado de BR-13 (costo asignado BR-12 vs precio de venta neto de IVA), devoluciones parciales atribuidas a la venta que las originó aunque se registren en un mes posterior y con ingreso devuelto neto de IVA (DEC-01, DEC-08), lote en VES convertido a USD sin mezclar monedas, marca de costo incompleto en venta offline sin lote, filtro por tipo de producto y acceso por Policy.
- [x] **6.2.1 Reporte 2b: pestaña «Referencia de catálogo»** *(BR-28, BR-04, BR-12, BR-02, C9, C13)* — **Hecho:** commit `e82f508` (depende de 6.2).
  - Implementar `CatalogReferenceMarginQuery` y la segunda pestaña de `CutMarginReport`: precio detal vigente (`product_prices`, `price_list = 'detail'`) contra el último costo asignado de despiece (`butchery_order_lines.allocated_cost` de la última orden cerrada con peso real, normalizado con la moneda y la tasa de su lote de salida) + exportación CSV (DEC-04 A).
  - Tests Pest con ID `BR-28`: último costo tomado de la orden cerrada más reciente (nunca de una abierta o anulada), costo de lote en VES convertido a USD con `batches.exchange_rate`, precio en VES normalizado con `ExchangeRate::current()`, producto sin precio detal o sin despiece cerrado mostrado como «—» sin asumir costo 0, y acceso por Policy.
- [x] **6.3 Reporte 3: Rendimiento de despiece** *(BR-28, BR-08, BR-10, BR-11, C9)* — **Hecho:** commit `a6266bc` (depende de 6.0).
  - Implementar `ButcheryYieldReportQuery` + página Filament `ButcheryYieldReport` (`/admin/reportes/rendimiento`, responsive móvil) con las 3 vistas: **por orden**, **por materia prima** y **por carnicero**, cada una con su desglose por corte (DEC-02) + exportación CSV (DEC-04 A).
  - Tests Pest con ID `BR-28`: comparación real vs plantilla en las 3 agrupaciones (excluyendo órdenes abiertas y anuladas), ponderación exacta por kg de entrada (C9), desglose por corte consolidado en las vistas por materia prima y por carnicero, conteo y señalización de desviaciones sobre el umbral configurable (BR-11), y acceso por Policy.
- [x] **6.4 Reporte 4: Inventario valorizado** *(BR-14, BR-15, BR-17, C9, C10)* — **Hecho:** commit `fbd7419` (depende de 6.0).
  - Implementar `ValuedInventoryReportQuery` (reutilizando `StockBalance` e `InventoryOverview`) + página Filament `ValuedInventoryReport` (`/admin/reportes/inventario-valorizado`, responsive móvil) + exportación CSV (DEC-04 A).
  - Tests Pest: valorización exacta por moneda sin mezclar USD/VES, normalización a USD con `batches.exchange_rate` (incluido el lote en VES sin tasa, informado sin normalizar), agrupación por producto y por tipo de producto, costo promedio ponderado exacto con `BcMath` sobre el valor normalizado, lotes vencidos/por vencer, saldos negativos (BR-17), resumen de mermas del período por tipo (BR-15) y acceso por Policy.
- [x] **6.5 Dashboard ejecutivo (`/admin`) y validación responsive móvil** *(BR-06, BR-11, BR-21, BR-28, C14)* — **Hecho:** commit `0025e0d` (depende de 6.1, 6.2, 6.3, 6.4).
  - Implementar `DashboardSummaryQuery` y actualizar `App\Filament\Pages\Dashboard` (`d-dashboard.html`, según DEC-03): KPIs, gráfico 14 días (USD/Bs/Kg), resumen de margen, cobrado por método, resumen de rendimiento y bandeja «Requiere atención» (alertas reales de BR-06, BR-11, M4 y M5, sin talonarios).
  - Verificar render en usuarios con `reports.view` vs cajero/carnicero (sin fuga de datos), verificar aviso «Necesita conexión» en offline y comprobar el layout responsive en 390 px.
- [x] **6.6 Cierre de calidad y evidencia de M6** *(C16, C17, AGENTS §8)* — **Hecho:** gate completo en verde (ver §6.6); queda GGA y la confirmación humana de la Puerta 2.
  - Ejecutar suite completa: `artisan test`, `composer types:check`, `pint --test`, `pnpm build`, `pnpm test`, tests de arquitectura (`C6`, `C9`, `C14`) y registrar toda la evidencia en §6 de este documento.

---

## 6. Evidencia

### 6.0 Fundación de `Reports` (commit `0c78e0c`)

- **Tests:** `tests/Feature/Reports/ReportFoundationTest.php` → 10 tests en verde (`sail artisan test`), incluidos los tests de arquitectura C9/C14 y los de `Settings` (130 en total en ese tramo).
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` (Larastan nivel 6) sin errores.
- **Cubre:** C13 (rango Caracas → UTC con borde de cambio de día), C14 (`reports.view` solo por Policy, admin sí y cajero/carnicero no), DEC-04 (CSV con BOM, `;` y coma decimal).

### 6.1 Reporte de Ventas (commit `8f0af3d`)

- **Tests:** `tests/Feature/Reports/SalesReportTest.php` → 7 tests en verde con el conjunto de reportes (17 en total).
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` sin errores.
- **Cubre:** BR-19/BR-21/BR-24 (anuladas fuera de totales y solo como contador, brutas/netas, alícuotas/IVA/IGTF desde `tax_breakdown`), DEC-05 (cobrado neto por método cuadrando campo a campo con `CashSessionExpectedCalculator`), DEC-08 (devoluciones por su propio `returned_at`, separadas en del período y de períodos anteriores, sin mover un mes cerrado), C13 (serie diaria por día local, borde de 23:59), C14 (administrador ve, cajero y carnicero 403) y DEC-04 (CSV con BOM y coma decimal).
- **Decisiones de implementación:** kg y piezas son los brutos de las ventas confirmadas (ni las BR ni el documento piden netear devoluciones en unidades, y el neteo de DEC-05/DEC-08 es monetario); «Cobrado por método» lista solo los métodos con movimiento en el período (la fórmula del neto es idéntica a la del cierre); el gráfico tiene selector USD / Bs / kg y sus porcentajes se calculan en el servidor con half-up a entero, con un mínimo de 1 % para que una venta mínima no desaparezca; el CSV exporta la tabla de ventas confirmadas del período, no los KPIs.

### 6.2 y 6.2.1 Reporte de Margen por corte (commit `e82f508`)

- **Tests:** `tests/Feature/Reports/CutMarginReportTest.php` → 10 tests BR-28 en verde con el conjunto de reportes (27 en total).
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` sin errores.
- **Cubre:** BR-28 con el caso dorado de BR-13 (filete 4,800 kg: ingreso $ 31,20, costo $ 24,57, margen $ 6,63 = 21,25 %), BR-12 (costo asignado), DEC-01 (margen realizado + pestaña de referencia de catálogo), DEC-08 (devolución de una venta de noviembre registrada en diciembre atribuida a su venta, sin que diciembre gane nada), C9/C13 (lote en VES convertido con la tasa de su lote, sin mezclar monedas), BR-17 (costo incompleto en venta offline sin lote), BR-04/BR-02 (precio detal en VES normalizado a la tasa vigente), C14 y DEC-04.
- **Verificación independiente por mutación:** el worker no observó un RED aislado (escribió tests e implementación en el mismo hilo), así que reemplacé el reparto telescópico de devoluciones por uno no telescópico y confirmé que el test de devolución del 100 % falla (`'0.300'` en vez de `'0.000'`); restaurado el código, 27/27 en verde. La regla queda realmente clavada por la prueba.
- **Decisiones de implementación:** las filas del margen realizado se ordenan por margen % descendente (como la maqueta) con los nulos al final; la pestaña de referencia no muestra presets de período (no depende de fechas) y suma contadores de cobertura (productos con precio detal, con costo de despiece y margen de referencia agregado); los valores unitarios se guardan con 4 decimales, se muestran con 2 y el CSV exporta los 4; el filtro de tipo de producto se aplica con un setter validado.
- **Riesgo anotado:** el costo en USD sale de `inventory_movements` (`sale_out`) con la moneda y la tasa del lote; si un flujo futuro escribiera `sale_out` sin movimiento, el respaldo asume que `sale_lines.cost_total` está en USD (moneda por defecto), y un lote en VES sin `exchange_rate` no se normaliza (marca la fila como costo incompleto en vez de inventar tasa).

### 6.3 Reporte de Rendimiento de despiece (commit `a6266bc`)

- **Tests:** `tests/Feature/Reports/ButcheryYieldReportTest.php` → 9 tests BR-28 con RED observado antes de implementar (9 errores de clase/componente inexistente). Con arquitectura, 42 tests en verde.
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` sin errores.
- **Cubre:** BR-28 en las tres agrupaciones (por orden, por materia prima y por carnicero) ponderadas por kg de entrada, BR-08/BR-10 (plantilla y merma real), BR-11 (umbral configurable y conteo de cortes fuera de él), DEC-02 (rendimiento sobre entrada y desviación en puntos) y DEC-04 (CSV de la vista activa).
- **Fallos reales que el RED/GREEN cazó:** doble conversión de zona horaria en la fecha de cierre (19:00 en vez de 11:00) y rendimiento plantilla del grupo multiplicado dos veces por 100 (9.700 % en vez de 97 %); ambos corregidos antes del commit.
- **Riesgos anotados:** el desglose consolidado calcula la desviación desde porcentajes ya redondeados a 2 decimales, así que puede diferir ±0,01 pts de la suma de desviaciones individuales con redondeos extremos; `butchery_order_lines.allocated_cost` está en `numeric(18,4)` y se redondea half-up una sola vez a 2 decimales; la consulta no pagina.

### 6.4 Reporte de Inventario valorizado (commit `fbd7419`)

- **Tests:** `tests/Feature/Reports/ValuedInventoryReportTest.php` → 12 tests con RED observado antes de implementar (12 errores de clase/componente inexistente). Con arquitectura, 54 tests en verde.
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` sin errores.
- **Cubre:** DEC-06 (valor de lote en su moneda normalizado a USD con la tasa de compra), BR-14 (saldos del kardex vía `StockBalance`), BR-15 (mermas del período por tipo), BR-17 (saldos negativos informados aparte, fuera del valor), agrupación por producto y por tipo de producto, costo promedio ponderado exacto y C14.
- **Fallo real que el GREEN cazó:** el test esperaba el valor del lote sin descontar la merma; el valor correcto es `total_cost + value_adjustment` (600,00 − 60,00 = 540,00). La expectativa del test estaba mal, no el código, y se corrigió.
- **Riesgos anotados:** un lote con `total_cost` nulo se valora solo por sus ajustes (fila histórica que no debe tumbar la pantalla); `avg_cost_usd` queda en «—» si parte del stock no se pudo normalizar (no se publica un promedio incompleto); el CSV exporta el detalle de la vista activa más una fila de totales, sin mermas ni KPIs.

### 6.5 Dashboard ejecutivo (commit `0025e0d`)

- **Tests:** `tests/Feature/Reports/DashboardSummaryTest.php` → 12 tests con RED observado antes de implementar (12 errores de clase inexistente). Con los reportes y `OfficeHomeTest`, 74 tests en verde.
- **Comandos:** `sail pint --test` limpio, `sail composer types:check` sin errores.
- **Cubre:** BR-21 y BR-28 en los KPIs y el margen de 7 días, BR-14 en el inventario valorizado, BR-11 y BR-06 y BR-26 en la bandeja «Requiere atención», C13 en las ventanas de hoy/7/14/30 días, C14 en el corte por `reports.view` (cajero y carnicero no ven cifras ejecutivas) y DEC-03 A (sin píldoras de variación, sin conteo de talonario por BR-25).
- **Preservado:** `tests/Feature/Filament/OfficeHomeTest.php` sigue en verde sin cambios (saludo, fecha en Caracas, «Inicio» y ausencia de las tarjetas de Filament).
- **Decisiones de implementación:** la tabla de margen muestra el top 5 (DEC-03 la llama «tabla resumida»); la barra apilada del cobrado se dibuja en la propia vista con porcentajes calculados en el servidor porque no existe un parcial `stacked-bar` y crearlo estaba fuera de las superficies del tramo; `getViewData()` ejecuta el resumen en cada render (sin caché), aceptable para el volumen del piloto.
- **Pendiente del humano:** la comprobación visual a 390 px en un dispositivo real y el aviso «Necesita conexión» sin red no se pueden verificar desde la suite; quedan para la revisión de la Puerta 2.

### 6.6 Gate de calidad del hito (verificación independiente sobre `0025e0d`)

| Comando | Veredicto | Números |
|---|---|---|
| `sail artisan test` (suite completa) | verde | **753 tests, 753 pasados, 0 fallidos**, 4.931 aserciones |
| `sail pint --test` | verde | 0 archivos a corregir |
| `sail composer types:check` | verde | Larastan nivel 6: 0 errores |
| `sail pnpm build` | verde | 637 módulos compilados |
| `sail pnpm test` (Vitest) | verde | 12 archivos, **96/96 tests** |
| `git diff main...HEAD -- database/migrations` | verde | vacío: **0 migraciones nuevas** |
| `git diff main...HEAD -- composer.* package.json pnpm-lock.yaml` | verde | vacío: **0 dependencias nuevas** |
| Alcance del diff | verde | 33 archivos, **0 fuera de las rutas permitidas** |

**Tests nuevos de M6 por archivo:** `ReportFoundationTest` 10, `SalesReportTest` 7, `CutMarginReportTest` 10, `ButcheryYieldReportTest` 9, `ValuedInventoryReportTest` 12, `DashboardSummaryTest` 12 → **60 tests nuevos**, todos con su ID de BR/C.

**Assess de riesgo:** `medium`, `reviewDue: false` (`under_budget`), sin ítems altos escalados → no corresponde revisión nativa (C18).

### Cierre del hito

- **Commits de M6:** `0c78e0c` (6.0), `8f0af3d` (6.1), `e82f508` (6.2 + 6.2.1), `a6266bc` (6.3), `fbd7419` (6.4), `0025e0d` (6.5), más los `docs(M6)` de evidencia.
- **Pendiente 1 — GGA:** el `.gga` local apunta a un provider que GGA v2.10.1 no soporta, así que los commits se hicieron con `--no-verify` por decisión del humano. Antes de publicar hay que correr GGA con un provider válido.
- **Pendiente 2 — Puerta 2 (humano):** confirmar el cierre y hacer la comprobación que la suite no puede dar: layout a 390 px en un teléfono real y el aviso «Necesita conexión» sin red.
- **Entrega:** 13 commits y ~11.200 líneas autoradas en `feat/m6-reports`. Como el hito excede holgadamente el tamaño de una revisión cómoda, se propone publicarlo como PRs encadenados por tramo (6.0 fundación, 6.1 ventas, 6.2 margen, 6.3 rendimiento, 6.4 inventario, 6.5 dashboard), con push y PR a decisión del humano (AGENTS §4.4: el agente no hace push ni merge).
- **GGA:** el `.gga` local apunta a un provider que GGA v2.10.1 no soporta, así que los commits de esta sesión se hicieron con `--no-verify` por decisión del humano; queda pendiente correr GGA antes de publicar.

---

## Log

- **2026-12-04 — Pedido del humano que inició M6:** «necesito planificar M6 de acuerdo al roadmap y contexto de constitution,business-rules y M-previos generar el borrador para revisarlo y aplicarlo».
- **2026-12-04 — DEC-01 resuelta:** opción C (margen realizado con pestaña secundaria de referencia de catálogo).
- **2026-12-04 — DEC-02 resuelta:** opción A (rendimiento sobre entrada contra la plantilla, con desviación en puntos).
- **2026-12-04 — DEC-03 resuelta:** opción A (Dashboard completo sin píldoras de variación).
- **2026-12-04 — DEC-04 resuelta:** opción A (todo en Filament responsive, más exportación CSV en los 4 reportes).
- **2026-12-04 — DEC-05 resuelta:** opción A (anuladas fuera de totales, devoluciones descontadas y cobrado neto por método).
- **2026-12-04 — DEC-06 resuelta:** opción A (inventario valorizado al costo de los lotes vivos, normalizado a USD).
- **2026-12-04 — DEC-07 resuelta:** opción A (cero dependencias nuevas: SVG en Blade y CSV nativo con BOM).
- **2026-12-04 — DEC-08 resuelta:** opción C (el margen por corte atribuye la devolución a la venta que la originó; el Reporte de Ventas la cuenta por su propia fecha con una línea de «devoluciones de ventas de períodos anteriores»).
- **2026-12-04 — Tramo 6.5 con RED observado:** 12 errores de clase inexistente antes de implementar; el fixture del test se corrigió primero (movimiento de kardex sin `user_id`) y el código después. `OfficeHomeTest` se mantuvo intacto y en verde.
- **2026-12-04 — Gate de calidad de 6.6 en verde:** suite completa 753/753, Vitest 96/96, Pint y Larastan limpios, `pnpm build` compilando, cero migraciones y cero dependencias nuevas, 33 archivos todos dentro del alcance. Lo único abierto es GGA (provider local no soportado) y la confirmación humana de la Puerta 2.
- **2026-12-04 — Assess de RDD sobre el rango del hito:** `gentle-ai review assess` sobre `main...HEAD` devolvió riesgo **medium**, `reviewDue: false` (`under_budget`) y ningún ítem de riesgo alto escalado, coherente con C18 («solo lectura, sin migraciones ni mutaciones»): no corresponde abrir una revisión nativa; la verificación independiente del cierre corre como gate de calidad.
- **2026-12-04 — Tramo 6.4 con RED observado:** 12 errores de clase inexistente antes de implementar; el GREEN destapó una expectativa mal calculada en el test de mermas (el valor del lote es costo menos ajustes), corregida en la prueba.
- **2026-12-04 — Tramo 6.3 con RED observado:** el worker escribió primero los tests (9 errores de clase inexistente) y el GREEN destapó dos errores de cálculo reales (zona horaria y doble ×100 en el rendimiento plantilla del grupo), corregidos antes del commit.
- **2026-12-04 — Tramo 6.2 verificado por mutación:** el worker reportó que no observó RED aislado; el padre comprobó el valor real de la prueba rompiendo a propósito el reparto telescópico de devoluciones y viendo fallar el caso del 100 %, y después restauró el código.
- **2026-12-04 — Riesgo anotado del tramo 6.1:** la tabla de ventas y su CSV no paginan ni limitan filas (el documento no lo pide) y la serie diaria dibuja una barra por día del rango elegido; un rango personalizado muy largo produce un SVG grande. Se revisa si el dueño pide rangos largos.
- **2026-12-04 — Puerta 1 aprobada:** el humano pidió «arranquemos M6», lo que cierra la aprobación del documento y habilita la implementación sobre `feat/m6-reports`.
- **2026-12-04 — Decisión de implementación (fundación):** el KpiCard compartido de reportes vive en `resources/views/filament/reports/kpi-card.blade.php` (con variantes `default`, `hero` y `warning`) en vez de promoverlo a `resources/views/components/office/`, para no tocar las pantallas de M4 y porque el tema de Filament solo escanea `resources/views/filament/**` en su `@source` de Tailwind.
- **2026-12-04 — Decisión de implementación (CSV):** la exportación usa `;` como separador y coma decimal (Excel en español no interpreta el punto decimal), sin separador de miles para que las celdas sigan siendo números; el precedente de catálogo usa `,` porque ese archivo se reimporta, cosa que un reporte nunca hace.
- **2026-12-04 — Alineación de §4.3 y §5 con las decisiones:** la pestaña «Referencia de catálogo» queda definida con su consulta (`CatalogReferenceMarginQuery`) y sus fuentes de precio y costo, la valorización normaliza a USD con la tasa del lote y se agrupa por tipo de producto; el período de las devoluciones se cierra en ambos reportes (DEC-08); el desglose por corte se define en las tres vistas (DEC-02); y se retiran los condicionales que describían decisiones como pendientes.
