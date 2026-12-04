<?php

declare(strict_types=1);

namespace App\Domain\Sales\Services;

use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\CashSessionCount;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SalePayment;
use App\Domain\Settings\Models\PaymentMethod;
use App\Support\ValueObjects\Money;

/**
 * BR-21 (DEC-05 A): calcula lo esperado por método de pago en una sesión de caja.
 * Fórmula: esperado(método) = fondo_inicial + Σ pagos_recibidos(método) − Σ vueltos_entregados(método).
 * Diseñado para extenderse en M5b sumando abonos cobrados (BR-34).
 */
class CashSessionExpectedCalculator
{
    /**
     * @return list<array{
     *     payment_method_id: int,
     *     code: string,
     *     name: string,
     *     currency: string,
     *     is_cash: bool,
     *     opening_amount: string,
     *     payments_in: string,
     *     change_out: string,
     *     expected_amount: string,
     * }>
     */
    public function calculate(CashSession $session): array
    {
        /** @var array<int, CashSessionCount> $existingCounts */
        $existingCounts = CashSessionCount::query()
            ->where('cash_session_id', $session->id)
            ->get()
            ->keyBy('payment_method_id')
            ->all();

        $confirmedSaleIds = Sale::query()
            ->where('cash_session_id', $session->id)
            ->where('status', SaleStatus::Confirmed->value)
            ->pluck('id')
            ->all();

        /** @var array<int, Money> $paymentsInByMethod */
        $paymentsInByMethod = [];

        if ($confirmedSaleIds !== []) {
            $payments = SalePayment::query()
                ->whereIn('sale_id', $confirmedSaleIds)
                ->get(['payment_method_id', 'amount']);

            foreach ($payments as $payment) {
                $methodId = (int) $payment->payment_method_id;
                $paymentsInByMethod[$methodId] = ($paymentsInByMethod[$methodId] ?? Money::zero())
                    ->add(Money::fromString((string) $payment->amount));
            }
        }

        /** @var array<int, Money> $changeOutByMethod */
        $changeOutByMethod = [];

        if ($confirmedSaleIds !== []) {
            $salesWithChange = Sale::query()
                ->whereIn('id', $confirmedSaleIds)
                ->whereNotNull('change_payment_method_id')
                ->where('change_amount', '>', 0)
                ->get(['change_payment_method_id', 'change_amount']);

            foreach ($salesWithChange as $sale) {
                $methodId = (int) $sale->change_payment_method_id;
                $changeOutByMethod[$methodId] = ($changeOutByMethod[$methodId] ?? Money::zero())
                    ->add(Money::fromString((string) $sale->change_amount));
            }
        }

        $methodIds = array_unique([
            ...PaymentMethod::active()->pluck('id')->all(),
            ...array_keys($existingCounts),
            ...array_keys($paymentsInByMethod),
            ...array_keys($changeOutByMethod),
        ]);

        $methods = PaymentMethod::query()
            ->whereIn('id', $methodIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($methods as $method) {
            $count = $existingCounts[$method->id] ?? null;
            $opening = $count !== null ? Money::fromString((string) $count->opening_amount) : Money::zero();
            $paymentsIn = $paymentsInByMethod[$method->id] ?? Money::zero();
            $changeOut = $changeOutByMethod[$method->id] ?? Money::zero();
            $expected = $opening->add($paymentsIn)->sub($changeOut);

            $rows[] = [
                'payment_method_id' => $method->id,
                'code' => $method->code,
                'name' => $method->name,
                'currency' => $method->currency,
                'is_cash' => $method->is_cash,
                'opening_amount' => $opening->toInternalString(),
                'payments_in' => $paymentsIn->toInternalString(),
                'change_out' => $changeOut->toInternalString(),
                'expected_amount' => $expected->toInternalString(),
            ];
        }

        return $rows;
    }
}
