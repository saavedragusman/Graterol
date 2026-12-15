<?php

declare(strict_types=1);

namespace App\Domain\Sales\Queries;

use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\CustomerPaymentAllocation;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleReturn;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * BR-29 a BR-35 / C5 / C9: única fuente de cálculo de saldos por cobrar, estado de cuenta
 * y reporte por antigüedad. Nunca se almacena un saldo desnormalizado en `customers`.
 */
class CustomerReceivablesQuery
{
    /**
     * Saldo total pendiente en USD de un cliente (ventas a crédito confirmadas − devoluciones − abonos confirmados).
     */
    public function balanceForCustomer(int $customerId): Money
    {
        return $this->openCreditSalesForCustomer($customerId)
            ->reduce(
                fn (Money $carry, array $sale): Money => $carry->add(Money::fromString($sale['pending_usd'])),
                Money::zero(),
            );
    }

    /**
     * Saldo pendiente en USD de una venta a crédito específica.
     */
    public function pendingForSale(Sale $sale): Money
    {
        if ($sale->payment_condition !== PaymentCondition::Credit || $sale->status !== SaleStatus::Confirmed) {
            return Money::zero();
        }

        $creditUsd = Money::fromString((string) $sale->credit_amount_usd);

        $returnedUsd = $this->sumReturnsForSales([$sale->id])[$sale->id] ?? Money::zero();
        $paidUsd = $this->sumAllocationsForSales([$sale->id])[$sale->id] ?? Money::zero();

        $pending = $creditUsd->sub($returnedUsd)->sub($paidUsd);

        return $pending->isNegative() ? Money::zero() : $pending;
    }

    /**
     * BR-31 / C9 / DEC-11: monto máximo reintegrable en USD para una venta a crédito:
     * total facturado menos devoluciones previas y abonos confirmados (recortado a >= 0).
     * Evita volver a sumar el pago inicial cuando una devolución parcial previa ya lo
     * consumió parcial o totalmente.
     */
    public function refundableForSale(Sale $sale): Money
    {
        if ($sale->payment_condition !== PaymentCondition::Credit || $sale->status !== SaleStatus::Confirmed) {
            return Money::zero();
        }

        $saleTotalUsd = Money::fromString((string) $sale->total_usd);
        $returnedUsd = $this->sumReturnsForSales([$sale->id])[$sale->id] ?? Money::zero();
        $paidUsd = $this->sumAllocationsForSales([$sale->id])[$sale->id] ?? Money::zero();

        $refundable = $saleTotalUsd->sub($returnedUsd)->sub($paidUsd);

        return $refundable->isNegative() ? Money::zero() : $refundable;
    }

    /**
     * Ventas a crédito con saldo pendiente > 0 ordenadas FIFO (sold_at ASC, id ASC).
     *
     * @return Collection<int, array{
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
     * }>
     */
    public function openCreditSalesForCustomer(int $customerId, ?CarbonImmutable $asOf = null, bool $lockForUpdate = false): Collection
    {
        $query = Sale::query()
            ->where('customer_id', $customerId)
            ->where('payment_condition', PaymentCondition::Credit->value)
            ->where('status', SaleStatus::Confirmed->value)
            ->orderBy('sold_at')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $sales = $query->get();

        if ($sales->isEmpty()) {
            return collect();
        }

        $saleIds = $sales->pluck('id')->all();
        $returnsBySale = $this->sumReturnsForSales($saleIds);
        $paidBySale = $this->sumAllocationsForSales($saleIds);
        $todayCaracas = $this->caracasToday($asOf);

        return $sales->map(function (Sale $sale) use ($returnsBySale, $paidBySale, $todayCaracas): array {
            $credit = Money::fromString((string) $sale->credit_amount_usd);
            $returned = $returnsBySale[$sale->id] ?? Money::zero();
            $paid = $paidBySale[$sale->id] ?? Money::zero();
            $pending = $credit->sub($returned)->sub($paid);

            if ($pending->isNegative()) {
                $pending = Money::zero();
            }

            $dueAt = $sale->credit_due_at !== null
                ? CarbonImmutable::parse($sale->credit_due_at->toDateString(), DisplayTimezone::CARACAS)->startOfDay()
                : null;

            $daysOverdue = ($dueAt !== null && $todayCaracas->gt($dueAt))
                ? (int) $dueAt->diffInDays($todayCaracas)
                : 0;

            return [
                'sale_id' => $sale->id,
                'code' => $sale->code,
                'sold_at' => $sale->sold_at,
                'due_at' => $dueAt,
                'total_usd' => (string) $sale->total_usd,
                'credit_amount_usd' => $credit->toInternalString(),
                'returned_usd' => $returned->toInternalString(),
                'paid_usd' => $paid->toInternalString(),
                'pending_usd' => $pending->toInternalString(),
                'days_overdue' => $daysOverdue,
                'is_overdue' => $daysOverdue > 0,
            ];
        })->filter(fn (array $row): bool => Money::fromString($row['pending_usd'])->compareTo(Money::zero()) > 0)->values();
    }

    /**
     * Resumen por lotes de clientes para Bootstrap POS y listados sin consultas N+1.
     *
     * @param  list<int>  $customerIds
     * @return array<int, array{balance_usd: string, overdue_usd: string, overdue_count: int}>
     */
    public function summaryForCustomers(array $customerIds, ?CarbonImmutable $asOf = null): array
    {
        $summary = [];

        foreach ($customerIds as $id) {
            $summary[$id] = [
                'balance_usd' => '0.00',
                'overdue_usd' => '0.00',
                'overdue_count' => 0,
            ];
        }

        if ($customerIds === []) {
            return $summary;
        }

        $sales = Sale::query()
            ->whereIn('customer_id', $customerIds)
            ->where('payment_condition', PaymentCondition::Credit->value)
            ->where('status', SaleStatus::Confirmed->value)
            ->get(['id', 'customer_id', 'credit_amount_usd', 'credit_due_at']);

        if ($sales->isEmpty()) {
            return $summary;
        }

        $saleIds = $sales->pluck('id')->all();
        $returnsBySale = $this->sumReturnsForSales($saleIds);
        $paidBySale = $this->sumAllocationsForSales($saleIds);
        $todayCaracas = $this->caracasToday($asOf);

        /** @var array<int, Money> $balances */
        $balances = [];
        /** @var array<int, Money> $overdues */
        $overdues = [];
        /** @var array<int, int> $overdueCounts */
        $overdueCounts = [];

        foreach ($sales as $sale) {
            if ($sale->customer_id === null) {
                continue;
            }

            $pending = Money::fromString((string) $sale->credit_amount_usd)
                ->sub($returnsBySale[$sale->id] ?? Money::zero())
                ->sub($paidBySale[$sale->id] ?? Money::zero());

            if ($pending->compareTo(Money::zero()) <= 0) {
                continue;
            }

            $cid = (int) $sale->customer_id;
            $balances[$cid] = ($balances[$cid] ?? Money::zero())->add($pending);

            $dueAt = $sale->credit_due_at !== null
                ? CarbonImmutable::parse($sale->credit_due_at->toDateString(), DisplayTimezone::CARACAS)->startOfDay()
                : null;

            if ($dueAt !== null && $todayCaracas->gt($dueAt)) {
                $overdues[$cid] = ($overdues[$cid] ?? Money::zero())->add($pending);
                $overdueCounts[$cid] = ($overdueCounts[$cid] ?? 0) + 1;
            }
        }

        foreach ($customerIds as $cid) {
            $summary[$cid] = [
                'balance_usd' => ($balances[$cid] ?? Money::zero())->toInternalString(),
                'overdue_usd' => ($overdues[$cid] ?? Money::zero())->toInternalString(),
                'overdue_count' => $overdueCounts[$cid] ?? 0,
            ];
        }

        return $summary;
    }

    /**
     * Agrega en una sola consulta SQL (sin N+1) el saldo pendiente y conteo de vencidas
     * para listados paginados de clientes (`credit_balance_usd`, `credit_overdue_count`).
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function scopeTableSummary(Builder $query, ?CarbonImmutable $asOf = null): Builder
    {
        $todayDate = $this->caracasToday($asOf)->toDateString();

        $returnsSub = DB::table('sale_returns')
            ->selectRaw('sale_id, COALESCE(SUM(total_usd), 0) AS returned_usd')
            ->groupBy('sale_id');

        $allocsSub = DB::table('customer_payment_allocations')
            ->join('customer_payments', 'customer_payments.id', '=', 'customer_payment_allocations.customer_payment_id')
            ->where('customer_payments.status', CustomerPaymentStatus::Confirmed->value)
            ->selectRaw('customer_payment_allocations.sale_id, COALESCE(SUM(customer_payment_allocations.amount_usd), 0) AS paid_usd')
            ->groupBy('customer_payment_allocations.sale_id');

        $pendingExpr = 'GREATEST(0, sales.credit_amount_usd - COALESCE(ret.returned_usd, 0) - COALESCE(alloc.paid_usd, 0))';

        $perCustomer = DB::table('sales')
            ->leftJoinSub($returnsSub, 'ret', 'ret.sale_id', '=', 'sales.id')
            ->leftJoinSub($allocsSub, 'alloc', 'alloc.sale_id', '=', 'sales.id')
            ->where('sales.payment_condition', PaymentCondition::Credit->value)
            ->where('sales.status', SaleStatus::Confirmed->value)
            ->whereNotNull('sales.customer_id')
            ->selectRaw("sales.customer_id, COALESCE(SUM({$pendingExpr}), 0) AS balance_usd")
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN sales.credit_due_at IS NOT NULL AND sales.credit_due_at < ? AND {$pendingExpr} > 0 THEN 1 ELSE 0 END), 0) AS overdue_count",
                [$todayDate]
            )
            ->groupBy('sales.customer_id');

        return $query
            ->leftJoinSub($perCustomer, 'receivables', 'receivables.customer_id', '=', 'customers.id')
            ->select('customers.*')
            ->selectRaw('COALESCE(receivables.balance_usd, 0) AS credit_balance_usd')
            ->selectRaw('COALESCE(receivables.overdue_count, 0) AS credit_overdue_count');
    }

    /**
     * BR-35: estado de cuenta completo del cliente (ventas a crédito, devoluciones, abonos y saldo).
     *
     * @return array{
     *     balance_usd: string,
     *     overdue_usd: string,
     *     available_usd: ?string,
     *     open_sales: Collection<int, array{
     *         sale_id: int,
     *         code: string,
     *         sold_at: CarbonImmutable,
     *         due_at: ?CarbonImmutable,
     *         total_usd: string,
     *         credit_amount_usd: string,
     *         returned_usd: string,
     *         paid_usd: string,
     *         pending_usd: string,
     *         days_overdue: int,
     *         is_overdue: bool,
     *     }>,
     *     payments: EloquentCollection<int, CustomerPayment>,
     *     entries: list<array{
     *         type: string,
     *         reference: string,
     *         description: string,
     *         occurred_at: CarbonImmutable,
     *         debit_usd: string,
     *         credit_usd: string,
     *         running_balance_usd: string,
     *         meta: ?string,
     *     }>,
     * }
     */
    public function statementForCustomer(int $customerId, ?CarbonImmutable $asOf = null): array
    {
        $customer = Customer::query()->findOrFail($customerId);
        $openSales = $this->openCreditSalesForCustomer($customerId, $asOf);

        $balance = Money::zero();
        $overdue = Money::zero();

        foreach ($openSales as $row) {
            $pending = Money::fromString($row['pending_usd']);
            $balance = $balance->add($pending);

            if ($row['is_overdue']) {
                $overdue = $overdue->add($pending);
            }
        }

        $available = null;
        if ($customer->credit_authorized && $customer->credit_limit_usd !== null) {
            $diff = Money::fromString((string) $customer->credit_limit_usd)->sub($balance);
            $available = ($diff->isNegative() ? Money::zero() : $diff)->toInternalString();
        }

        $creditSales = Sale::query()
            ->with('returns')
            ->where('customer_id', $customerId)
            ->where('payment_condition', PaymentCondition::Credit->value)
            ->where('status', SaleStatus::Confirmed->value)
            ->get();

        $payments = CustomerPayment::query()
            ->with(['paymentMethod', 'user', 'voidedByUser', 'allocations.sale'])
            ->where('customer_id', $customerId)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        $timeline = [];

        foreach ($creditSales as $sale) {
            $dueLabel = $sale->credit_due_at !== null
                ? 'Vence '.$sale->credit_due_at->format('d/m/Y')
                : null;

            $timeline[] = [
                'type' => 'sale',
                'sale_id' => $sale->id,
                'reference' => $sale->code,
                'description' => 'Venta a crédito'.($sale->total_usd !== $sale->credit_amount_usd ? ' (saldo financiado)' : ''),
                'occurred_at' => $sale->sold_at,
                'order' => 1,
                'id' => $sale->id,
                'debit' => Money::fromString((string) $sale->credit_amount_usd),
                'credit' => Money::zero(),
                'allocations' => [],
                'meta' => $dueLabel,
            ];

            foreach ($sale->returns as $return) {
                $timeline[] = [
                    'type' => 'return',
                    'sale_id' => $sale->id,
                    'reference' => $sale->code,
                    'description' => 'Devolución sobre venta a crédito',
                    'occurred_at' => $return->returned_at,
                    'order' => 2,
                    'id' => $return->id,
                    'debit' => Money::zero(),
                    'credit' => Money::fromString((string) $return->total_usd),
                    'allocations' => [],
                    'meta' => $return->reason,
                ];
            }
        }

        foreach ($payments as $payment) {
            if ($payment->status !== CustomerPaymentStatus::Confirmed) {
                continue;
            }

            $methodName = $payment->paymentMethod !== null ? $payment->paymentMethod->name : 'Pago';
            $rateText = Money::rounded((string) $payment->exchange_rate)->toDisplayString();
            $meta = $payment->currency === 'VES'
                ? 'Bs '.Money::fromString((string) $payment->amount)->toDisplayString()." · tasa {$rateText}"
                : "Tasa {$rateText}";

            $paymentAllocations = [];
            foreach ($payment->allocations as $allocation) {
                $paymentAllocations[] = [
                    'sale_id' => (int) $allocation->sale_id,
                    'amount' => Money::fromString((string) $allocation->amount_usd),
                ];
            }

            $timeline[] = [
                'type' => 'payment',
                'sale_id' => null,
                'reference' => $payment->code,
                'description' => "Abono ({$methodName})",
                'occurred_at' => $payment->paid_at,
                'order' => 3,
                'id' => $payment->id,
                'debit' => Money::zero(),
                'credit' => Money::fromString((string) $payment->amount_usd),
                'allocations' => $paymentAllocations,
                'meta' => $meta,
            ];
        }

        usort($timeline, static function (array $a, array $b): int {
            $cmp = $a['occurred_at']->getTimestamp() <=> $b['occurred_at']->getTimestamp();
            if ($cmp !== 0) {
                return $cmp;
            }

            $orderCmp = $a['order'] <=> $b['order'];
            if ($orderCmp !== 0) {
                return $orderCmp;
            }

            return $a['id'] <=> $b['id'];
        });

        $saleIds = $creditSales->pluck('id')->all();
        $paidBySale = $this->sumAllocationsForSales($saleIds);

        /** @var array<int, Money> $returnDebtCapBySale */
        $returnDebtCapBySale = [];
        foreach ($creditSales as $sale) {
            $creditUsd = Money::fromString((string) $sale->credit_amount_usd);
            $paidUsd = $paidBySale[$sale->id] ?? Money::zero();
            $cap = $creditUsd->sub($paidUsd);
            $returnDebtCapBySale[$sale->id] = $cap->isNegative() ? Money::zero() : $cap;
        }

        $running = Money::zero();
        $entries = [];

        foreach ($timeline as $item) {
            $effectiveCredit = $item['credit'];
            $entryMeta = $item['meta'];

            if ($item['type'] === 'return') {
                // BR-35 / DEC-11: las devoluciones de una venta a crédito solo pueden rebajar hasta
                // credit_amount_usd − abonos confirmados; cualquier excedente es reintegro del pago
                // inicial (fuera de CxC), garantizando que el saldo corrido cierre igual a balance_usd.
                $remainingCap = $returnDebtCapBySale[$item['sale_id']] ?? Money::zero();
                if ($effectiveCredit->compareTo($remainingCap) > 0) {
                    $cashRefund = $effectiveCredit->sub($remainingCap);
                    $effectiveCredit = $remainingCap;
                    $refundNote = 'Reintegro pago inicial: $ '.$cashRefund->toDisplayString();
                    $entryMeta = $entryMeta !== null && $entryMeta !== ''
                        ? "{$entryMeta} · {$refundNote}"
                        : $refundNote;
                }
                $returnDebtCapBySale[$item['sale_id']] = $remainingCap->sub($effectiveCredit);
            }

            $running = $running->add($item['debit'])->sub($effectiveCredit);
            $entries[] = [
                'type' => $item['type'],
                'reference' => $item['reference'],
                'description' => $item['description'],
                'occurred_at' => $item['occurred_at'],
                'debit_usd' => $item['debit']->toInternalString(),
                'credit_usd' => $effectiveCredit->toInternalString(),
                'running_balance_usd' => $running->toInternalString(),
                'meta' => $entryMeta,
            ];
        }

        return [
            'balance_usd' => $balance->toInternalString(),
            'overdue_usd' => $overdue->toInternalString(),
            'available_usd' => $available,
            'open_sales' => $openSales,
            'payments' => $payments,
            'entries' => $entries,
        ];
    }

    /**
     * BR-35: reporte de cuentas por cobrar agrupado por antigüedad:
     * al día, 1–15, 16–30 y más de 30 días vencidos (en America/Caracas).
     *
     * @return array{
     *     rows: list<array{
     *         customer_id: int,
     *         customer_name: string,
     *         document_id: string,
     *         credit_limit_usd: ?string,
     *         current_usd: string,
     *         days_1_15_usd: string,
     *         days_16_30_usd: string,
     *         days_over_30_usd: string,
     *         overdue_usd: string,
     *         total_usd: string,
     *         max_days_overdue: int,
     *     }>,
     *     totals: array{
     *         current_usd: string,
     *         days_1_15_usd: string,
     *         days_16_30_usd: string,
     *         days_over_30_usd: string,
     *         overdue_usd: string,
     *         total_usd: string,
     *         customers_count: int,
     *     },
     * }
     */
    public function agingReport(?CarbonImmutable $asOf = null, bool $onlyOverdue = false, ?string $search = null): array
    {
        $sales = Sale::query()
            ->with('customer')
            ->where('payment_condition', PaymentCondition::Credit->value)
            ->where('status', SaleStatus::Confirmed->value)
            ->whereNotNull('customer_id')
            ->orderBy('sold_at')
            ->get();

        $zeroTotals = [
            'current_usd' => '0.00',
            'days_1_15_usd' => '0.00',
            'days_16_30_usd' => '0.00',
            'days_over_30_usd' => '0.00',
            'overdue_usd' => '0.00',
            'total_usd' => '0.00',
            'customers_count' => 0,
        ];

        if ($sales->isEmpty()) {
            return ['rows' => [], 'totals' => $zeroTotals];
        }

        $saleIds = $sales->pluck('id')->all();
        $returnsBySale = $this->sumReturnsForSales($saleIds);
        $paidBySale = $this->sumAllocationsForSales($saleIds);
        $todayCaracas = $this->caracasToday($asOf);

        /** @var array<int, array{
         *     customer: Customer,
         *     current: Money,
         *     d1_15: Money,
         *     d16_30: Money,
         *     d30_plus: Money,
         *     max_days: int,
         * }> $byCustomer
         */
        $byCustomer = [];

        foreach ($sales as $sale) {
            if ($sale->customer === null) {
                continue;
            }

            $pending = Money::fromString((string) $sale->credit_amount_usd)
                ->sub($returnsBySale[$sale->id] ?? Money::zero())
                ->sub($paidBySale[$sale->id] ?? Money::zero());

            if ($pending->compareTo(Money::zero()) <= 0) {
                continue;
            }

            $cid = $sale->customer->id;
            if (! isset($byCustomer[$cid])) {
                $byCustomer[$cid] = [
                    'customer' => $sale->customer,
                    'current' => Money::zero(),
                    'd1_15' => Money::zero(),
                    'd16_30' => Money::zero(),
                    'd30_plus' => Money::zero(),
                    'max_days' => 0,
                ];
            }

            $dueAt = $sale->credit_due_at !== null
                ? CarbonImmutable::parse($sale->credit_due_at->toDateString(), DisplayTimezone::CARACAS)->startOfDay()
                : null;

            $daysOverdue = ($dueAt !== null && $todayCaracas->gt($dueAt))
                ? (int) $dueAt->diffInDays($todayCaracas)
                : 0;

            if ($daysOverdue <= 0) {
                $byCustomer[$cid]['current'] = $byCustomer[$cid]['current']->add($pending);
            } elseif ($daysOverdue <= 15) {
                $byCustomer[$cid]['d1_15'] = $byCustomer[$cid]['d1_15']->add($pending);
            } elseif ($daysOverdue <= 30) {
                $byCustomer[$cid]['d16_30'] = $byCustomer[$cid]['d16_30']->add($pending);
            } else {
                $byCustomer[$cid]['d30_plus'] = $byCustomer[$cid]['d30_plus']->add($pending);
            }

            if ($daysOverdue > $byCustomer[$cid]['max_days']) {
                $byCustomer[$cid]['max_days'] = $daysOverdue;
            }
        }

        $cleanSearch = $search !== null ? mb_strtolower(trim($search)) : '';

        $totCurrent = Money::zero();
        $tot1_15 = Money::zero();
        $tot16_30 = Money::zero();
        $tot30Plus = Money::zero();
        $rows = [];

        foreach ($byCustomer as $bucket) {
            $customer = $bucket['customer'];
            $overdue = $bucket['d1_15']->add($bucket['d16_30'])->add($bucket['d30_plus']);
            $total = $bucket['current']->add($overdue);

            if ($onlyOverdue && $overdue->compareTo(Money::zero()) <= 0) {
                continue;
            }

            if ($cleanSearch !== '') {
                $haystack = mb_strtolower($customer->name.' '.$customer->document_id);
                if (! str_contains($haystack, $cleanSearch)) {
                    continue;
                }
            }

            $totCurrent = $totCurrent->add($bucket['current']);
            $tot1_15 = $tot1_15->add($bucket['d1_15']);
            $tot16_30 = $tot16_30->add($bucket['d16_30']);
            $tot30Plus = $tot30Plus->add($bucket['d30_plus']);

            $rows[] = [
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'document_id' => $customer->document_id,
                'credit_limit_usd' => $customer->credit_limit_usd !== null ? (string) $customer->credit_limit_usd : null,
                'current_usd' => $bucket['current']->toInternalString(),
                'days_1_15_usd' => $bucket['d1_15']->toInternalString(),
                'days_16_30_usd' => $bucket['d16_30']->toInternalString(),
                'days_over_30_usd' => $bucket['d30_plus']->toInternalString(),
                'overdue_usd' => $overdue->toInternalString(),
                'total_usd' => $total->toInternalString(),
                'max_days_overdue' => $bucket['max_days'],
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $daysCmp = $b['max_days_overdue'] <=> $a['max_days_overdue'];
            if ($daysCmp !== 0) {
                return $daysCmp;
            }

            return Money::fromString($b['total_usd'])->compareTo(Money::fromString($a['total_usd']));
        });

        $totOverdue = $tot1_15->add($tot16_30)->add($tot30Plus);
        $totAll = $totCurrent->add($totOverdue);

        return [
            'rows' => $rows,
            'totals' => [
                'current_usd' => $totCurrent->toInternalString(),
                'days_1_15_usd' => $tot1_15->toInternalString(),
                'days_16_30_usd' => $tot16_30->toInternalString(),
                'days_over_30_usd' => $tot30Plus->toInternalString(),
                'overdue_usd' => $totOverdue->toInternalString(),
                'total_usd' => $totAll->toInternalString(),
                'customers_count' => count($rows),
            ],
        ];
    }

    /**
     * @param  list<int>  $saleIds
     * @return array<int, Money>
     */
    private function sumReturnsForSales(array $saleIds): array
    {
        if ($saleIds === []) {
            return [];
        }

        $returns = SaleReturn::query()
            ->whereIn('sale_id', $saleIds)
            ->get(['sale_id', 'total_usd']);

        /** @var array<int, Money> $map */
        $map = [];
        foreach ($returns as $ret) {
            $sid = (int) $ret->sale_id;
            $map[$sid] = ($map[$sid] ?? Money::zero())->add(Money::fromString((string) $ret->total_usd));
        }

        return $map;
    }

    /**
     * @param  list<int>  $saleIds
     * @return array<int, Money>
     */
    private function sumAllocationsForSales(array $saleIds): array
    {
        if ($saleIds === []) {
            return [];
        }

        $allocations = CustomerPaymentAllocation::query()
            ->join('customer_payments', 'customer_payments.id', '=', 'customer_payment_allocations.customer_payment_id')
            ->whereIn('customer_payment_allocations.sale_id', $saleIds)
            ->where('customer_payments.status', CustomerPaymentStatus::Confirmed->value)
            ->get(['customer_payment_allocations.sale_id', 'customer_payment_allocations.amount_usd']);

        /** @var array<int, Money> $map */
        $map = [];
        foreach ($allocations as $alloc) {
            $sid = (int) $alloc->sale_id;
            $map[$sid] = ($map[$sid] ?? Money::zero())->add(Money::fromString((string) $alloc->amount_usd));
        }

        return $map;
    }

    private function caracasToday(?CarbonImmutable $asOf): CarbonImmutable
    {
        return ($asOf ?? CarbonImmutable::now(DisplayTimezone::CARACAS))
            ->setTimezone(DisplayTimezone::CARACAS)
            ->startOfDay();
    }
}
