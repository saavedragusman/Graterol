# Reglas de negocio

Cada regla se verifica con un test Pest que lleva su ID (C16). `[abierto]` = pendiente del contador o del cliente; se implementa como configuración con el valor por defecto indicado.

## General
- **BR-01** Peso en kg con 3 decimales; montos de dinero con 2 decimales exactos, sin redondear al sumar (3,99 + 3,99 = 7,98). Solo se redondea donde un cálculo crea el monto: al centavo más cercano (half-up), una sola vez (excepción: el reparto de costos del despiece, BR-12). El precio y el costo por kg son valores unitarios y conservan 4 decimales. Decisión del humano, 2026-11-20.
- **BR-02** La tasa BCV es diaria: carga automática con respaldo manual. Cada operación guarda la tasa que usó. La tasa se guarda y se usa con 2 decimales (redondeo half-up al cargarla), no con los 4 de la fuente; decisión del humano, 2026-11-20.
- **BR-03** Roles iniciales como conjuntos de permisos `module.action` (C14): administrador (todos los permisos asignados), cajero (POS y su propio cierre) y carnicero (recepción y despiece). Anular o devolver requiere un permiso propio, que de inicio solo tiene el administrador.

## Catálogo
- **BR-04** Tipos de producto: materia prima, derivado y reventa. Unidad: kg o pieza. Listas de precio: detal y mayor.
- **BR-05** El IVA va por producto. Pollo, res y cerdo en estado natural, refrigerados o congelados: exentos. Charcutería: `[abierto]`, 16 % por defecto.

## Compras
- **BR-06** Toda recepción se pesa. La diferencia entre el peso recibido y el facturado por el proveedor queda registrada.
- **BR-07** Costo del lote = compra + flete + otros costos asignados. El lote nace en la recepción.

## Despiece
- **BR-08** Cada materia prima tiene una plantilla: cortes con % estándar más merma esperada, que suman 100 %.
- **BR-09** Cada orden de despiece registra el lote, los kg de entrada y el carnicero, y muestra los kg esperados por corte.
- **BR-10** Merma real = kg de entrada − Σ kg de salida. Si las salidas superan la entrada, la orden se rechaza.
- **BR-11** Se alerta cuando un corte se desvía de la plantilla más que el umbral configurado (2 puntos por defecto).
- **BR-12** Costeo por valor relativo de mercado: `Costo_i = C_total × (kg_i·p_i) / Σ(kg_j·p_j)`. La merma no lleva costo. Cada `Costo_i` se calcula con 4 decimales y luego se redondea al centavo (half-up); el residuo de cada paso (primero a 4 decimales, luego al centavo) va al corte de mayor valor, para que Σ costos = C_total exacto. Es la única excepción a «redondear una sola vez» (BR-01) y es necesaria para reproducir el caso dorado de BR-13; decisión del humano, 2026-11-20.
- **BR-13** Caso dorado: 20 kg de pollo a US$ 56,00 → filete 24,57 · muslo 19,16 · alas 5,51 · carapacho 4,16 · hígado y molleja 2,36 · piel 0,24 (tabla de la propuesta técnica).

## Inventario
- **BR-14** Stock = Σ movimientos por lote. Las salidas consumen primero el lote que vence antes (FEFO) y toman su costo.
- **BR-15** Mermas tipificadas, siempre con motivo y responsable: deshidratación, rebanado, vencimiento o decomiso, y ajuste por conteo.
- **BR-16** El conteo físico con pesaje genera un ajuste por la diferencia.
- **BR-17** Venta sin stock suficiente: por defecto se bloquea (se rechaza sin escribir nada). Un interruptor de configuración permite venderla, con alerta de ajuste pendiente. Decisión del humano, 2026-11-23.

## Ventas y POS
- **BR-18** Venta por kg (peso digitado o etiqueta EAN-13 de balanza con prefijo configurable) o por pieza.
- **BR-19** Pagos mixtos en Bs y divisas: Σ pagos ≥ total, salvo en una venta a crédito (BR-29). El vuelto puede darse en otra moneda, a la tasa de la venta.
- **BR-20** IGTF: `[abierto]`, desactivado por defecto.
- **BR-21** El cierre de caja compara lo esperado con lo contado por método de pago y registra la diferencia.
- **BR-22** El ticket del POS no es comprobante fiscal y nunca dice «factura».
- **BR-23** Cliente: consumidor final con cédula; contribuyente con RIF y razón social.

## Facturación
- **BR-24** Cada venta facturada guarda los totales por alícuota (base, exento con «(E)», IVA). Los precios de referencia en divisa se convierten a Bs por línea (`cantidad × precio_usd × tasa`, redondeado una sola vez al centavo half-up) y el documento cierra en Bs como suma exacta de sus líneas; el IVA se calcula sobre el subtotal en Bs de cada alícuota (redondeado una sola vez al centavo half-up) y se guardan también el total equivalente en divisa y la tasa BCV usada (C13). Enmendada por DEC-01 (B), 2026-11-30.
- **BR-25** MVP: en cada venta se registra el n.º de factura y de control del talonario manual. Se alerta si el número ya fue usado. No se lleva inventario de talonarios. El facturero manual se usa hasta el **18-abr-2027**; después solo valen los formatos de contingencia.
- **BR-27** Fase 2: estados `borrador → pendiente → aceptado | rechazado → anulado`. El envío es idempotente (referencia única) y la evidencia se guarda 10 años. Una nota de crédito o débito usa el mismo medio que su factura.

## Venta sin conexión
- **BR-26** El POS vende sin internet con su copia local de catálogo, precios y tasa del día, que se actualiza cada vez que hay conexión. Cada venta hecha sin conexión lleva un identificador único generado en el dispositivo y queda en cola. Al volver la conexión se sincroniza: el servidor recalcula (C5), registra cualquier diferencia de precio o tasa, y nunca duplica una venta. No se puede cerrar caja mientras haya ventas pendientes de sincronizar.

## Cuentas por cobrar
- **BR-29** Solo se vende a crédito a clientes registrados y autorizados, cada uno con días de plazo y un límite de crédito en USD opcional (si no se fija, no bloquea por monto). La venta puede ser a crédito total o con un pago inicial. Vender a crédito requiere un permiso propio. La venta a crédito necesita conexión: sin internet solo se vende de contado. Enmendada por DEC-06 (A), 2026-12-04.
- **BR-30** La deuda se registra en USD. Un abono en Bs se convierte a la tasa BCV del día del abono, y esa tasa queda guardada en el abono.
- **BR-31** Los abonos pueden ser parciales, con cualquier método de pago y en cualquier moneda, hasta saldar la deuda. Se aplican primero a la venta a crédito más antigua, salvo que se elija una venta específica. Un abono no puede superar el saldo pendiente del cliente.
- **BR-32** Si el cliente tiene límite de crédito configurado y una venta a crédito haría superarlo, se bloquea; solo un usuario con el permiso de autorización puede aprobarla, y la aprobación queda auditada. Al vencer el plazo se genera una alerta, sin bloquear al cliente. Enmendada por DEC-06 (A), 2026-12-04.
- **BR-33** No hay intereses ni recargos por mora.
- **BR-34** Los abonos se registran únicamente desde la oficina (con conexión) y no entran en el cierre de caja del POS, manteniendo separada la cobranza de clientes de las operaciones de mostrador. Enmendada por DEC-02, 2026-12-04.
- **BR-35** Cada cliente tiene estado de cuenta (ventas a crédito, abonos y saldo). El reporte de cuentas por cobrar agrupa los saldos por antigüedad: al día, 1–15, 16–30 y más de 30 días vencidos.

## Reportes
- **BR-28** Margen por corte = precio de venta − costo asignado (BR-12). El rendimiento real se compara con la plantilla por orden, por materia prima y por carnicero.
