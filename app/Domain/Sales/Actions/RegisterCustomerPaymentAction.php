<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\CustomerPaymentAllocation;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * BR-30 / BR-31 / BR-34 (DEC-02) / C9 / C11: registra un abono de cliente desde oficina.
 *
 * - Convierte abonos en Bs a USD usando la tasa BCV del día del abono (BR-30); si no existe
 *   tasa con vigencia hasta el fin de ese día (America/Caracas) el abono se rechaza, sin
 *   caer en la tasa vigente ni en una posterior (C13).
 * - Aplica automáticamente FIFO a la venta más antigua o a una venta específica elegida (BR-31).
 * - Valida estrictamente que el abono no supere el saldo pendiente y conserva suma exacta C9.
 * - No entra en sesiones de caja POS (BR-34 / DEC-02).
 */
class RegisterCustomerPaymentAction
{
    public function __construct(
        private readonly CustomerReceivablesQuery $receivables = new CustomerReceivablesQuery,
    ) {}

    /**
     * @param  array{
     *     customer_id: int,
     *     payment_method_id: int,
     *     amount: string,
     *     reference?: string|null,
     *     notes?: string|null,
     *     target_sale_id?: int|null,
     *     paid_at?: string|DateTimeInterface|null,
     * }  $data
     */
    public function execute(array $data, int $userId): CustomerPayment
    {
        $customerId = (int) $data['customer_id'];
        $paymentMethodId = (int) $data['payment_method_id'];
        $amount = Money::fromString((string) $data['amount']);

        if ($amount->compareTo(Money::zero()) <= 0) {
            throw new InvalidArgumentException('El monto del abono debe ser mayor a cero.');
        }

        $method = PaymentMethod::query()->find($paymentMethodId);

        if ($method === null || ! $method->is_active) {
            throw new InvalidArgumentException('El método de pago seleccionado no está disponible.');
        }

        $reference = isset($data['reference']) && trim((string) $data['reference']) !== ''
            ? trim((string) $data['reference'])
            : null;

        if ($method->requires_reference && $reference === null) {
            throw new InvalidArgumentException("El método {$method->name} requiere número de referencia.");
        }

        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;

        $paidAt = $this->resolvePaidAt($data['paid_at'] ?? null);

        $targetSaleId = isset($data['target_sale_id']) && (int) $data['target_sale_id'] > 0
            ? (int) $data['target_sale_id']
            : null;

        return DB::transaction(function () use (
            $customerId,
            $method,
            $amount,
            $reference,
            $notes,
            $paidAt,
            $targetSaleId,
            $userId,
        ): CustomerPayment {
            /** @var Customer|null $customer */
            $customer = Customer::query()
                ->whereKey($customerId)
                ->lockForUpdate()
                ->first();

            if ($customer === null) {
                throw new InvalidArgumentException('El cliente seleccionado no existe.');
            }

            $rateModel = $this->resolveRateForDate($paidAt);

            $rateStr = (string) $rateModel->rate;
            $rateDate = $rateModel->effective_at->setTimezone(DisplayTimezone::CARACAS)->toDateString();

            if ($method->currency === 'VES') {
                $amountVes = $amount;
                $amountUsd = Money::rounded($amount->div($rateStr, 10));

                if ($amountUsd->compareTo(Money::zero()) <= 0) {
                    throw new InvalidArgumentException('El monto convertido a USD debe ser mayor a cero.');
                }
            } else {
                $amountUsd = $amount;
                $amountVes = Money::rounded($amount->mul($rateStr));
            }

            $openSales = $this->receivables->openCreditSalesForCustomer($customer->id, $paidAt, lockForUpdate: true);

            if ($openSales->isEmpty()) {
                throw new InvalidArgumentException('El cliente no tiene ventas a crédito con saldo pendiente.');
            }

            $allocationsPlan = $this->buildAllocationsPlan($openSales, $amountUsd, $targetSaleId);

            $payment = CustomerPayment::create([
                'code' => $this->nextPaymentCode(),
                'customer_id' => $customer->id,
                'payment_method_id' => $method->id,
                'user_id' => $userId,
                'status' => CustomerPaymentStatus::Confirmed,
                'currency' => $method->currency,
                'amount' => $amount->toInternalString(),
                'exchange_rate' => $rateStr,
                'exchange_rate_date' => $rateDate,
                'amount_usd' => $amountUsd->toInternalString(),
                'amount_ves' => $amountVes->toInternalString(),
                'reference' => $reference,
                'notes' => $notes,
                'paid_at' => $paidAt,
            ]);

            $allocatedSum = Money::zero();

            foreach ($allocationsPlan as $item) {
                CustomerPaymentAllocation::create([
                    'customer_payment_id' => $payment->id,
                    'sale_id' => $item['sale_id'],
                    'amount_usd' => $item['amount_usd']->toInternalString(),
                ]);
                $allocatedSum = $allocatedSum->add($item['amount_usd']);
            }

            // Invariante C9: la suma aplicada debe igualar exactamente el monto USD del abono.
            if (! $allocatedSum->equals($amountUsd)) {
                throw new LogicException('La suma de aplicaciones del abono no coincide con su monto en USD.');
            }

            return $payment->load(['customer', 'paymentMethod', 'user', 'allocations.sale']);
        });
    }

    /**
     * @param  Collection<int, array{
     *     sale_id: int,
     *     code: string,
     *     sold_at: CarbonImmutable,
     *     due_at: ?CarbonImmutable,
     *     total_usd: string,
     *     credit_amount_usd: string,
     *     returned_usd: string,
     *     paid_usd: string,
     *     pending_usd: string,
     *     days_overdue: int,
     *     is_overdue: bool,
     * }>  $openSales
     * @return list<array{sale_id: int, amount_usd: Money}>
     */
    private function buildAllocationsPlan(Collection $openSales, Money $amountUsd, ?int $targetSaleId): array
    {
        if ($targetSaleId !== null) {
            $target = $openSales->firstWhere('sale_id', $targetSaleId);

            if ($target === null) {
                throw new InvalidArgumentException('La venta seleccionada no pertenece a este cliente o no tiene saldo pendiente.');
            }

            $targetPending = Money::fromString($target['pending_usd']);

            if ($amountUsd->compareTo($targetPending) > 0) {
                throw new InvalidArgumentException(
                    "El abono ($ {$amountUsd->toDisplayString()}) supera el saldo pendiente de la venta {$target['code']} ($ {$targetPending->toDisplayString()})."
                );
            }

            return [[
                'sale_id' => $targetSaleId,
                'amount_usd' => $amountUsd,
            ]];
        }

        $totalPending = $openSales->reduce(
            fn (Money $carry, array $sale): Money => $carry->add(Money::fromString($sale['pending_usd'])),
            Money::zero(),
        );

        if ($amountUsd->compareTo($totalPending) > 0) {
            throw new InvalidArgumentException(
                "El abono ($ {$amountUsd->toDisplayString()}) supera el saldo pendiente del cliente ($ {$totalPending->toDisplayString()})."
            );
        }

        $remaining = $amountUsd;
        $plan = [];

        foreach ($openSales as $sale) {
            if ($remaining->compareTo(Money::zero()) <= 0) {
                break;
            }

            $pending = Money::fromString($sale['pending_usd']);
            $take = $remaining->compareTo($pending) < 0 ? $remaining : $pending;

            $plan[] = [
                'sale_id' => (int) $sale['sale_id'],
                'amount_usd' => $take,
            ];

            $remaining = $remaining->sub($take);
        }

        return $plan;
    }

    private function resolveRateForDate(CarbonImmutable $paidAt): ExchangeRate
    {
        $caracas = $paidAt->setTimezone(DisplayTimezone::CARACAS);
        $endOfDayUtc = $caracas->endOfDay()->utc();

        $rate = ExchangeRate::query()
            ->where('effective_at', '<=', $endOfDayUtc)
            ->orderByDesc('effective_at')
            ->first();

        if ($rate === null) {
            throw new RuntimeException(
                "No hay una tasa BCV registrada para la fecha del abono ({$caracas->format('d/m/Y')}). El abono no se puede registrar."
            );
        }

        return $rate;
    }

    /**
     * C13: contrato único de zona horaria para `paid_at`; los llamadores no vuelven a convertirla.
     * - Un `DateTimeInterface` ya es un instante absoluto: se guarda en UTC tal cual.
     * - Una cadena sin offset es hora de pared de America/Caracas (la que se escribe en oficina).
     * - Una cadena con offset explícito (`Z`, `-04:00`) conserva su instante.
     */
    private function resolvePaidAt(mixed $raw): CarbonImmutable
    {
        if ($raw instanceof DateTimeInterface) {
            return CarbonImmutable::instance($raw)->utc();
        }

        if (is_string($raw) && trim($raw) !== '') {
            return CarbonImmutable::parse(trim($raw), DisplayTimezone::CARACAS)->utc();
        }

        return CarbonImmutable::now('UTC');
    }

    private function nextPaymentCode(): string
    {
        // DEC-08 (A): advisory lock transaccional por recurso de correlativo. Serializa el cálculo
        // de max(id) + 1 sin bloquear los INSERT/UPDATE concurrentes de `customer_payments`.
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['customer_payments:code']);
        $nextId = ((int) CustomerPayment::query()->max('id')) + 1;

        return 'AB-'.str_pad((string) $nextId, 6, '0', STR_PAD_LEFT);
    }
}
