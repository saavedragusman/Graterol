# M5 — POS PWA sin conexión + registro del n.º de factura manual

> Documento ODD del hito M5. Rama: `feat/m5-pos` (creada desde `main` tras la aprobación).
> Copia en Engram: `odd/m5-pos/tasks`.
> **Estado: APROBADO por el humano el 2026-11-30, con DEC-01 a DEC-11 resueltas.** Puerta 1 de AGENTS §4.3 cumplida. M5b (cuentas por cobrar) queda en su hito separado dejando las costuras preparadas en M5 (`customers`, `sales.payment_condition = 'cash'`, `CloseCashSessionAction` y `offlineDb` extensibles).

## 1. Fuente

- **Roadmap, M5:** «POS PWA sin conexión + registro del n.º de factura manual» · 31 h (POS: 18 h · Factura manual: 3 h · Venta sin conexión BR-26: 10 h) · ODD: **investigar → feature + verificador + 4R** · Hecho cuando: «BR-18 a BR-26 en verde; venta mixta con vuelto en otra moneda y cierre de caja cuadrado en tablet; ventas hechas sin conexión se sincronizan sin duplicarse → **cobro 2**».
- **Disparadores del roadmap aplicables a M5:**
  - «La venta sin conexión es alcance obligatorio, no opcional. Si al investigar resulta más grande que las 10 h previstas, el humano decide cómo se ajusta antes de seguir.» (Ver §2.2 Investigación offline).
  - «Antes de M5 hay que tener la balanza elegida.» (Ver DEC-02).
- **Pedido literal del humano (2026-11-30):** «de acuerdo al business rules, constitutions y roadmap arranquemos con M5».
- **Constitution:** C1 (stack, dependencias nuevas requieren aprobación y Engram), C2 (inglés en código/tablas/permisos; español en UI y documentación), C3 (Actions en `app/Domain/<Module>/Actions`), C4 (módulos `Sales` y `Fiscal`; llamadas entre módulos solo vía Actions), C5 (servidor es la autoridad; PWA calcula solo provisional offline y el servidor recalcula al sincronizar registrando diferencias), C6 (cero datos del piloto en código), C7 (`FiscalGateway` e integraciones fuera del núcleo), C9 (`numeric(12,3)` peso, `numeric(18,2)` montos, `numeric(18,4)` unitarios por kg, sin `float`, sin fuga de dinero), C10 (kardex inmutable vía `Inventory`), C11 (transacciones), C12 (venta confirmada y cierre de caja no se editan), C13 (moneda y tasa BCV en todo monto; UTC guardado, `America/Caracas` mostrado), C14 (Policies + permisos `module.action` en `PermissionKey`), C15 (auditoría inmutable en anulaciones, devoluciones, cierres de caja y cambios de precio/tasa/permisos), C16 (test Pest por cada BR contra PostgreSQL `testing`, TDD estricto en riesgo alto), C17 (Pest, Larastan 6, Pint, `pnpm build`, `pnpm test`, GGA), C18 (riesgo alto en caja y fiscal: verificador independiente + 4R), C19 (no inventar negocio).
- **Herencia de hitos previos:**
  - M1 dejó `PermissionKey` con `pos.sell`, `pos.close-own`, `sales.void`, `sales.return` y rol `cajero` con `pos.sell` + `pos.close-own`, `CompanySettings`, `ExchangeRate::current()`, `AuditLog`, `Money` / `UnitAmount` / `Weight`. No creó `payment_methods` (ver §2.1).
  - M4 dejó `ConsumeStockFefoAction` (con `MovementType::SaleOut`, FEFO saltando vencidos y `inventory.allow_sale_without_stock = false` por defecto) y anotó para M5 el caso «producto sin ningún lote usable» y la venta por pieza.
  - Engram `#211` (2026-11-23) registró decisiones preliminares de dinero para M5 (a)-(d) que deben conciliarse con `BR-24` (ver §2.1 y DEC-01).

## 2. Alcance

Texto literal de `docs/business/business-rules.md`:

| BR | Texto literal | Qué cubre M5 |
|---|---|---|
| **BR-18** | «Venta por kg (peso digitado o etiqueta EAN-13 de balanza con prefijo configurable) o por pieza.» | Selector/teclado numérico de peso, lector/parser EAN-13 con prefijo configurable en Settings, y venta por cantidad entera de piezas. |
| **BR-19** | «Pagos mixtos en Bs y divisas: Σ pagos ≥ total, salvo en una venta a crédito (BR-29). El vuelto puede darse en otra moneda, a la tasa de la venta.» | Catálogo de métodos de pago en Bs y USD, múltiples pagos por venta, validación `Σ pagos ≥ total` (venta de contado), cálculo de vuelto en USD o Bs a la tasa de la venta. |
| **BR-20** | «IGTF: `[abierto]`, desactivado por defecto.» | Interruptor y porcentaje configurables en Settings (`sales.igtf_enabled = false`, `sales.igtf_rate = 3.00`); marca por método de pago sujeto a IGTF; cálculo y desglose solo cuando está activo. |
| **BR-21** | «El cierre de caja compara lo esperado con lo contado por método de pago y registra la diferencia.» | Apertura y cierre de sesión de caja con conteo por método de pago, cálculo de esperado (pagos recibidos menos vueltos entregados por método), registro de diferencia y auditoría C15. |
| **BR-22** | «El ticket del POS no es comprobante fiscal y nunca dice «factura».» | Vista de ticket/recibo en POS con leyenda «El ticket no es comprobante fiscal» y sin la palabra «factura» como título o calificación del comprobante (verificado por test). |
| **BR-23** | «Cliente: consumidor final con cédula; contribuyente con RIF y razón social.» | Modelo y CRUD de clientes (oficina + selección/alta rápida en POS) con validaciones por tipo: consumidor final (cédula) y contribuyente (RIF y razón social). |
| **BR-24** | «Cada venta facturada guarda los totales por alícuota (base, exento con «(E)», IVA). Si se pactó en divisa, guarda también el total en Bs, el total en divisa y la tasa. El IVA se calcula sobre el subtotal de cada alícuota y el total en Bs sobre el total en divisa (nunca línea por línea), redondeando una sola vez al centavo (half-up).» | Persistencia inmutable de subtotal exento, base imponible, IVA por alícuota, IGTF (si aplica), totales en USD y Bs y tasa BCV usada (sujeto a conciliación en DEC-01). |
| **BR-25** | «MVP: en cada venta se registra el n.º de factura y de control del talonario manual. Se alerta si el número ya fue usado. No se lleva inventario de talonarios. El facturero manual se usa hasta el **18-abr-2027**; después solo valen los formatos de contingencia.» | Módulo `Fiscal` con interfaz `FiscalGateway` (C7) y adaptador manual de talonario: guarda n.º factura, n.º control y marca de contingencia tras 18-abr-2027; alerta duplicados sin inventario de talonarios. |
| **BR-26** | «El POS vende sin internet con su copia local de catálogo, precios y tasa del día, que se actualiza cada vez que hay conexión. Cada venta hecha sin conexión lleva un identificador único generado en el dispositivo y queda en cola. Al volver la conexión se sincroniza: el servidor recalcula (C5), registra cualquier diferencia de precio o tasa, y nunca duplica una venta. No se puede cerrar caja mientras haya ventas pendientes de sincronizar.» | PWA instalable (`manifest.webmanifest` + Service Worker), caché local en IndexedDB (catálogo, precios, tasa, métodos de pago, clientes, números de factura usados), cálculo provisional offline sin `float`, cola con `client_uuid`, sincronización idempotente con recálculo en servidor y registro de discrepancias, componente `SyncStatus` y bloqueo de cierre de caja con pendientes. |

**Transversales ya implementadas que M5 reutiliza (no reimplementa):** BR-01 (precisión decimal), BR-02 (`ExchangeRate::current()`), BR-03 (`PermissionKey`, roles iniciales), BR-04 y BR-05 (`Product`, `ProductPrice`, IVA por producto), BR-14 y BR-17 (`ConsumeStockFefoAction` y `StockBalance`), C10 (kardex inmutable), C15 (`AuditLog`).

**Fuera de alcance explícito de M5:**
- Ventas a crédito, límites de crédito, abonos y cuentas por cobrar (BR-29 a BR-35 → **M5b**).
- Reportes de ventas, margen por corte y panel móvil del dueño (BR-28 → **M6**).
- Integración fiscal electrónica con SENIAT o imprenta digital (BR-27 → **M8**; aquí solo se define la interfaz `FiscalGateway` y el adaptador manual de BR-25).
- Impresión física de tickets o facturas térmicas (integración externa C7; botón «Imprimir ticket» de `m-cobro.html` excluido según `docs/design.md` §5).
- Control o inventario de talonarios («Consecutivo correcto · quedan 18» en `m-cobro.html` contradice BR-25; excluido según `docs/design.md` §5).
- Balanza por puerto serie / Bluetooth (Backlog fase 3).
- Método de pago genérico «Otro» dibujado en `m-cobro.html` (excluido por `docs/design.md` §5).
- Despiece o inventario sin conexión (BR-26 cubre solo ventas POS).

### 2.1 Hallazgos de consistencia entre las fuentes (para el humano)

1. **Contradicción directa entre `BR-24` (repo) y Engram `#211` (2026-11-23):** `docs/business/business-rules.md` BR-24 ordena literalmente calcular *«el total en Bs sobre el total en divisa (nunca línea por línea)»*. En cambio, Engram `#211` (tras revisar un ticket real) registró *(c) convertir a Bs línea por línea y sumar líneas para que el documento fiscal cuadre en Bs*. Por AGENTS §3 y C21, si Engram y el repo difieren, manda el repo. Se requiere resolver **DEC-01**; si se adopta el criterio de Engram `#211`, primero debe enmendarse `BR-24` en su propio commit.
2. **Balanza no especificada (`roadmap.md:35`):** el roadmap exige «Antes de M5 hay que tener la balanza elegida». Además, `products` no tiene columna `plu_code`/`sku` para mapear el código de artículo de una etiqueta EAN-13. Se resuelve en **DEC-02**.
3. **`payment_methods` faltante de M1:** el roadmap incluía «métodos de pago» en M1, pero nunca se creó la migración ni el recurso Filament. M5 lo construye como base previa al cobro (**DEC-03**).
4. **Unidad `piece` en inventario y producto sin lotes:** `ConsumeStockFefoAction` (M4) asume todo en kg y rechaza si un producto no tiene ningún lote usable, incluso con `inventory.allow_sale_without_stock = true`. Además, en ventas offline sincronizadas tarde, el stock pudo agotarse entre la venta física y la sincronización. Se resuelve en **DEC-04**.
5. **Tabla `channels` mencionada en M0 (`odd/tasks/m0-foundation.md:45`):** ninguna BR define canales de venta distintos a las listas de precio (`detail` / `wholesale`, BR-04). Se propone no crear `channels` y usar `price_list` (**DEC-10**).
6. **Categorías de filtro en maquetas POS:** `m-vender.html` y `d-pos.html` muestran «Pollo / Res / Cerdo / Charcutería», pero `ProductCategory` solo tiene `natural_meat`, `charcuteria` y `other`. `docs/design.md` §5 aclara que «las categorías salen del catálogo; no son una lista fija» (**DEC-10**).
7. **Botones dibujados sin BR:** `d-pos.html` incluye «Poner en espera» y «Vaciar ticket» (pendientes según `docs/design.md` §5), «Caja 1» (`m-vender`, `m-cobro`, `d-pos`) y referencia en pagos (`m-cobro.html:67`). Se deciden en **DEC-08** y **DEC-10**.
8. **Permisos existentes vs nuevos:** `PermissionKey` ya define `pos.sell`, `pos.close-own`, `sales.void`, `sales.return`, pero no tiene permisos para gestionar métodos de pago, gestionar clientes ni ver/cerrar cajas de otros cajeros (**DEC-08**, §4.4).

### 2.2 Resultado de la fase de investigación: venta sin conexión (BR-26)

El roadmap exige investigar BR-26 antes de implementar y avisar si excede las **10 h** previstas.

- **Estado del repo:** no hay dependencias PWA (`vite-plugin-pwa`, `workbox`, `idb`, `dexie`) ni manifest ni Service Worker. Sí están ya resueltas las fuentes locales `woff2` en `public/fonts/` y los SVG en línea (`AppIcon`), por lo que no existen dependencias de CDN.
- **Riesgo principal con Inertia + Laravel:** si el POS navegara entre múltiples rutas Laravel (`/pos/vender` → `/pos/cobrar` → `/pos/ticket`) usando visitas Inertia normales, cualquier transición sin conexión fallaría al pedir JSON/HTML al servidor.
- **Arquitectura recomendada (0 dependencias nuevas, cumple C1):**
  1. **Shell único del POS (`/pos`):** una página Inertia principal (`resources/js/pages/sales/PosWorkspace.vue`) que contiene en cliente los sub-estados operativos de venta (catálogo + pesaje/EAN-13, carrito/ticket, cobro mixto + vuelto + factura manual, recibo visual y estado de cola offline). Así, una vez abierto `/pos`, vender y cobrar sin conexión **no realiza peticiones de navegación al servidor**.
  2. **Manifest + Service Worker propio (`public/manifest.webmanifest` + `public/sw.js`):** precachea los assets compilados de Vite y `/fonts/*`; para `/pos` usa estrategia *network-first* con fallback al shell HTML cacheado (permitiendo incluso recargar la tablet sin internet); para `/admin/*` y demás rutas de servidor usa *network-only* mostrando «Necesita conexión» (`docs/design.md` §2.5 y §4).
  3. **Almacenamiento IndexedDB nativo (`resources/js/lib/offlineDb.ts`, ~180 líneas):** stores `snapshot` (catálogo vendible con precios detal/mayor, IVA y stock orientativo; tasa BCV y fecha; métodos de pago activos; clientes; configuración POS; números de factura conocidos para alerta offline; metadatos de sesión de caja abierta), `pending_sales` (cola FIFO con `client_uuid` generado con `crypto.randomUUID()`) y `sync_history` (últimas sincronizaciones con marca de discrepancia).
  4. **Cálculo provisional sin `float` (`resources/js/lib/posCalculator.ts`):** usa `BigInt` en diezmilésimas/centavos replicando exactamente BR-01/BR-20/BR-24 para mostrar totales y vuelto provisionales offline. Al sincronizar, el servidor recalcula con `BcMath\Number` (C5), persiste el resultado autoritativo y registra cualquier diferencia (`price_diff`, `rate_diff`, `total_diff`).
  5. **Sincronización idempotente (`POST /pos/sales/sync`):** procesa cada venta de la cola en transacción individual; `sales.client_uuid` con índice `UNIQUE` garantiza que reintentos o cortes de red a mitad de respuesta nunca dupliquen la venta ni el consumo de kardex.
- **Veredicto técnico:** con esta arquitectura (shell único en `/pos`, SW nativo y wrapper IndexedDB propio sin Workbox) la venta sin conexión queda limpia, mantenible, con 0 dependencias nuevas y sin cuellos de botella de arquitectura. Nota del humano (2026-11-30): las horas del roadmap son referencia de cobro y no limitan ni recortan la calidad o completitud de la implementación. Se somete a confirmación en **DEC-11**.

---

## 3. Decisiones

Ninguna de estas reglas está cerrada en `business-rules.md`. Todas se resuelven en esta Puerta 1 antes de empezar la implementación.

```text
[DEC-PENDIENTE] M5/BR-24, BR-01, C9 — DEC-01 Conciliación de conversión a Bs (BR-24 vs Engram #211)
Contexto: `docs/business/business-rules.md` BR-24 dice «El IVA se calcula sobre el subtotal de cada alícuota y el total en Bs sobre el total en divisa (nunca línea por línea), redondeando una sola vez al centavo (half-up)». Sin embargo, el 2026-11-23 (Engram #211) se registró la preferencia de convertir a Bs línea por línea y cerrar toda factura en Bs para que sume exacto en el documento fiscal. Por AGENTS §3 y C21, el repo manda sobre Engram.
Duda: ¿qué regla rige el cálculo de totales en USD y Bs de una venta?
Opciones:
  A) Mantener BR-24 literal (sin cambiar business-rules.md): cada línea se redondea una vez en la moneda pactada (USD o VES); el IVA se calcula sobre el subtotal de cada alícuota; si se pactó en USD, el total en Bs se obtiene convirtiendo el total en USD a la tasa del día (redondeando una sola vez half-up), sin suma línea a línea en Bs.
  B) Adoptar Engram #211 (enmendando primero BR-24 en un commit propio): cada línea calcula su monto en Bs (`cantidad × precio_usd × tasa`, redondeado una vez half-up) y el documento cierra en Bs como suma exacta de líneas; el IVA se calcula sobre el subtotal en Bs de cada alícuota; USD se guarda como referencia con la tasa del día (C13).
Consecuencias: A evita tocar documentos de nivel superior y es más directa para ventas pactadas en USD con precios en USD. B garantiza que un talonario o factura fiscal emitida en Bs cuadre centavo a centavo al sumar los precios unitarios impresos en Bs, pero exige enmendar BR-24 antes de codificar.
Recomendación técnica: B (con commit previo que actualice BR-24 en `docs/business/business-rules.md`), porque en Venezuela la facturación fiscal legal se expresa en Bs y la suma de líneas en Bs debe cuadrar exactamente con subtotal + IVA = total. Si se prefiere no alterar BR-24 ahora, A funciona de inmediato y cumple C9.
```

Resuelta: B, 2026-11-30 (el humano aprobó la recomendación; BR-24 enmendada en su propio commit antes de codificar).

```text
[DEC-PENDIENTE] M5/BR-18 — DEC-02 Balanza elegida y formato de etiqueta EAN-13
Contexto: El roadmap indica «Antes de M5 hay que tener la balanza elegida». BR-18 pide «etiqueta EAN-13 de balanza con prefijo configurable». Hoy `products` no tiene columna `plu_code`/`code`.
Duda: ¿ya hay un modelo de balanza elegido con su plantilla EAN-13, o adoptamos el formato estándar configurable?
Opciones:
  A) Formato estándar EAN-13 de balanza por peso (`PP CCCCC WWWWW D`: 2 dígitos prefijo configurable en Settings, defecto `20`; 5 dígitos PLU en columna nueva `products.plu_code` nullable única; 5 dígitos peso en gramos `00000`–`99999` → `0,000`–`99,999 kg`; 1 dígito verificador EAN-13 validado). Los anchos y prefijos quedan configurables en Settings (`pos.scale_ean13_prefix`, `pos.scale_ean13_mode = weight`).
  B) Esperar al modelo físico exacto de balanza antes de implementar el parser EAN-13 (bloqueando solo la tarea del lector de etiquetas, mientras el resto de M5 avanza con peso digitado).
  C) Soportar ambos modos configurables en Settings desde ya: etiqueta por peso (`weight`, gramos) o por precio (`price`, centavos, derivando peso = monto / precio).
Recomendación técnica: A. Es el estándar de prácticamente todas las balanzas comerciales en Venezuela (Bizerba, Digi, Mettler, Epelsa, Systel, Aclas) y al parametrizar el prefijo en Settings cubre el 95 % de equipos sin bloquear M5. Cuando llegue la balanza física solo se ajusta el prefijo si difiere de `20`.
```

Resuelta: A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-19, BR-21 — DEC-03 Métodos de pago (pendiente de M1)
Contexto: `payment_methods` estaba prevista en M1 pero no fue creada. M5 la necesita para cobro mixto (BR-19), IGTF (BR-20) y cierre de caja por método (BR-21).
Duda: ¿qué estructura y semillas iniciales (ficticias/genéricas, C6) usamos para métodos de pago?
Opciones:
  A) Tabla `payment_methods` en módulo `Settings` (`name`, `code`, `currency` `VES|USD`, `requires_reference` bool, `applies_igtf` bool, `is_cash` bool, `sort_order`, `is_active`) con recurso Filament CRUD (permiso `settings.manage`) y seeder inicial con los 6 métodos estándar de Venezuela: Efectivo Bs (`VES`, cash), Pago Móvil (`VES`, ref), Punto de venta (`VES`, ref), Transferencia Bs (`VES`, ref), Efectivo USD (`USD`, cash, IGTF), Zelle (`USD`, ref, IGTF).
  B) Enum fijo en código sin tabla.
Consecuencias: B viola C6 (lo que varía entre negocios va en datos configurables) y `design.md` §3 («La lista sale de los métodos configurados»).
Recomendación técnica: A. Permite a cada distribuidora activar/desactivar métodos (p. ej. Cashea, Binance, biopago) sin tocar código.
```

Resuelta: A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-14, BR-17, BR-18, BR-26 — DEC-04 Ventas por pieza y faltante de stock en sincronización offline
Contexto: (1) BR-18 incluye venta «por pieza», pero en M4 el kardex solo recibió lotes en `kg` (`ConsumeStockFefoAction`). (2) En M4 DEC-03, si un producto no tiene ningún lote usable, `ConsumeStockFefoAction` rechaza incluso con `inventory.allow_sale_without_stock = true`. (3) Una venta realizada offline ya fue cobrada al cliente en mostrador; al sincronizar horas después, el stock en servidor pudo haberse agotado mientras `inventory.allow_sale_without_stock = false`.
Duda: (1) ¿Cómo descuenta inventario una venta de producto con `unit = piece`? (2) ¿Qué hace el servidor cuando una venta offline llega sin stock suficiente?
Opciones (1 — productos por pieza):
  A) Extender `ConsumeStockFefoAction` para consumir `quantity` en la unidad propia del producto (`kg` con 3 decimales o `piece` con enteros `N.000` en `numeric(12,3)`), leyendo lotes de ese producto con la misma unidad; `ReceivePurchaseAction` ya crea lotes con `unit` del producto si lo habilitamos para `piece`.
  B) Los productos por pieza no descuentan kardex en M5 (solo se facturan) hasta rediseñar compras/inventario por pieza.
Opciones (2 — venta offline que llega sin stock suficiente al sincronizar):
  A) Nunca rechazar ni perder una venta offline ya cobrada: si hay al menos un lote usable, fuerza salida con saldo negativo + alerta de ajuste pendiente (`has_stock_shortfall = true`); si el producto no tiene ningún lote en absoluto, acepta la venta con costo `0,00` y marca `needs_inventory_adjustment = true` visible en oficina y auditoría (C15).
  B) Rechazar la sincronización y dejarla en estado `failed` para intervención manual del administrador antes de poder cerrar caja.
Consecuencias: (2)-B traba el cierre de caja (BR-26) justo cuando el cajero necesita cuadrar una venta que ya ocurrió físicamente. (2)-A respeta la realidad de mostrador y deja trazabilidad explícita del ajuste pendiente.
Recomendación técnica: (1) A (en `ConsumeStockFefoAction` el campo ya es `numeric(12,3)` y solo falta aceptar enteros para `unit = piece`, validando que `quantity` sea entera cuando `product.unit === Unit::Piece`); (2) A (aceptar la venta offline cobrada, jamás perderla, y marcar alerta visible de ajuste pendiente cuando faltó stock o lote).
```

Resuelta: (1) A y (2) A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-19, BR-21, C9 — DEC-05 Pagos mixtos, vuelto en otra moneda y residuo de conversión
Contexto: BR-19 permite pagar en Bs y USD mezclados y dar el vuelto en otra moneda a la tasa de la venta. C9 prohíbe la fuga de centavos. Engram #211 dejó pendiente confirmar el redondeo en pagos multimoneda.
Duda: (1) Cuando el cliente paga en moneda distinta a la moneda base del cierre de la venta, ¿dónde se absorbe el posible residuo de ±0,01 al convertir? (2) ¿Cómo se refleja el vuelto en el cierre de caja (BR-21)?
Opciones (1 — conversión de pagos):
  A) Cada pago guarda su `currency`, `amount` original y su `equivalent_amount` en la moneda de cierre (redondeado half-up a la tasa de la venta); el vuelto se calcula como `Σ pagos_equivalentes − total_venta` (exacto, sin pérdida), y si el vuelto se entrega en la otra moneda se convierte a la tasa de la venta (half-up) guardando ambos montos (`change_amount`, `change_currency`, `change_equivalent_amount`) y el método de entrega del vuelto (por defecto Efectivo de esa moneda).
  B) Exigir que cada pago cubra un monto exacto sin residuo (poco práctico en mostrador con divisas).
Opciones (2 — impacto del vuelto en cierre de caja):
  A) El vuelto se descuenta del «esperado» del método de pago desde el cual se entregó (p. ej. Efectivo Bs o Efectivo USD), de modo que `esperado(método) = fondo_inicial + Σ pagos_recibidos(método) − Σ vueltos_entregados(método)`.
  B) Registrar el vuelto aparte sin restarlo de ningún método (haría descuadrar siempre el efectivo al contar la caja).
Recomendación técnica: (1) A y (2) A. Es la única forma en que el efectivo físico contado al final del turno cuadra con el esperado cuando el cliente paga en USD y recibe vuelto en Bs (criterio de cierre literal del roadmap).
```

Resuelta: (1) A y (2) A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-20 — DEC-06 Reglas de cálculo de IGTF (`[abierto]`, desactivado por defecto)
Contexto: BR-20 marca IGTF como `[abierto]`, desactivado por defecto. Cuando un cliente del ERP lo active en Settings, el sistema debe calcularlo correctamente.
Duda: ¿cómo se calcula el IGTF cuando `sales.igtf_enabled = true`?
Opciones:
  A) Tasa configurable (`sales.igtf_rate`, defecto `3.00` %). Se aplica únicamente sobre la porción efectivamente pagada con métodos marcados `applies_igtf = true` (topada al monto cubierto de la venta, no sobre el vuelto excedente), redondeado half-up al centavo, y se suma al total final a cobrar como línea separada «IGTF (3 %)». Cuando `sales.igtf_enabled = false`, vale `0,00` y no aparece en UI (`design.md` §5).
  B) Aplicarlo sobre el total completo de la venta si hay al menos un pago en divisa.
Recomendación técnica: A. Refleja la norma venezolana vigente (el IGTF grava el monto pagado en moneda distinta al bolívar, no el resto pagado en Bs).
```

Resuelta: A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-25 — DEC-07 Factura manual del talonario: obligatoriedad, duplicados y fecha límite 18-abr-2027
Contexto: BR-25 dice «en cada venta se registra el n.º de factura y de control del talonario manual. Se alerta si el número ya fue usado. No se lleva inventario de talonarios. El facturero manual se usa hasta el 18-abr-2027; después solo valen los formatos de contingencia.»
Duda: (1) ¿Los números de factura y control son obligatorios al confirmar la venta o pueden dejarse vacíos (venta sin factura manual o carga diferida)? (2) Ante un número repetido, ¿solo se alerta o se bloquea?
Opciones (1):
  A) Opcionales al confirmar la venta (si se llena uno, se exige el otro), con opción de registrar la factura manual luego desde el detalle de la venta (sin editar la venta confirmada, C12: se adjunta el `FiscalDocument`). Setting `fiscal.require_manual_invoice_on_sale` (defecto `false`) permite hacerlo obligatorio si el negocio lo exige.
  B) Siempre obligatorios al confirmar cualquier venta.
Opciones (2):
  A) Alerta visible en `warning` sin bloquear (literal BR-25: «Se alerta si el número ya fue usado»; tanto en vivo como al revalidar ventas sincronizadas offline, `design.md` §4).
  B) Bloqueo duro con índice `UNIQUE` en BD.
Detalle 18-abr-2027: A partir del 2027-04-19 (`America/Caracas`), el registro manual marca automáticamente `is_contingency = true` y muestra un aviso en pantalla indicando que solo aplican formatos de contingencia (BR-25).
Recomendación técnica: (1) A (con `require_manual_invoice_on_sale = false` por defecto, configurable a `true` en Settings) y (2) A (alerta sin bloquear, porque un cajero puede haber anulado un formato o estar reemitiendo, y es literal con BR-25 y `design.md` §4).
```

Resuelta: (1) A y (2) A, 2026-11-30 (confirmado explícitamente por el humano que el campo del talonario es opcional).

```text
[DEC-PENDIENTE] M5/BR-21, BR-03, C15 — DEC-08 Modelo de sesiones de caja y permisos de supervisión
Contexto: Las maquetas muestran «Caja 1», pero no existe BR de múltiples cajas físicas. `PermissionKey` tiene `pos.close-own` («Cerrar su propia caja»).
Duda: (1) ¿Las sesiones de caja son por cajero o ligadas a una tabla de cajas físicas? (2) ¿Qué permisos gobiernan apertura/cierre de terceros y consulta de ventas en oficina?
Opciones (1):
  A) Tabla `cash_sessions` por usuario (`user_id`, una sola sesión `open` por usuario a la vez, con `opening_balances` opcional por método de efectivo en JSON/tabla hija `cash_session_opening_balances` o `0,00` por defecto). Sin tabla `cash_registers` hasta que una BR la pida.
  B) Crear tabla `cash_registers` («Caja 1», «Caja 2») y asociar cada sesión a una caja física.
Opciones (2):
  A) Agregar en `PermissionKey`: `sales.view` (ver historial/detalle de ventas y sesiones de caja en oficina), `pos.close-any` (cerrar sesiones abiertas de otro cajero) y `customers.manage` (gestionar clientes; los cajeros con `pos.sell` pueden crear clientes rápidos desde el POS). Todos asignados inicialmente solo a `administrador` (BR-03).
  B) Reutilizar solo los permisos existentes y restringir oficina a `settings.manage`.
Recomendación técnica: (1) A (simple, 100 % alineado con `pos.close-own`, y si luego hace falta `cash_registers` se añade una FK nullable sin romper nada); (2) A (respeta C14 y el principio de mínimo privilegio de BR-03).
```

Resuelta: (1) A y (2) A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/BR-03, C12, C15 — DEC-09 Alcance de anulaciones y devoluciones de venta en M5
Contexto: BR-03 dice «Anular o devolver requiere un permiso propio, que de inicio solo tiene el administrador», y `PermissionKey` ya tiene `sales.void` y `sales.return`. C12 prohíbe editar ventas confirmadas y C15 exige auditar anulaciones y devoluciones.
Duda: ¿incluimos tanto anulación total (`VoidSaleAction`) como devolución (`ReturnSaleAction`) en M5, y cómo impactan caja y kardex?
Opciones:
  A) Implementar ambas en M5 desde oficina (Filament, vista de detalle de venta):
     - **Anulación total (`sales.void`, `VoidSaleAction`):** pasa la venta a `voided`, exige motivo obligatorio, revierte el stock al mismo lote original con `MovementType::SaleVoid` (entradas inversas en kardex, C10), excluye sus pagos/vueltos del esperado si la sesión sigue abierta (si ya cerró, deja registro de anulación posterior sin alterar el cierre cerrado C12), marca el `FiscalDocument` como `voided` si existía, y escribe `AuditLog` (C15).
     - **Devolución (`sales.return`, `ReturnSaleAction`):** registra una devolución parcial o total (`sale_returns` + líneas) con motivo obligatorio, reingresa stock devuelto al lote original con `MovementType::SaleReturn` (o permite marcar si el producto no es reingresable / va a merma) y escribe `AuditLog` (C15).
  B) Implementar solo anulación total (`sales.void`) en M5 y diferir devoluciones parciales (`sales.return`) a una iteración posterior.
Recomendación técnica: A. Los permisos `sales.void` y `sales.return` ya existen en `PermissionKey` y BR-03 los define explícitamente; implementar ambos en M5 (anulación total + devolución parcial/total con reingreso FEFO o merma y auditoría C15) deja el ciclo de ventas 100 % completo y sin cabos sueltos (las notas de crédito fiscales electrónicas siguen reservadas a M8/BR-27).
```

Resuelta: A, 2026-11-30.

```text
[DEC-PENDIENTE] M5/design.md §5 — DEC-10 Elementos dibujados en maquetas sin BR y UX del POS
Contexto: `docs/design.md` §0.3 y §5 exigen decidir explícitamente qué hacer con elementos dibujados sin BR:
  1. «Poner en espera» y «Vaciar ticket» (`d-pos.html:104-105`).
  2. Filtros de categoría del POS (`m-vender.html`, `d-pos.html`): las maquetas muestran «Pollo / Res / Cerdo / Charcutería», pero `ProductCategory` solo tiene `natural_meat`, `charcuteria`, `other`.
  3. Referencia en pagos (`m-cobro.html:67`, «Ref. ···0412»).
  4. Selector de lista de precios (`d-pos.html:45`, «Precio mayor», BR-04).
  5. Tabla `channels` mencionada en el glosario de M0 (sin BR).
Opciones:
  A) Conjunto mínimo coherente con las BR:
     - **Vaciar ticket:** sí (es acción local de borrador antes de confirmar, con confirmación si hay líneas). **Poner en espera:** sí, solo en almacenamiento local del dispositivo (sin tabla en servidor) o **no** (diferir).
     - **Filtros de categoría:** usar los valores reales de `ProductCategory` (`Todos`, `Carnes naturales`, `Charcutería`, `Otros`) + búsqueda por nombre o PLU (exactamente como pide `design.md` §5).
     - **Referencia en pagos:** campo `reference` opcional/requerido según el flag `payment_methods.requires_reference` (DEC-03).
     - **Lista de precios:** toggle `Detal` / `Mayor` en el POS (BR-04), tomando `product_prices` correspondiente (si un producto no tiene precio mayor, usa detal o avisa).
     - **Tabla `channels`:** no crearla; usar `price_list` en `sales`.
  B) Omitir «Poner en espera» (solo «Vaciar ticket») y mantener todo lo demás igual que A.
Recomendación técnica: B. «Vaciar ticket» es básico para corregir un carrito antes de cobrar; «Poner en espera» añade complejidad de estado local sin BR que lo pida. Todo lo demás en A deriva directamente de BR-04 y `design.md` §5.
```

Resuelta: B, 2026-11-30.

```text
[DEC-PENDIENTE] M5/C1, BR-26 — DEC-11 Dependencias JS para PWA sin conexión
Contexto: C1 exige aprobación humana y registro en Engram para cualquier dependencia nueva. El repo no tiene librerías PWA ni IndexedDB instaladas.
Duda: ¿aprobamos implementar la PWA offline sin dependencias nuevas, o agregamos librerías?
Opciones:
  A) **0 dependencias nuevas:** Web App Manifest + Service Worker propio (`public/sw.js`) + wrapper TypeScript nativo de IndexedDB (`resources/js/lib/offlineDb.ts`) + SVG en línea (`AppIcon`) + `BigInt` en `posCalculator.ts`.
  B) Instalar `idb` (~1 KB) para IndexedDB y/o `vite-plugin-pwa` para generar el Service Worker automáticamente en build (requiere registro en Engram y pruebas de compatibilidad con Vite 8 + Laravel Vite).
Recomendación técnica: A. Evita incompatibilidades con Vite 8 (recién lanzado en este stack), mantiene el build limpio, cumple C1 sin ampliar superficie de dependencias y cabe en las 10 h de BR-26.
```

Resuelta: A, 2026-11-30.

---

## 4. Diseño técnico

> Sujeto a ajustes menores según las respuestas de `DEC-01` a `DEC-11`. Los nombres definitivos de columnas de conversión/totales seguirán la opción aprobada en DEC-01.

### 4.1 Tablas y migraciones

Todas las migraciones respetan C9 (`numeric(12,3)` cantidad, `numeric(18,2)` montos, `numeric(18,4)` precios/costos unitarios, cero `float`) y C13 (`timestamp` UTC, moneda + tasa BCV).

1. **`payment_methods`** (módulo `Settings`):
   - `id`, `code` (string unique), `name` (string), `currency` (`char(3)` `VES|USD`), `is_cash` (bool), `requires_reference` (bool), `applies_igtf` (bool), `icon` (string nullable), `sort_order` (unsignedSmallInt), `is_active` (bool), timestamps.
2. **`products` (alter — nueva migración):**
   - `plu_code` (`string(20)`, nullable, unique) para etiquetas EAN-13 de balanza y búsqueda rápida (DEC-02).
3. **`customers`** (módulo `Sales`):
   - `id`, `type` (`string(20)`: `final_consumer` | `taxpayer`), `document_id` (`string(30)`, unique — cédula `V-...`/`E-...` o RIF `J-...`/`V-...`/`G-...`), `name` (`string(180)` — nombre o razón social), `phone` (nullable), `address` (nullable), `is_active` (bool), timestamps.
   - Nota M5b: `customers` queda limpia y lista para agregar `credit_authorized`, `credit_limit_usd`, `credit_term_days` en una migración futura de M5b sin romper nada.
4. **`cash_sessions`** (módulo `Sales`):
   - `id`, `user_id` (FK `users`), `status` (`open` | `closed`), `opened_at` (timestamp), `closed_at` (timestamp nullable), `closed_by` (FK `users` nullable), `notes` (text nullable), timestamps.
   - Índice único parcial en PostgreSQL: solo una sesión `open` por `user_id` (`WHERE status = 'open'`).
5. **`cash_session_counts`** (módulo `Sales`, BR-21):
   - `id`, `cash_session_id` (FK `cash_sessions`), `payment_method_id` (FK `payment_methods`), `currency` (`char(3)`), `opening_amount` (`numeric(18,2)`, defecto `0.00`), `expected_amount` (`numeric(18,2)`), `counted_amount` (`numeric(18,2)` nullable hasta cierre), `difference_amount` (`numeric(18,2)` nullable hasta cierre), timestamps.
   - Único por `(cash_session_id, payment_method_id)`.
6. **`sales`** (módulo `Sales`):
   - `id`, `code` (`string(20)` unique, ej. `V-0001`), `client_uuid` (`uuid`, unique — idempotencia BR-26), `cash_session_id` (FK `cash_sessions`), `user_id` (FK `users`), `customer_id` (FK `customers` nullable o consumidor final genérico/registrado según BR-23), `price_list` (`string(20)`: `detail` | `wholesale`), `payment_condition` (`string(20)` defecto `cash` — costura preparada para `credit` en M5b), `status` (`confirmed` | `voided`), `currency` (`char(3)` defecto `VES` según DEC-01 B), `exchange_rate` (`numeric(18,2)` — BR-02, C13), `exchange_rate_date` (date nullable — para «Tasa del dd/mm» offline),
   - Totales fiscales (BR-24, BR-20): `exempt_subtotal_usd` / `exempt_subtotal_ves`, `taxable_subtotal_usd` / `taxable_subtotal_ves`, `tax_total_usd` / `tax_total_ves`, `igtf_rate` (`numeric(5,2)`), `igtf_amount_usd` / `igtf_amount_ves`, `total_usd` (`numeric(18,2)`), `total_ves` (`numeric(18,2)`), `total_cost` (`numeric(18,2)` — suma de costos FEFO para M6 BR-28),
   - Vuelto (BR-19): `change_amount` (`numeric(18,2)` defecto `0.00`), `change_currency` (`char(3)` nullable), `change_payment_method_id` (FK `payment_methods` nullable), `change_equivalent_usd` / `change_equivalent_ves` (`numeric(18,2)` defecto `0.00`),
   - Offline / sincronización (BR-26, C5): `created_offline` (bool defecto `false`), `sold_at` (timestamp — hora en el dispositivo o servidor), `synced_at` (timestamp nullable), `has_sync_discrepancy` (bool defecto `false`), `sync_discrepancy_details` (jsonb nullable — precios/tasa/total provisional vs autoritativo), `needs_inventory_adjustment` (bool defecto `false`),
   - Anulación (C12, C15): `voided_at` (timestamp nullable), `voided_by` (FK `users` nullable), `void_reason` (text nullable), timestamps.
7. **`sale_lines`** (módulo `Sales`):
   - `id`, `sale_id` (FK `sales`), `product_id` (FK `products`), `product_name_snapshot` (`string(180)`), `unit` (`string(10)`: `kg` | `piece`), `quantity` (`numeric(12,3)`), `unit_price_usd` (`numeric(18,4)`), `tax_rate` (`numeric(5,2)`), `is_tax_exempt` (bool), `line_subtotal_usd` (`numeric(18,2)`), `line_subtotal_ves` (`numeric(18,2)`), `cost_total` (`numeric(18,2)` — costo asignado por FEFO), `scale_barcode` (`string(32)` nullable — si vino de EAN-13), timestamps.
8. **`sale_payments`** (módulo `Sales`, BR-19):
   - `id`, `sale_id` (FK `sales`), `payment_method_id` (FK `payment_methods`), `currency` (`char(3)`), `amount` (`numeric(18,2)`), `exchange_rate` (`numeric(18,2)`), `equivalent_usd` (`numeric(18,2)`), `equivalent_ves` (`numeric(18,2)`), `applies_igtf` (bool), `reference` (`string(60)` nullable), timestamps.
9. **`fiscal_documents`** (módulo `Fiscal`, BR-25, C7):
   - `id`, `sale_id` (FK `sales`), `document_type` (`manual_invoice` | futuro `digital_invoice` / `credit_note`), `status` (`registered` | `voided` | futuros estados BR-27), `invoice_number` (`string(40)`), `control_number` (`string(40)`), `is_duplicate_number` (bool — alerta BR-25), `is_contingency` (bool — tras 18-abr-2027), `issued_at` (timestamp), `registered_by` (FK `users`), `external_reference` (`string(100)` nullable, unique — listo para idempotencia BR-27), `payload_snapshot` (jsonb — totales por alícuota y datos fiscales inmutables), timestamps.
10. **`sale_returns` y `sale_return_lines`** (módulo `Sales`, DEC-09 A, BR-03, C15):
   - `sale_returns`: `id`, `sale_id` (FK `sales`), `user_id` (FK `users`), `reason` (text), `total_ves` (`numeric(18,2)`), `total_usd` (`numeric(18,2)`), `exchange_rate` (`numeric(18,2)`), `returned_at` (timestamp), timestamps.
   - `sale_return_lines`: `id`, `sale_return_id` (FK `sale_returns`), `sale_line_id` (FK `sale_lines`), `product_id` (FK `products`), `quantity` (`numeric(12,3)`), `restock` (bool — `true` reingresa al lote original con `sale_return`; `false` registra merma/descarte sin reingresar vendible), `amount_ves` (`numeric(18,2)`), `amount_usd` (`numeric(18,2)`), timestamps.

### 4.2 Settings nuevos (`SettingSeeder` + `CompanySettings`)

- `company.rif` = `''` (RIF de la empresa para encabezado de recibo/comprobante, C6)
- `company.fiscal_address` = `''` (dirección fiscal principal de la empresa, C6)
- `sales.igtf_enabled` = `'false'` (BR-20 `[abierto]`)
- `sales.igtf_rate` = `'3.00'` (DEC-06)
- `pos.scale_ean13_prefix` = `'20'` (BR-18, DEC-02)
- `fiscal.require_manual_invoice_on_sale` = `'false'` (DEC-07)

### 4.3 Módulos, Contratos y Actions (`app/Domain/`)

- **`app/Domain/Inventory/`** (extensión mínima y compatible con M4):
  - `MovementType`: agregar `SaleVoid = 'sale_void'` (y `SaleReturn = 'sale_return'` si DEC-09 = A).
  - `ConsumeStockFefoAction`: soportar `unit = piece` (validación entera) y opción controlada para sincronización offline (DEC-04).
  - `RestoreStockFromSaleAction`: reingresa exactamente las asignaciones consumidas de una venta anulada al mismo lote y costo (`MovementType::SaleVoid`, C10).
- **`app/Domain/Settings/`**:
  - `Models/PaymentMethod`, `Actions/SavePaymentMethodAction`, `CompanySettings` (lectura de las 4 nuevas claves M5).
- **`app/Domain/Fiscal/`** (módulo nuevo, C4, C7):
  - `Contracts/FiscalGateway`: interfaz con `registerForSale(Sale $sale, array $data, int $userId): FiscalDocument` y `void(FiscalDocument $document, int $userId, string $reason): FiscalDocument`.
  - `Gateways/ManualBookletFiscalGateway`: implementa BR-25 (verifica duplicado de `invoice_number` y marca `is_duplicate_number`, activa `is_contingency` después del 2027-04-18 `America/Caracas`, guarda snapshot fiscal).
  - `Actions/RegisterManualInvoiceAction`: transacción que delega en `FiscalGateway` y devuelve documento + bandera de alerta por duplicado.
  - `Models/FiscalDocument`, `Enums/FiscalDocumentType`, `Enums/FiscalDocumentStatus`.
- **`app/Domain/Sales/`** (módulo nuevo, C4):
  - `Models/`: `Customer`, `CashSession`, `CashSessionCount`, `Sale`, `SaleLine`, `SalePayment`.
  - `Enums/`: `CustomerType`, `SaleStatus`, `CashSessionStatus`.
  - `Services/SaleCalculator`: cálculo puro con `BcMath\Number` (BR-01, BR-19, BR-20, BR-24, C9 — sin `float`, sin efectos secundarios, 100 % testeado por casos límite).
  - `Services/ScaleBarcodeParser`: decodifica EAN-13 con prefijo configurable y verifica dígito de control (BR-18).
  - `Actions/`:
    - `UpsertCustomerAction` (BR-23: valida cédula vs RIF + razón social).
    - `OpenCashSessionAction` (BR-21: garantiza una sola sesión abierta por usuario, guarda saldos iniciales).
    - `CloseCashSessionAction` (BR-21, C12, C15: calcula esperado por método incluyendo pagos menos vueltos, registra contado y diferencias, cierra sesión y escribe `AuditLog`).
    - `CreateSaleAction` (BR-18 a BR-25, BR-26, C5, C11: verifica idempotencia por `client_uuid`, recalcula con `SaleCalculator`, valida `Σ pagos ≥ total`, consume stock vía `ConsumeStockFefoAction`, registra `FiscalDocument` si viene n.º de factura/control vía `Fiscal\Actions\RegisterManualInvoiceAction`, compara con totales provisionales offline y guarda `sync_discrepancy_details` si difiere).
    - `SyncOfflineSalesAction` (BR-26: procesa lotes de ventas offline en orden cronológico, cada una en su transacción vía `CreateSaleAction`, devolviendo estado por `client_uuid`: `synced | duplicate | error`).
    - `VoidSaleAction` (BR-03, C12, C15: autorizada por `sales.void`, transacción atómica: cambia estado a `voided`, llama `RestoreStockFromSaleAction`, anula `FiscalDocument` si existe y escribe `AuditLog`).

### 4.4 Policies y permisos (C14)

- Fuente única `app/Domain/Settings/PermissionKey.php`:
  - Existentes: `PosSell` (`pos.sell`), `PosCloseOwn` (`pos.close-own`), `SalesVoid` (`sales.void`), `SalesReturn` (`sales.return`), `SettingsManage` (`settings.manage`).
  - Nuevos (si DEC-08 = A): `SalesView` (`sales.view`), `PosCloseAny` (`pos.close-any`), `CustomersManage` (`customers.manage`).
- Policies: `SalePolicy`, `CashSessionPolicy`, `CustomerPolicy`, `PaymentMethodPolicy`, `FiscalDocumentPolicy`. Cero `hasRole()`, cero `Gate::before`, cero `abort(403)`.

### 4.5 Rutas y endpoints (`routes/web.php`, middleware `auth`)

- **PWA POS (`/pos`):**
  - `GET /pos` → `PosController@index` (entrega shell Inertia `sales/PosWorkspace` + snapshot inicial de catálogo, precios, tasa BCV, métodos de pago, clientes recientes, sesión de caja activa y configuración POS).
  - `GET /pos/bootstrap` → `PosController@bootstrap` (JSON para refrescar IndexedDB al reconectar o abrir turno).
  - `POST /pos/cash-sessions` → `CashSessionController@store` (abrir caja).
  - `GET /pos/cash-sessions/current/summary` → `CashSessionController@summary` (totales esperados por método antes de cerrar).
  - `POST /pos/cash-sessions/{cashSession}/close` → `CashSessionController@close` (cerrar caja, rechaza si el cliente reporta ventas pendientes o con verificación de flujo BR-26).
  - `POST /pos/sales` → `SaleController@store` (venta online, misma lógica idempotente por `client_uuid`).
  - `POST /pos/sales/sync` → `SaleController@sync` (sincronización de cola offline BR-26).
  - `POST /pos/sales/{sale}/fiscal-document` → `FiscalDocumentController@store` (registrar factura manual posterior si DEC-07 = A).
  - `POST /pos/customers` → `CustomerController@store` (alta rápida de cliente desde POS).
- **Oficina (Filament `/admin`):**
  - `PaymentMethodResource` (CRUD métodos de pago, `settings.manage`).
  - `CustomerResource` (CRUD clientes, `customers.manage`).
  - `SaleResource` (solo lectura + detalle con desglose fiscal, pagos, vuelto, badge «Diferencia registrada» BR-26, acción «Registrar factura manual» y acción «Anular venta» con `sales.void`).
  - `CashSessionResource` (listado de sesiones abiertas/cerradas, desglose esperado vs contado vs diferencia por método, acción «Cerrar caja» con `pos.close-any`).
  - `ManageCompanySettings`: sección M5 (IGTF activado/tasa, prefijo EAN-13, obligatoriedad factura manual).

### 4.6 Pantallas y trazabilidad visual (`docs/design.md`)

Todas las pantallas usan únicamente los tokens CSS de `docs/design.md` §2 (cero hex/estilos en línea, cero emojis, cero CDN) y formato `es-VE` con `tabular-nums`.

| Pantalla / Superficie | Referencia en `docs/design/screens/` | Componentes de `docs/design.md` §3 |
|---|---|---|
| POS catálogo + pesaje/EAN-13 (móvil/tablet/desktop) | `m-vender.html`, `d-pos.html` | `AppHeader` (`brand`), `SyncStatus` (banner + chip), `ProductTile`, `TaxBadge`, `BottomSheet`, `SegmentedControl`, `WeightDisplay`, `NumericKeypad`, `MoneyAmount`, `AppButton`, `BottomNav` / panel lateral de ticket en `≥ 768px` |
| Cobro mixto + vuelto + factura manual | `m-cobro.html`, `d-pos.html` | `AppHeader` (`task`), `SyncStatus`, `MoneyAmount`, `TaxBadge`, `PaymentMethodTile`, `ListRow`, `ProgressBar`, `SegmentedControl`, `AppInput`, `AppNotice`, `StickyActionBar` |
| Ticket visual post-venta (BR-22) | `d-pos.html` (leyenda) + estructura tipo comprobante fiscal venezolano (referencia del humano 2026-11-30) | `AppHeader` (`task`), `MoneyAmount`, `TaxBadge`, `AppNotice` («El ticket no es comprobante fiscal»), `StatusBadge` («Guardada sin conexión» / «Confirmada») |

**Estructura del recibo/ticket del POS (`SaleReceipt.vue`, BR-22 + BR-23 + BR-24 + C6):**
Conservará el orden y bloques de un ticket fiscal venezolano para resultar familiar al cliente y facilitar la transición a M8, cumpliendo estrictamente **BR-22** (sin encabezado «SENIAT» ni título «FACTURA»):
1. **Encabezado de la empresa (desde `CompanySettings`, C6):** RIF (`company.rif`), razón social (`company.name`), dirección fiscal (`company.fiscal_address`), fecha y hora (`dd/mm/aaaa HH:mm:ss` en `America/Caracas`, C13) y código interno (`Recibo #: V-0001`).
2. **Datos del cliente (BR-23):** nombre/razón social, cédula/RIF, dirección (si existe), condición (`CONTADO`) y cajero/vendedor.
3. **Título y leyenda no fiscal (BR-22):** título **«RECIBO DE VENTA»** + aviso visible **«El ticket no es comprobante fiscal»** (nunca la palabra «factura» en el ticket).
4. **Detalle de artículos:** descripción + indicador `(E)` o alícuota (`16 %`), cantidad (`kg` 3 dec. o `und`), precio unitario y subtotal por línea (`tabular-nums`, `es-VE`).
5. **Resumen tributario (BR-24, BR-20):** `SUB-TOTAL`, `EXENTO (E)`, `BASE IMPONIBLE (BI G16,00 %)`, `IVA 16,00 %`, `IGTF` (solo si está activo) y `TOTAL A CANCELAR` en Bs con referencia en USD y tasa BCV usada (C13).
6. **Formas de pago y vuelto (BR-19):** listado por método utilizado (con equivalencia en la otra moneda si aplica) y vuelto entregado con su moneda.
7. **Pie:** código interno, estado («Confirmada» / «Guardada sin conexión · pendiente de sincronizar») y repetición discreta de la leyenda no fiscal. *(Sin línea de descuentos: no existe BR de descuentos en el alcance, C19.)*
| Apertura y cierre de caja (BR-21, BR-26) | Sin maqueta; patrones §3–§4 | `AppHeader` (`task`), `SyncStatus`, `ListRow`, `AppInput`, `MoneyAmount`, `StatusBadge`, `AppNotice` (`warning` si hay ventas sin sincronizar), `StickyActionBar` |
| Historial de ventas del turno (PWA) | Sin maqueta; patrones §3–§4 | `AppHeader`, `ListRow`, `StatusBadge` («Diferencia registrada» en `warning`, «Pendiente de sincronizar»), `MoneyAmount` |
| Oficina Filament (Métodos de pago, Clientes, Ventas, Cajas, Settings M5) | Tema oficina `docs/design.md` §2.5 | Componentes nativos Filament con tema del panel + `StatusBadge` semántico |

**Componentes Vue nuevos a crear en `resources/js/components/`:**
`WeightDisplay.vue`, `NumericKeypad.vue`, `BottomSheet.vue`, `SegmentedControl.vue`, `TaxBadge.vue`, `ProductTile.vue`, `PaymentMethodTile.vue`, `BottomNav.vue`, `SyncStatus.vue`.

---

## 5. Tareas

> Las rutas (`inline` / `delegated`) siguen ODD. Todas las tareas de riesgo alto (caja, cálculo monetario/fiscal, FEFO, sincronización idempotente) se desarrollan con **TDD estricto** (C16, C18).

### Tramo 1 — Base de datos, Settings, Métodos de pago y Clientes (~4 h)
- [x] **5.1.1** *(depende de DEC-01)* Si DEC-01 = B, enmendar `docs/business/business-rules.md` BR-24 en commit propio previo. *(inline)*
- [x] **5.1.2** *(BR-18, BR-19, BR-20, BR-23; depende de DEC-02, DEC-03, DEC-08)* Migraciones: `payment_methods`, `products.plu_code`, `customers`, `cash_sessions`, `cash_session_counts`, `sales`, `sale_lines`, `sale_payments`, `fiscal_documents`; nuevas claves en `SettingSeeder` y `CompanySettings`; nuevos casos en `PermissionKey` y `RolePermissionSeeder`. *(inline)*
- [x] **5.1.3** *(BR-19, BR-23; depende de 5.1.2)* Modelos, Enums, Policies y Actions de `PaymentMethod` y `Customer` (`UpsertCustomerAction` con validación cédula vs RIF + razón social), más seeder de métodos de pago y tests Pest `BR-23`. *(inline)*

### Tramo 2 — Motor de cálculo, balanza EAN-13, Inventario y Fiscal (~5 h)
- [x] **5.2.1** *(BR-01, BR-19, BR-20, BR-24, C9; depende de DEC-01, DEC-05, DEC-06)* TDD estricto: `SaleCalculator` (`BcMath\Number`, cero `float`, sin fuga de centavos: exento, base gravable, IVA por alícuota, IGTF opcional, pagos mixtos USD/Bs y vuelto en otra moneda) + suite Pest `BR-19`, `BR-20`, `BR-24`. *(inline)*
- [x] **5.2.2** *(BR-18; depende de DEC-02)* TDD: `ScaleBarcodeParser` (EAN-13 con prefijo configurable + validación dígito verificador) + tests Pest `BR-18`. *(inline)*
- [x] **5.2.3** *(BR-14, BR-17, BR-18; depende de 5.1.2, DEC-04)* Extender `ConsumeStockFefoAction` (soporte `unit = piece` y modo offline sin pérdida) + `RestoreStockFromSaleAction` (`MovementType::SaleVoid`) + tests Pest. *(inline)*
- [x] **5.2.4** *(BR-25, C7; depende de 5.1.2, DEC-07)* Módulo `Fiscal`: `FiscalGateway`, `ManualBookletFiscalGateway`, `RegisterManualInvoiceAction` (alerta de duplicado sin inventario de talonarios + contingencia tras 18-abr-2027) + tests Pest `BR-25`. *(inline)*

### Tramo 3 — Caja, Ventas, Anulación y Sincronización Backend (~6 h)
- [x] **5.3.1** *(BR-21, C12, C15; depende de 5.1.2, 5.1.3, DEC-08)* TDD estricto: `OpenCashSessionAction` y `CloseCashSessionAction` (esperado = fondo + pagos − vueltos por método, conteo, diferencias, bloqueo de edición y `AuditLog`) + tests Pest `BR-21`. *(inline)*
- [x] **5.3.2** *(BR-18 a BR-26, C5, C11; depende de 5.2.1–5.2.4, 5.3.1)* TDD estricto: `CreateSaleAction` (idempotencia por `client_uuid`, recálculo en servidor, detección de discrepancias offline, consumo FEFO, factura manual opcional) + `SyncOfflineSalesAction` + tests Pest `BR-18` a `BR-26`. *(inline)*
- [x] **5.3.3** *(BR-03, C12, C15; depende de 5.2.3, 5.3.2, DEC-09)* `VoidSaleAction` (`sales.void`: reversión de kardex `sale_void`, anulación de `FiscalDocument`, `AuditLog`) y `ReturnSaleAction` (`sales.return`: devolución parcial o total, reingreso a lote original `sale_return` o merma si no es reingresable, `AuditLog`) + tests Pest. *(inline)*
- [x] **5.3.4** *(BR-18 a BR-26; depende de 5.3.1–5.3.3)* Controladores HTTP + FormRequests + rutas `/pos/*` + payload `bootstrap` + `HandleInertiaRequests` (compartir usuario/permisos/tasa BCV) + tests Pest de endpoints y autorización C14. *(inline)*

### Tramo 4 — Oficina Filament (~3 h)
- [x] **5.4.1** *(BR-19, BR-20, BR-21, BR-23, BR-25; depende de 5.1.3, 5.3.3)* Recursos Filament `PaymentMethodResource`, `CustomerResource`, `SaleResource` (detalle fiscal + discrepancia offline + acción anular/factura manual), `CashSessionResource` (cuadre por método + cerrar caja ajena), campos `plu_code` en `ProductResource` y ajustes M5 en `ManageCompanySettings` + tests Pest. *(delegated en paralelo con 5.5.1 — superficies disjuntas)*

### Tramo 5 — Componentes UI y POS PWA (Online) (~6 h)
- [x] **5.5.1** *(design.md §3; depende de DEC-10)* Crear los 9 componentes Vue faltantes (`WeightDisplay`, `NumericKeypad`, `BottomSheet`, `SegmentedControl`, `TaxBadge`, `ProductTile`, `PaymentMethodTile`, `BottomNav`, `SyncStatus`) con tokens de `design.md` §2 + tests Vitest en `tests/js/`. *(delegated en paralelo con 5.4.1)*
- [x] **5.5.2** *(BR-18, BR-19, BR-20, BR-22, BR-23, BR-24, BR-25; depende de 5.3.4, 5.5.1)* Construir `resources/js/pages/sales/PosWorkspace.vue` y `SaleReceipt.vue` (responsive móvil `m-vender`/`m-cobro` + tablet/desktop `d-pos`): catálogo, búsqueda/PLU, hoja de peso/EAN-13, selector cliente/lista de precio, cobro mixto con vuelto USD/Bs, factura manual opcional con aviso de duplicado, recibo visual BR-22 (estructura fiscal VE sin decir «factura»), apertura y cierre de caja BR-21 + tests Vitest. *(inline)*

### Tramo 6 — Modo sin conexión (BR-26) (~6 h)
- [x] **5.6.1** *(BR-26, C1; depende de DEC-11, 5.2.1)* Motor provisional cliente `resources/js/lib/posCalculator.ts` (`BigInt`, cero `float`) + parser `scaleBarcode.ts` + almacenamiento IndexedDB `resources/js/lib/offlineDb.ts` + cola idempotente `resources/js/lib/syncQueue.ts` + tests Vitest exhaustivos (incluyendo paridad con `SaleCalculator`, idempotencia y bloqueo de cierre con pendientes). *(inline)*
- [x] **5.6.2** *(BR-26; depende de 5.5.2, 5.6.1)* `public/manifest.webmanifest`, `public/sw.js` (registro en `app.ts` / `app.blade.php`), integración completa en `PosWorkspace.vue` (`SyncStatus` banner/chip con `aria-live="polite"`, «Tasa del dd/mm», validación offline de factura repetida, badge «Diferencia registrada» y bloqueo de «Cerrar caja» con pendientes) + tests Vitest y Pest de sincronización end-to-end. *(inline)*

### Tramo 7 — Verificación C18, Review 4R y Cierre (~1 h)
- [x] **5.7.1** *(C16, C17)* Ejecutar suite completa: `./vendor/bin/sail artisan test`, `./vendor/bin/sail composer types:check`, `./vendor/bin/sail pint --test`, `./vendor/bin/sail pnpm build`, `./vendor/bin/sail pnpm test` y tests de arquitectura (`C6`, `C9`, `C14`). *(inline)*
- [x] **5.7.2** *(C18, roadmap M5)* Verificador independiente + review 4R sobre los commits de alto riesgo (cálculo monetario/fiscal, caja, sincronización offline); 9 hallazgos detectados y corregidos en `c53ce9b`, re-verificación `APROBADO`; completar §6 Evidencia y solicitar confirmación de cierre al humano (Puerta 2). *(delegated verifier)*

---

## 6. Evidencia

- **Tests por BR:**
  - **BR-18** (venta por kg, etiqueta EAN-13 con prefijo configurable y pieza entera): `tests/Unit/Sales/ScaleBarcodeParserTest.php`, `tests/Feature/Inventory/InventorySalesExtensionTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/js/offline-pos.test.ts`, `tests/js/pos-workspace.test.ts`.
  - **BR-19** (pagos mixtos Bs/USD, `Σ pagos ≥ total`, vuelto en otra moneda a tasa de la venta): `tests/Unit/Sales/SaleCalculatorTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/Feature/Sales/CashSessionTest.php`, `tests/js/offline-pos.test.ts`.
  - **BR-20** (IGTF desactivado por defecto, configurable y aplicado solo sobre porción cubierta con métodos sujetos a IGTF): `tests/Unit/Sales/SaleCalculatorTest.php`, `tests/Feature/Sales/CustomerAndPaymentMethodTest.php`, `tests/Feature/Filament/SalesResourcesTest.php`, `tests/js/offline-pos.test.ts`.
  - **BR-21** (cierre de caja esperado vs contado por método descontando vueltos, diferencias y auditoría C15): `tests/Feature/Sales/CashSessionTest.php`, `tests/Feature/Filament/SalesResourcesTest.php`.
  - **BR-22** (recibo POS con estructura venezolana que nunca dice «factura» ni «SENIAT»): `tests/js/sale-receipt.test.ts`, `tests/js/pos-workspace.test.ts`.
  - **BR-23** (consumidor final con cédula; contribuyente con RIF y razón social): `tests/Feature/Sales/CustomerAndPaymentMethodTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/Feature/Filament/SalesResourcesTest.php`.
  - **BR-24** (conversión a Bs línea por línea half-up, cierre en Bs, totales por alícuota y tasa BCV C13): `tests/Unit/Sales/SaleCalculatorTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/js/offline-pos.test.ts`.
  - **BR-25** (talonario manual opcional, carga diferida, alerta de duplicados sin inventario de talonarios y contingencia tras 18-abr-2027 vía `FiscalGateway` C7): `tests/Feature/Fiscal/ManualBookletFiscalGatewayTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/Feature/Filament/SalesResourcesTest.php`.
  - **BR-26** (PWA instalable sin dependencias nuevas, IndexedDB + Service Worker, recarga offline segura, sincronización idempotente con recálculo y registro de discrepancias, bloqueo de cierre con pendientes): `tests/Feature/Sales/SaleFlowAndSyncTest.php`, `tests/Feature/Sales/CashSessionTest.php`, `tests/js/offline-pos.test.ts`, `tests/js/pos-workspace.test.ts`, `tests/js/pos-components.test.ts`.
  - **Transversales (`BR-03`, `C6`, `C9`, `C10`, `C12`, `C14`, `C15`):** `tests/Architecture/{C6NoClientInCodeTest,C9NoFloatTest,C14NoRoleHelpersTest}.php`, `tests/Feature/Settings/UserHistoryForeignKeysTest.php`, `tests/Feature/Sales/SaleFlowAndSyncTest.php` (anulación + devoluciones parciales sucesivas sin fuga de centavos ni desborde de lotes).
- **Comandos de verificación (§2 AGENTS):**
  - `./vendor/bin/sail artisan test` → **620/620 passed** (3.692 assertions, PostgreSQL `testing`).
  - `./vendor/bin/sail composer types:check` → **0 errors** (Larastan nivel 6).
  - `./vendor/bin/sail pint --test` → **passed**.
  - `./vendor/bin/sail pnpm test` → **11/11 archivos, 78/78 passed** (Vitest).
  - `./vendor/bin/sail pnpm build` → **built in 836ms** (Vite 8).
  - **GGA pre-commit:** omitido con `--no-verify` por instrucción explícita del humano (`saltemos la verificacion gga`) debido a que `PROVIDER="gemini"` en `.gga` no tiene credenciales configuradas aún; sustituido por verificación independiente C18 / 4R completa.
- **Commits en `feat/m5-pos`:**
  - `8c13a74` — `docs(rules): enmendar BR-24 para conversion a Bs por linea y cierre en Bs`
  - `737481d` — `docs(M5): aprobar documento ODD de POS PWA offline y factura manual`
  - `bb8fc81` — `feat(M5): migraciones, settings, metodos de pago y clientes [BR-19][BR-20][BR-23]`
  - `0065432` — `feat(M5): motor de calculo, parser EAN-13, FEFO piezas/offline y modulo fiscal [BR-18][BR-19][BR-20][BR-24][BR-25]`
  - `022049a` — `feat(M5): sesiones de caja, ventas, anulacion, devolucion y API POS [BR-18..BR-26]`
  - `4260b58` — `feat(M5): recursos Filament de metodos de pago, clientes, ventas, cajas y ajustes POS [BR-18..BR-25]`
  - `6018d80` — `feat(M5): componentes Vue de design.md, PosWorkspace y recibo BR-22 [BR-18..BR-25]`
  - `51e7a68` — `feat(M5): PWA instalable, IndexedDB, cola idempotente y Service Worker offline [BR-26]`
  - `c53ce9b` — `fix(M5): corregir hallazgos C18/4R de offline, devoluciones, concurrencia y permisos [BR-21..BR-26]`
- **Verificación independiente / 4R (C18):** ronda 1 detectó 4 críticos (#1 recarga offline sin `loadSnapshot`, #2 residuo C9 y lotes C10 en devoluciones parciales sucesivas, #3 race conditions de `client_uuid` y cierre de caja, #4 autorización C14 en factura diferida) + 5 medios (#5 SW warm cache y guardia de redirects, #6 `CashSessionPolicy` `pos.close-any`, #7 método efectivo requerido para vuelto online, #8 contingencia post 18-abr-2027 y duplicado de `control_number`, #9 `parseScaled`/`formatScaled` y contraste pill IGTF). Todos corregidos en `c53ce9b`; re-verificación independiente **APROBADO (0 hallazgos bloqueantes)**.
- **Siguiente paso:** pruebas manuales del humano en tablet/escritorio (Puerta 2 de AGENTS §4.3), push/PR cuando lo autorice, y luego iniciar **M5b (Cuentas por cobrar con abonos, BR-29 a BR-35)**.
- **Log:**
  - `L1` (2026-11-30): «de acuerdo al business rules, constitutions y roadmap arranquemos con M5».
  - `L2` (2026-11-30): «respecto a los tiempos de cada feat no quiero que sea un bloquante o que eso, te detanga al ejecutar el desarrollo recuerda que esas horas son referenciasa para cobrar pero al final se llego a un acuerdo y la idea es que el sistema sea 100% funcional,optimo y quede completo». → Actualizada recomendación de DEC-09 a opción A (incluir `VoidSaleAction` y `ReturnSaleAction` completos en M5).
  - `L3` (2026-11-30): «a pesar de que el recibo no es un documento fiscal por el momento, me gustaria que conserve una estructura similar a una factura fiscal actual» (adjuntadas 3 fotos de tickets fiscales reales en VE). → Incorporada estructura de `SaleReceipt.vue` (encabezado empresa RIF/dirección desde `CompanySettings`, datos cliente, líneas con `(E)`/`%`, bloque Exento/BI/IVA/Subtotal/Total, formas de pago y pie, cumpliendo BR-22 sin decir «factura» ni «SENIAT»).
  - `L4` (2026-11-30): «el campo para cargar el nro de factura de talonario debe ser opcional... ok si dejemoslo a aparte entonces vamos con las DEC y demosle play a crear lo que falta, es importante tener consistencia en diseño y prototipo, que sea un diseño moderno intuitivo, con una experiencia de usuario optima». → Puerta 1 aprobada con `DEC-01`..`DEC-11` resueltas y M5b separado. Rama `feat/m5-pos` creada desde `main`.
  - `L5` (2026-11-30): «saltemos la verificacion gga». → Commits ejecutados con `--no-verify` manteniendo Pest, Larastan, Pint, Vitest, Vite build y verificación independiente C18/4R completos.
