<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Catalog\Unit;
use App\Domain\Inventory\Actions\RestoreStockFromSaleAction;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleReturn;
use App\Domain\Sales\Models\SaleReturnLine;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Models\AuditLog;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-03 / BR-31 / C9 / C10 / C15 / DEC-09 (A) / DEC-11 (A): registra una devolución parcial o total
 * sobre una venta (permiso sales.return), opcionalmente reingresando el stock al lote original, con
 * auditoría inmutable. Una devolución del 100 % de una venta a crédito con pago inicial reintegra el
 * pago inicial y cierra la deuda; el efectivo a devolver queda registrado en la auditoría.
 */
class ReturnSaleAction
{
    public function __construct(
        private readonly RestoreStockFromSaleAction $restoreStock,
        private readonly CustomerReceivablesQuery $receivables = new CustomerReceivablesQuery,
    ) {}

    /**
     * @param  list<array{sale_line_id: int, quantity: string, restock?: bool}>  $lines
     */
    public function execute(Sale $sale, array $lines, int $userId, string $reason): SaleReturn
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe indicar el motivo de la devolución.');
        }

        if ($lines === []) {
            throw new InvalidArgumentException('Debe indicar al menos una línea a devolver.');
        }

        return DB::transaction(function () use ($sale, $lines, $userId, $cleanReason): SaleReturn {
            // Orden canónico de bloqueos C11 (Customer -> Sale) evita carreras y deadlocks con abonos concurrentes.
            if ($sale->customer_id !== null) {
                Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first();
            }

            /** @var Sale $locked */
            $locked = Sale::query()
                ->with('lines')
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SaleStatus::Voided) {
                throw new RuntimeException('No se puede devolver productos de una venta anulada.');
            }

            /** @var array<int, SaleLine> $saleLines */
            $saleLines = $locked->lines->keyBy('id')->all();

            // Cantidades y montos ya devueltos anteriormente por línea de venta (C9: cero fuga de centavos).
            $alreadyReturned = SaleReturnLine::query()
                ->whereIn('sale_line_id', array_keys($saleLines))
                ->get(['sale_line_id', 'quantity', 'amount_ves']);

            /** @var array<int, Number> $returnedQtyByLine */
            $returnedQtyByLine = [];
            /** @var array<int, Money> $returnedAmountVesByLine */
            $returnedAmountVesByLine = [];
            foreach ($alreadyReturned as $prev) {
                $lineId = (int) $prev->sale_line_id;
                $returnedQtyByLine[$lineId] = ($returnedQtyByLine[$lineId] ?? new Number('0'))
                    + new Number((string) $prev->quantity);
                $returnedAmountVesByLine[$lineId] = ($returnedAmountVesByLine[$lineId] ?? Money::zero())
                    ->add(Money::fromString((string) $prev->amount_ves));
            }

            $preparedLines = [];
            $totalVes = Money::zero();
            $rateStr = (string) $locked->exchange_rate;

            // BR-24 / DEC-10: cada línea reintegra su base MÁS su parte del IVA de la venta.
            // La venta no guarda el IVA por línea (solo `sales.tax_total_ves`), así que se reparte entre las
            // líneas gravadas en proporción a su base y con acumulado telescópico: Σ cuotas = tax_total_ves
            // exacto (C9), de modo que Σ valores reintegrables = total_ves y una devolución del 100 % cierra
            // también el IVA de la venta. El IGTF no se reintegra (DEC-10): BR-20 lo tiene desactivado por
            // defecto y una venta a crédito no lo genera. La omisión es deliberada.
            $taxShareByLine = $this->allocateTaxToLines($locked);

            foreach ($lines as $inputLine) {
                $saleLineId = (int) $inputLine['sale_line_id'];
                $saleLine = $saleLines[$saleLineId] ?? null;

                if ($saleLine === null) {
                    throw new InvalidArgumentException('Una de las líneas seleccionadas no pertenece a esta venta.');
                }

                $qty = DecimalScale::exact((string) $inputLine['quantity'], 3);

                if ($qty->compare(new Number('0')) <= 0) {
                    throw new InvalidArgumentException('La cantidad devuelta debe ser mayor a cero.');
                }

                if ($saleLine->unit === Unit::Piece && ! str_ends_with((string) $qty, '.000')) {
                    throw new InvalidArgumentException("La cantidad devuelta por pieza de {$saleLine->product_name_snapshot} debe ser entera.");
                }

                $originalQty = new Number((string) $saleLine->quantity);
                $prevQty = $returnedQtyByLine[$saleLineId] ?? new Number('0');
                $availableToReturn = $originalQty - $prevQty;

                if ($qty->compare($availableToReturn) > 0) {
                    throw new InvalidArgumentException(
                        "No se puede devolver {$qty} de {$saleLine->product_name_snapshot}: solo quedan {$availableToReturn} disponibles."
                    );
                }

                $returnedQtyByLine[$saleLineId] = $prevQty + $qty;
                $prevAmountVes = $returnedAmountVesByLine[$saleLineId] ?? Money::zero();
                // DEC-10: base de la línea + su cuota de IVA; el reintegro de una devolución parcial es
                // proporcional a la cantidad devuelta, así que también lo es su IVA.
                $lineVes = Money::fromString((string) $saleLine->line_subtotal_ves)
                    ->add($taxShareByLine[$saleLineId] ?? Money::zero());

                // Sin fuga de centavos (C9): al devolver el saldo restante de la línea se asigna el residuo exacto;
                // en devoluciones parciales se multiplica antes de dividir y se redondea una sola vez half-up.
                if ($qty->compare($availableToReturn) === 0) {
                    $amountVes = $lineVes->sub($prevAmountVes);
                } else {
                    $amountVes = Money::rounded(($lineVes->toNumber() * $qty)->div($originalQty, 10));
                }

                $returnedAmountVesByLine[$saleLineId] = $prevAmountVes->add($amountVes);
                $totalVes = $totalVes->add($amountVes);

                $preparedLines[] = [
                    'sale_line' => $saleLine,
                    'quantity' => (string) $qty,
                    'restock' => (bool) ($inputLine['restock'] ?? true),
                    'amount_ves' => $amountVes,
                ];
            }

            // C9: el USD de la devolución se redondea UNA sola vez sobre el total en Bs, nunca por línea.
            // Cada línea recibe la diferencia entre su acumulado redondeado y el acumulado anterior, así
            // Σ línea.amount_usd = total_usd exacto, ninguna línea queda negativa, el residuo del redondeo
            // cae en una sola línea (la que cruza el medio céntimo) y una devolución del 100 % no puede
            // quedar por debajo del saldo pendiente ni superarlo por efecto del redondeo.
            $totalUsd = Money::rounded($totalVes->div($rateStr, 10));
            $allocatedUsd = Money::zero();
            $cumulativeVes = Money::zero();

            foreach ($preparedLines as $index => $preparedLine) {
                $cumulativeVes = $cumulativeVes->add($preparedLine['amount_ves']);
                $cumulativeUsd = Money::rounded($cumulativeVes->div($rateStr, 10));
                $preparedLines[$index]['amount_usd'] = $cumulativeUsd->sub($allocatedUsd);
                $allocatedUsd = $cumulativeUsd;
            }

            // BR-31 / C9 / DEC-11: la devolución nunca puede superar lo que realmente se vendió y sigue
            // sin reintegrar. El techo es el total facturado menos las devoluciones previas y los abonos
            // aplicados, o sea el saldo pendiente MÁS el pago inicial (lo que el cliente ya entregó al
            // momento de la venta); así una devolución del 100 % de una venta a crédito con pago inicial
            // reintegra el pago inicial y cierra la deuda, en vez de lanzar por exceso. Los abonos
            // posteriores no se reintegran por esta vía: cubren deuda ya reconocida y se anulan con su
            // propio flujo (DEC-04). La comparación es sobre el total en USD redondeado una sola vez.
            $pendingUsd = Money::zero();
            $cashRefundUsd = null;

            if ($locked->payment_condition === PaymentCondition::Credit) {
                $pendingUsd = $this->receivables->pendingForSale($locked);
                $refundableUsd = $this->refundableUsdForSale($locked, $pendingUsd);

                if ($totalUsd->compareTo($refundableUsd) > 0) {
                    throw new InvalidArgumentException(
                        "El monto devuelto ($ {$totalUsd->toDisplayString()}) supera el monto reintegrable de la venta ($ {$refundableUsd->toDisplayString()}): saldo pendiente más pago inicial. Los abonos ya aplicados no se reintegran con la devolución."
                    );
                }

                // DEC-11: lo que la devolución excede al saldo pendiente es dinero que el cliente ya había
                // entregado (el pago inicial) y que hay que devolverle. Se entrega FUERA del sistema: no
                // genera movimiento de caja ni egreso mientras no exista el flujo de egresos del hito de
                // caja, así que queda registrado de forma inmutable en la auditoría de la devolución (C15)
                // y es derivable del total persistido de la devolución menos el saldo pendiente previo.
                $refundOwed = $totalUsd->sub($pendingUsd);
                $cashRefundUsd = $refundOwed->isNegative() ? Money::zero() : $refundOwed;
            }

            $saleReturn = SaleReturn::create([
                'sale_id' => $locked->id,
                'user_id' => $userId,
                'reason' => $cleanReason,
                'total_ves' => $totalVes->toInternalString(),
                'total_usd' => $totalUsd->toInternalString(),
                'exchange_rate' => $rateStr,
                'returned_at' => CarbonImmutable::now('UTC'),
            ]);

            $auditLines = [];

            foreach ($preparedLines as $item) {
                /** @var SaleLine $saleLine */
                $saleLine = $item['sale_line'];

                SaleReturnLine::create([
                    'sale_return_id' => $saleReturn->id,
                    'sale_line_id' => $saleLine->id,
                    'product_id' => $saleLine->product_id,
                    'quantity' => $item['quantity'],
                    'restock' => $item['restock'],
                    'amount_ves' => $item['amount_ves']->toInternalString(),
                    'amount_usd' => $item['amount_usd']->toInternalString(),
                ]);

                if ($item['restock']) {
                    $this->restoreStock->restorePartialForReturn(
                        saleId: $locked->id,
                        saleReturnId: $saleReturn->id,
                        productId: $saleLine->product_id,
                        quantity: $item['quantity'],
                        userId: $userId,
                        reason: "Devolución de venta {$locked->code}: {$cleanReason}",
                    );
                }

                $auditLines[] = [
                    'product' => $saleLine->product_name_snapshot,
                    'quantity' => $item['quantity'],
                    'restock' => $item['restock'],
                    'amount_ves' => $item['amount_ves']->toInternalString(),
                ];
            }

            $auditAfter = [
                'sale_code' => $locked->code,
                'reason' => $cleanReason,
                'total_ves' => $totalVes->toInternalString(),
                'total_usd' => $totalUsd->toInternalString(),
                'lines' => $auditLines,
            ];

            if ($cashRefundUsd !== null && $cashRefundUsd->compareTo(Money::zero()) > 0) {
                $auditAfter['cash_refund_owed'] = [
                    'amount_usd' => $cashRefundUsd->toInternalString(),
                    'sale_pending_usd' => $pendingUsd->toInternalString(),
                    'note' => 'Reintegro en efectivo al cliente por la parte ya pagada de la venta. Se liquida fuera del sistema: no mueve la caja hasta que exista el flujo de egresos (DEC-11).',
                ];
            }

            AuditLog::create([
                'auditable_type' => 'sale_return',
                'auditable_id' => $saleReturn->id,
                'action' => 'created',
                'user_id' => $userId,
                'before' => ['sale_code' => $locked->code],
                'after' => $auditAfter,
            ]);

            return $saleReturn->load('lines.product');
        });
    }

    /**
     * BR-31 / DEC-11: monto máximo en USD que esta venta puede reintegrar todavía. Es el saldo
     * pendiente más el pago inicial recibido al momento de la venta —lo que el cliente ya entregó—,
     * es decir el total facturado menos las devoluciones previas y los abonos aplicados. Nunca supera
     * el total de la venta, así que la devolución no puede exceder lo que realmente se vendió.
     */
    private function refundableUsdForSale(Sale $sale, Money $pendingUsd): Money
    {
        $initialPaidUsd = Money::zero();

        foreach ($sale->payments as $payment) {
            $initialPaidUsd = $initialPaidUsd->add(Money::fromString((string) $payment->equivalent_usd));
        }

        $saleTotalUsd = Money::fromString((string) $sale->total_usd);
        $refundableUsd = $pendingUsd->add($initialPaidUsd);

        return $refundableUsd->compareTo($saleTotalUsd) > 0 ? $saleTotalUsd : $refundableUsd;
    }

    /**
     * Reparte `sales.tax_total_ves` entre las líneas gravadas de la venta respetando BR-24: el IVA de la
     * venta se calculó por alícuota sobre la base gravable de cada grupo, así que aquí se reconstruye cada
     * grupo y se reparte su IVA entre sus líneas en proporción a la base, con acumulado telescópico. Cada
     * cuota se redondea una sola vez contra el acumulado anterior, de modo que Σ cuotas = tax_total_ves
     * exacto (C9), el residuo del redondeo queda en una sola línea (la que cruza el medio céntimo) y nunca
     * hay cuotas negativas. El último grupo absorbe el residuo entre grupos para que la suma sea exacta.
     * Las líneas exentas o con alícuota cero no reciben IVA.
     *
     * @return array<int, Money> cuota de IVA en Bs por id de línea de venta
     */
    private function allocateTaxToLines(Sale $sale): array
    {
        $taxTotal = Money::fromString((string) $sale->tax_total_ves);
        /** @var array<string, array<int, Money>> $baseByRate */
        $baseByRate = [];

        foreach ($sale->lines as $line) {
            if ($line->is_tax_exempt) {
                continue;
            }

            $rate = (string) DecimalScale::exact((string) $line->tax_rate, 2);

            if ((new Number($rate))->compare(new Number('0')) === 0) {
                continue;
            }

            $baseByRate[$rate][$line->id] = Money::fromString((string) $line->line_subtotal_ves);
        }

        if ($baseByRate === [] || $taxTotal->compareTo(Money::zero()) === 0) {
            return [];
        }

        $shares = [];
        $allocatedToRate = Money::zero();
        $rates = array_keys($baseByRate);
        $lastRate = $rates[count($rates) - 1];

        foreach ($baseByRate as $rate => $lineBase) {
            $rateBase = Money::zero();

            foreach ($lineBase as $base) {
                $rateBase = $rateBase->add($base);
            }

            if ($rateBase->compareTo(Money::zero()) === 0) {
                continue;
            }

            // Alícuota del grupo con la fórmula de BR-24; el último grupo absorbe el residuo entre grupos.
            $rateTax = $rate === $lastRate
                ? $taxTotal->sub($allocatedToRate)
                : Money::rounded($rateBase->mul($rate)->div('100', 10));

            $allocatedToRate = $allocatedToRate->add($rateTax);

            $allocated = Money::zero();
            $cumulativeBase = Money::zero();

            foreach ($lineBase as $lineId => $base) {
                $cumulativeBase = $cumulativeBase->add($base);
                $cumulativeShare = Money::rounded(
                    $cumulativeBase->toNumber()->div($rateBase->toNumber(), 10) * $rateTax->toNumber()
                );
                $shares[$lineId] = $cumulativeShare->sub($allocated);
                $allocated = $cumulativeShare;
            }
        }

        return $shares;
    }
}
