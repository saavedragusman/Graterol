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
 * BR-03 / C9 / C10 / C15 / DEC-09 (A): registra una devolución parcial o total sobre una venta
 * (permiso sales.return), opcionalmente reingresando el stock al lote original, con auditoría inmutable.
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
            $totalUsd = Money::zero();
            $rateStr = (string) $locked->exchange_rate;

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
                $lineVes = Money::fromString((string) $saleLine->line_subtotal_ves);

                // Sin fuga de centavos (C9): al devolver el saldo restante de la línea se asigna el residuo exacto;
                // en devoluciones parciales se multiplica antes de dividir y se redondea una sola vez half-up.
                if ($qty->compare($availableToReturn) === 0) {
                    $amountVes = $lineVes->sub($prevAmountVes);
                } else {
                    $amountVes = Money::rounded(($lineVes->toNumber() * $qty)->div($originalQty, 10));
                }

                $returnedAmountVesByLine[$saleLineId] = $prevAmountVes->add($amountVes);

                $amountUsd = Money::rounded($amountVes->div($rateStr, 10));
                $totalVes = $totalVes->add($amountVes);
                $totalUsd = $totalUsd->add($amountUsd);

                $preparedLines[] = [
                    'sale_line' => $saleLine,
                    'quantity' => (string) $qty,
                    'restock' => (bool) ($inputLine['restock'] ?? true),
                    'amount_ves' => $amountVes,
                    'amount_usd' => $amountUsd,
                ];
            }

            if ($locked->payment_condition === PaymentCondition::Credit) {
                $pendingUsd = $this->receivables->pendingForSale($locked);

                $allFullyReturned = true;
                foreach ($saleLines as $sLine) {
                    $returnedQty = $returnedQtyByLine[$sLine->id] ?? new Number('0');
                    if ($returnedQty->compare(new Number((string) $sLine->quantity)) !== 0) {
                        $allFullyReturned = false;
                        break;
                    }
                }

                // C9: si se devuelve el 100 % de una venta a crédito sin abonos ni pago inicial y la suma
                // por línea difiere por redondeo del total en USD del documento, se ajusta la última línea.
                if (
                    $allFullyReturned
                    && Money::fromString((string) $locked->paid_total_ves)->compareTo(Money::zero()) === 0
                    && Money::fromString((string) $locked->tax_total_ves)->compareTo(Money::zero()) === 0
                    && Money::fromString((string) $locked->igtf_amount_ves)->compareTo(Money::zero()) === 0
                    && $locked->returns()->doesntExist()
                    && $totalUsd->compareTo($pendingUsd) > 0
                    && $totalUsd->sub($pendingUsd)->compareTo(Money::fromString('0.05')) <= 0
                ) {
                    $diff = $totalUsd->sub($pendingUsd);
                    $lastIdx = count($preparedLines) - 1;
                    $adjustedLast = $preparedLines[$lastIdx]['amount_usd']->sub($diff);
                    if (! $adjustedLast->isNegative()) {
                        $preparedLines[$lastIdx]['amount_usd'] = $adjustedLast;
                        $totalUsd = $pendingUsd;
                    }
                }

                if ($totalUsd->compareTo($pendingUsd) > 0) {
                    throw new InvalidArgumentException(
                        "El monto devuelto ($ {$totalUsd->toDisplayString()}) supera el saldo pendiente de la venta a crédito ($ {$pendingUsd->toDisplayString()})."
                    );
                }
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

            AuditLog::create([
                'auditable_type' => 'sale_return',
                'auditable_id' => $saleReturn->id,
                'action' => 'created',
                'user_id' => $userId,
                'before' => ['sale_code' => $locked->code],
                'after' => [
                    'sale_code' => $locked->code,
                    'reason' => $cleanReason,
                    'total_ves' => $totalVes->toInternalString(),
                    'total_usd' => $totalUsd->toInternalString(),
                    'lines' => $auditLines,
                ],
            ]);

            return $saleReturn->load('lines.product');
        });
    }
}
