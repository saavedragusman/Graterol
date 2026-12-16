<?php

declare(strict_types=1);

namespace App\Domain\Reports\Queries;

use App\Domain\Catalog\Unit;
use App\Domain\Reports\Data\DateRange;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\PaymentMethod;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\DecimalScale;
use App\Support\ValueObjects\Money;
use App\Support\ValueObjects\Weight;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BR-19 / BR-21 / BR-24 / DEC-05 / DEC-08 / C5 / C9 / C13: Reporte de ventas del período.
 *
 * Solo lectura, sin escrituras ni tablas propias (C3/C4). Las ventas anuladas quedan fuera
 * de los totales y solo se informan como contador; las devoluciones entran por su propia
 * fecha (`sale_returns.returned_at`, DEC-08) y se separan entre las de ventas del período y
 * las de ventas de períodos anteriores, de modo que un mes cerrado no cambie retroactivamente;
 * «cobrado por método» es el neto real en caja (pagos recibidos − vueltos entregados), la
 * misma fórmula del cierre de caja (BR-21). El rango local se resuelve en America/Caracas y
 * se consulta en UTC con límite superior exclusivo (C13).
 */
final class SalesReportQuery
{
    /**
     * Reporte completo del período.
     *
     * @return array{
     *     range: array{from: string, to: string, label: string},
     *     sales: array{tickets: int, voided_count: int, gross_ves: string, gross_usd: string, kg: string, pieces: int},
     *     tax: array{
     *         exempt_ves: string,
     *         exempt_usd: string,
     *         taxable_ves: string,
     *         taxable_usd: string,
     *         tax_ves: string,
     *         tax_usd: string,
     *         igtf_ves: string,
     *         igtf_usd: string,
     *         rates: list<array{rate: string, base_ves: string, base_usd: string, tax_ves: string, tax_usd: string}>,
     *     },
     *     returns: array{
     *         period: array{count: int, total_ves: string, total_usd: string},
     *         previous: array{count: int, total_ves: string, total_usd: string},
     *         total: array{count: int, total_ves: string, total_usd: string},
     *     },
     *     net: array{ves: string, usd: string},
     *     payments: array{
     *         methods: list<array{
     *             payment_method_id: int,
     *             code: string,
     *             name: string,
     *             currency: string,
     *             is_cash: bool,
     *             payments_in: string,
     *             change_out: string,
     *             net_native: string,
     *             net_ves: string,
     *             net_usd: string,
     *         }>,
     *         total_ves: string,
     *         total_usd: string,
     *     },
     *     daily: list<array{
     *         date: string,
     *         label: string,
     *         ticket_count: int,
     *         total_ves: string,
     *         total_usd: string,
     *         kg: string,
     *         pieces: int,
     *     }>,
     *     sales_rows: list<array{
     *         id: int,
     *         code: string,
     *         sold_at_local: string,
     *         customer_name: string,
     *         payment_condition: string,
     *         total_ves: string,
     *         total_usd: string,
     *     }>,
     * }
     */
    public function execute(DateRange $range): array
    {
        $from = $range->fromUtc;
        $to = $range->toExclusiveUtc;

        $totals = $this->firstRow(
            $this->confirmedSales($from, $to)
                ->selectRaw('COUNT(*) AS ticket_count')
                ->selectRaw('COALESCE(SUM(total_ves), 0) AS gross_ves')
                ->selectRaw('COALESCE(SUM(total_usd), 0) AS gross_usd')
                ->selectRaw('COALESCE(SUM(exempt_subtotal_ves), 0) AS exempt_ves')
                ->selectRaw('COALESCE(SUM(exempt_subtotal_usd), 0) AS exempt_usd')
                ->selectRaw('COALESCE(SUM(taxable_subtotal_ves), 0) AS taxable_ves')
                ->selectRaw('COALESCE(SUM(taxable_subtotal_usd), 0) AS taxable_usd')
                ->selectRaw('COALESCE(SUM(tax_total_ves), 0) AS tax_ves')
                ->selectRaw('COALESCE(SUM(tax_total_usd), 0) AS tax_usd')
                ->selectRaw('COALESCE(SUM(igtf_amount_ves), 0) AS igtf_ves')
                ->selectRaw('COALESCE(SUM(igtf_amount_usd), 0) AS igtf_usd'),
        );

        $voided = $this->firstRow(
            DB::table('sales')
                ->where('status', SaleStatus::Voided->value)
                ->where('sold_at', '>=', $from)
                ->where('sold_at', '<', $to)
                ->selectRaw('COUNT(*) AS voided_count'),
        );

        $quantities = $this->lineQuantities($from, $to);
        $returns = $this->returns($from, $to);
        $payments = $this->paymentsByMethod($from, $to);

        $grossVes = $this->moneyAt($totals, 'gross_ves');
        $grossUsd = $this->moneyAt($totals, 'gross_usd');
        $periodReturnsVes = Money::fromString($returns['period']['total_ves']);
        $periodReturnsUsd = Money::fromString($returns['period']['total_usd']);

        return [
            'range' => [
                'from' => $range->fromLocalDate(),
                'to' => $range->toLocalDate(),
                'label' => $range->label(),
            ],
            'sales' => [
                'tickets' => (int) $this->numericAt($totals, 'ticket_count'),
                'voided_count' => (int) $this->numericAt($voided, 'voided_count'),
                'gross_ves' => $grossVes->toInternalString(),
                'gross_usd' => $grossUsd->toInternalString(),
                'kg' => $quantities['kg'],
                'pieces' => $quantities['pieces'],
            ],
            'tax' => [
                'exempt_ves' => $this->moneyAt($totals, 'exempt_ves')->toInternalString(),
                'exempt_usd' => $this->moneyAt($totals, 'exempt_usd')->toInternalString(),
                'taxable_ves' => $this->moneyAt($totals, 'taxable_ves')->toInternalString(),
                'taxable_usd' => $this->moneyAt($totals, 'taxable_usd')->toInternalString(),
                'tax_ves' => $this->moneyAt($totals, 'tax_ves')->toInternalString(),
                'tax_usd' => $this->moneyAt($totals, 'tax_usd')->toInternalString(),
                'igtf_ves' => $this->moneyAt($totals, 'igtf_ves')->toInternalString(),
                'igtf_usd' => $this->moneyAt($totals, 'igtf_usd')->toInternalString(),
                'rates' => $this->taxRates($from, $to),
            ],
            'returns' => $returns,
            'net' => [
                'ves' => $grossVes->sub($periodReturnsVes)->toInternalString(),
                'usd' => $grossUsd->sub($periodReturnsUsd)->toInternalString(),
            ],
            'payments' => $payments,
            'daily' => $this->dailySeries($range, $quantities['by_day']),
            'sales_rows' => $this->salesRows($from, $to),
        ];
    }

    private function confirmedSales(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('sales')
            ->where('status', SaleStatus::Confirmed->value)
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $to);
    }

    /**
     * Devoluciones registradas en el período (DEC-08), separadas según la fecha de la venta
     * original: «del período» si la venta es del rango y «de períodos anteriores» si es previa.
     *
     * @return array{
     *     period: array{count: int, total_ves: string, total_usd: string},
     *     previous: array{count: int, total_ves: string, total_usd: string},
     *     total: array{count: int, total_ves: string, total_usd: string},
     * }
     */
    private function returns(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('sale_returns')
            ->join('sales', 'sales.id', '=', 'sale_returns.sale_id')
            ->where('sale_returns.returned_at', '>=', $from)
            ->where('sale_returns.returned_at', '<', $to)
            ->selectRaw('sale_returns.id AS id')
            ->selectRaw('sale_returns.total_ves AS total_ves')
            ->selectRaw('sale_returns.total_usd AS total_usd')
            ->selectRaw('sales.sold_at AS sold_at')
            ->orderBy('sale_returns.returned_at')
            ->orderBy('sale_returns.id')
            ->get();

        $period = ['count' => 0, 'ves' => Money::zero(), 'usd' => Money::zero()];
        $previous = ['count' => 0, 'ves' => Money::zero(), 'usd' => Money::zero()];

        foreach ($rows as $row) {
            $data = $this->toArray($row);
            $soldAt = $this->dateAt($data, 'sold_at');
            $isPrevious = $soldAt !== null && $soldAt->lessThan($from);
            $ves = $this->moneyAt($data, 'total_ves');
            $usd = $this->moneyAt($data, 'total_usd');

            if ($isPrevious) {
                $previous['count']++;
                $previous['ves'] = $previous['ves']->add($ves);
                $previous['usd'] = $previous['usd']->add($usd);
            } else {
                $period['count']++;
                $period['ves'] = $period['ves']->add($ves);
                $period['usd'] = $period['usd']->add($usd);
            }
        }

        return [
            'period' => [
                'count' => $period['count'],
                'total_ves' => $period['ves']->toInternalString(),
                'total_usd' => $period['usd']->toInternalString(),
            ],
            'previous' => [
                'count' => $previous['count'],
                'total_ves' => $previous['ves']->toInternalString(),
                'total_usd' => $previous['usd']->toInternalString(),
            ],
            'total' => [
                'count' => $period['count'] + $previous['count'],
                'total_ves' => $period['ves']->add($previous['ves'])->toInternalString(),
                'total_usd' => $period['usd']->add($previous['usd'])->toInternalString(),
            ],
        ];
    }

    /**
     * Cobrado neto por método de pago (BR-19, BR-21, DEC-05): Σ pagos recibidos − Σ vueltos
     * entregados, en la moneda propia del método y en sus equivalentes USD/Bs, igual que el
     * cierre de caja. Solo aparecen los métodos con movimiento en el período.
     *
     * @return array{methods: list<array{
     *     payment_method_id: int,
     *     code: string,
     *     name: string,
     *     currency: string,
     *     is_cash: bool,
     *     payments_in: string,
     *     change_out: string,
     *     net_native: string,
     *     net_ves: string,
     *     net_usd: string,
     * }>, total_ves: string, total_usd: string}
     */
    private function paymentsByMethod(CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var array<int, array{in: Money, in_ves: Money, in_usd: Money, out: Money, out_ves: Money, out_usd: Money}> $byMethod */
        $byMethod = [];

        $paymentRows = DB::table('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.status', SaleStatus::Confirmed->value)
            ->where('sales.sold_at', '>=', $from)
            ->where('sales.sold_at', '<', $to)
            ->selectRaw('sale_payments.payment_method_id AS payment_method_id')
            ->selectRaw('COALESCE(SUM(sale_payments.amount), 0) AS payments_in')
            ->selectRaw('COALESCE(SUM(sale_payments.equivalent_ves), 0) AS payments_in_ves')
            ->selectRaw('COALESCE(SUM(sale_payments.equivalent_usd), 0) AS payments_in_usd')
            ->groupBy('sale_payments.payment_method_id')
            ->get();

        foreach ($paymentRows as $row) {
            $data = $this->toArray($row);
            $methodId = (int) $this->numericAt($data, 'payment_method_id');
            $entry = $this->emptyMethodTotals();
            $entry['in'] = $this->moneyAt($data, 'payments_in');
            $entry['in_ves'] = $this->moneyAt($data, 'payments_in_ves');
            $entry['in_usd'] = $this->moneyAt($data, 'payments_in_usd');
            $byMethod[$methodId] = $entry;
        }

        $changeRows = $this->confirmedSales($from, $to)
            ->whereNotNull('change_payment_method_id')
            ->where('change_amount', '>', 0)
            ->selectRaw('change_payment_method_id AS payment_method_id')
            ->selectRaw('COALESCE(SUM(change_amount), 0) AS change_out')
            ->selectRaw('COALESCE(SUM(change_equivalent_ves), 0) AS change_out_ves')
            ->selectRaw('COALESCE(SUM(change_equivalent_usd), 0) AS change_out_usd')
            ->groupBy('change_payment_method_id')
            ->get();

        foreach ($changeRows as $row) {
            $data = $this->toArray($row);
            $methodId = (int) $this->numericAt($data, 'payment_method_id');
            $entry = $byMethod[$methodId] ?? $this->emptyMethodTotals();
            $entry['out'] = $this->moneyAt($data, 'change_out');
            $entry['out_ves'] = $this->moneyAt($data, 'change_out_ves');
            $entry['out_usd'] = $this->moneyAt($data, 'change_out_usd');
            $byMethod[$methodId] = $entry;
        }

        $methods = $byMethod === []
            ? []
            : PaymentMethod::query()
                ->whereIn('id', array_keys($byMethod))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        $rows = [];
        $totalVes = Money::zero();
        $totalUsd = Money::zero();

        foreach ($methods as $method) {
            $entry = $byMethod[$method->id] ?? $this->emptyMethodTotals();
            $netVes = $entry['in_ves']->sub($entry['out_ves']);
            $netUsd = $entry['in_usd']->sub($entry['out_usd']);
            $totalVes = $totalVes->add($netVes);
            $totalUsd = $totalUsd->add($netUsd);

            $rows[] = [
                'payment_method_id' => $method->id,
                'code' => $method->code,
                'name' => $method->name,
                'currency' => $method->currency,
                'is_cash' => $method->is_cash,
                'payments_in' => $entry['in']->toInternalString(),
                'change_out' => $entry['out']->toInternalString(),
                'net_native' => $entry['in']->sub($entry['out'])->toInternalString(),
                'net_ves' => $netVes->toInternalString(),
                'net_usd' => $netUsd->toInternalString(),
            ];
        }

        return [
            'methods' => $rows,
            'total_ves' => $totalVes->toInternalString(),
            'total_usd' => $totalUsd->toInternalString(),
        ];
    }

    /**
     * @return array{in: Money, in_ves: Money, in_usd: Money, out: Money, out_ves: Money, out_usd: Money}
     */
    private function emptyMethodTotals(): array
    {
        return [
            'in' => Money::zero(),
            'in_ves' => Money::zero(),
            'in_usd' => Money::zero(),
            'out' => Money::zero(),
            'out_ves' => Money::zero(),
            'out_usd' => Money::zero(),
        ];
    }

    /**
     * Kg y piezas vendidas en las ventas confirmadas del período, en total y por día local.
     *
     * @return array{kg: string, pieces: int, by_day: array<string, array{kg: string, pieces: int}>}
     */
    private function lineQuantities(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $localDate = $this->localDateExpression();

        $rows = DB::table('sale_lines')
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->where('sales.status', SaleStatus::Confirmed->value)
            ->where('sales.sold_at', '>=', $from)
            ->where('sales.sold_at', '<', $to)
            ->selectRaw($localDate.' AS local_date')
            ->selectRaw('sale_lines.unit AS unit')
            ->selectRaw('COALESCE(SUM(sale_lines.quantity), 0) AS quantity')
            ->groupByRaw($localDate.', sale_lines.unit')
            ->get();

        $kg = Weight::zero();
        $pieces = 0;
        /** @var array<string, array{kg: string, pieces: int}> $byDay */
        $byDay = [];

        foreach ($rows as $row) {
            $data = $this->toArray($row);
            $date = $this->stringAt($data, 'local_date');
            $unit = $this->stringAt($data, 'unit');
            $quantity = $this->numericAt($data, 'quantity');
            $byDay[$date] ??= ['kg' => '0.000', 'pieces' => 0];

            if ($unit === Unit::Kilogram->value) {
                $weight = Weight::fromString($quantity);
                $kg = $kg->add($weight);
                $byDay[$date]['kg'] = Weight::fromString($byDay[$date]['kg'])->add($weight)->toStorageString();
            } elseif ($unit === Unit::Piece->value) {
                $count = (int) $quantity;
                $pieces += $count;
                $byDay[$date]['pieces'] += $count;
            }
        }

        return [
            'kg' => $kg->toStorageString(),
            'pieces' => $pieces,
            'by_day' => $byDay,
        ];
    }

    /**
     * Serie diaria del período agrupada por día local de Caracas (C13), con los días sin
     * ventas rellenados en cero para que las barras sean continuas.
     *
     * @param  array<string, array{kg: string, pieces: int}>  $byDayQuantities
     * @return list<array{
     *     date: string,
     *     label: string,
     *     ticket_count: int,
     *     total_ves: string,
     *     total_usd: string,
     *     kg: string,
     *     pieces: int,
     * }>
     */
    private function dailySeries(DateRange $range, array $byDayQuantities): array
    {
        $localDate = $this->localDateExpression();

        $rows = $this->confirmedSales($range->fromUtc, $range->toExclusiveUtc)
            ->selectRaw($localDate.' AS local_date')
            ->selectRaw('COUNT(*) AS ticket_count')
            ->selectRaw('COALESCE(SUM(total_ves), 0) AS total_ves')
            ->selectRaw('COALESCE(SUM(total_usd), 0) AS total_usd')
            ->groupByRaw($localDate)
            ->get();

        /** @var array<string, array<string, mixed>> $byDate */
        $byDate = [];

        foreach ($rows as $row) {
            $data = $this->toArray($row);
            $byDate[$this->stringAt($data, 'local_date')] = $data;
        }

        $daily = [];
        $cursor = $range->fromLocal->startOfDay();
        $last = $range->toLocal->startOfDay();

        while ($cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->format('Y-m-d');
            $row = $byDate[$date] ?? [];

            $daily[] = [
                'date' => $date,
                'label' => $cursor->format('d/m'),
                'ticket_count' => (int) $this->numericAt($row, 'ticket_count'),
                'total_ves' => $this->moneyAt($row, 'total_ves')->toInternalString(),
                'total_usd' => $this->moneyAt($row, 'total_usd')->toInternalString(),
                'kg' => $byDayQuantities[$date]['kg'] ?? Weight::zero()->toStorageString(),
                'pieces' => $byDayQuantities[$date]['pieces'] ?? 0,
            ];

            $cursor = $cursor->addDay();
        }

        return $daily;
    }

    /**
     * Totales por alícuota de las ventas confirmadas del período (BR-24), leídos del
     * desglose que la venta ya guardó. Las sumas son exactas (C9).
     *
     * @return list<array{rate: string, base_ves: string, base_usd: string, tax_ves: string, tax_usd: string}>
     */
    private function taxRates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sales = Sale::query()
            ->where('status', SaleStatus::Confirmed->value)
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $to)
            ->get(['id', 'tax_breakdown']);

        /** @var array<string, array{base_ves: Money, base_usd: Money, tax_ves: Money, tax_usd: Money}> $buckets */
        $buckets = [];

        foreach ($sales as $sale) {
            $breakdown = $sale->tax_breakdown;

            if (! is_array($breakdown)) {
                continue;
            }

            foreach ($breakdown as $entry) {
                $rate = $this->decimalValue($entry['rate'] ?? null);

                if ($rate === null) {
                    continue;
                }

                $bucket = $buckets[$rate] ?? [
                    'base_ves' => Money::zero(),
                    'base_usd' => Money::zero(),
                    'tax_ves' => Money::zero(),
                    'tax_usd' => Money::zero(),
                ];

                $bucket['base_ves'] = $bucket['base_ves']->add(Money::fromString($this->decimalValue($entry['base_ves'] ?? null) ?? '0'));
                $bucket['base_usd'] = $bucket['base_usd']->add(Money::fromString($this->decimalValue($entry['base_usd'] ?? null) ?? '0'));
                $bucket['tax_ves'] = $bucket['tax_ves']->add(Money::fromString($this->decimalValue($entry['tax_ves'] ?? null) ?? '0'));
                $bucket['tax_usd'] = $bucket['tax_usd']->add(Money::fromString($this->decimalValue($entry['tax_usd'] ?? null) ?? '0'));
                $buckets[$rate] = $bucket;
            }
        }

        uksort($buckets, fn (string $left, string $right): int => DecimalScale::parse($left)->compare(DecimalScale::parse($right)));

        $rates = [];

        foreach ($buckets as $rate => $bucket) {
            $rates[] = [
                'rate' => (string) DecimalScale::exact($rate, 2),
                'base_ves' => $bucket['base_ves']->toInternalString(),
                'base_usd' => $bucket['base_usd']->toInternalString(),
                'tax_ves' => $bucket['tax_ves']->toInternalString(),
                'tax_usd' => $bucket['tax_usd']->toInternalString(),
            ];
        }

        return $rates;
    }

    /**
     * Ventas confirmadas del período para la tabla del reporte, con la fecha ya en Caracas.
     *
     * @return list<array{
     *     id: int,
     *     code: string,
     *     sold_at_local: string,
     *     customer_name: string,
     *     payment_condition: string,
     *     total_ves: string,
     *     total_usd: string,
     * }>
     */
    private function salesRows(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sales = Sale::query()
            ->with('customer')
            ->where('status', SaleStatus::Confirmed->value)
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $to)
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->get();

        $rows = [];

        foreach ($sales as $sale) {
            $rows[] = [
                'id' => $sale->id,
                'code' => $sale->code,
                'sold_at_local' => $sale->sold_at->setTimezone(DisplayTimezone::CARACAS)->format('d/m/Y H:i'),
                'customer_name' => $sale->customer->name ?? 'Consumidor final',
                'payment_condition' => $sale->payment_condition->label(),
                'total_ves' => (string) $sale->total_ves,
                'total_usd' => (string) $sale->total_usd,
            ];
        }

        return $rows;
    }

    /**
     * Expresión SQL del día local de Caracas de `sales.sold_at` (guardado en UTC).
     */
    private function localDateExpression(): string
    {
        $localTimestamp = "(sales.sold_at AT TIME ZONE 'UTC') AT TIME ZONE '".DisplayTimezone::CARACAS."'";

        return 'to_char(('.$localTimestamp.")::date, 'YYYY-MM-DD')";
    }

    /**
     * @return array<string, mixed>
     */
    private function firstRow(Builder $query): array
    {
        return $this->toArray($query->first());
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(mixed $row): array
    {
        return is_object($row) ? (array) $row : [];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function numericAt(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return '0';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function moneyAt(array $row, string $key): Money
    {
        return Money::fromString($this->numericAt($row, $key));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function stringAt(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function dateAt(array $row, string $key): ?CarbonImmutable
    {
        $value = $row[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC');
    }

    /**
     * Valor decimal de un campo de un desglose guardado (número o texto), o null si falta.
     */
    private function decimalValue(mixed $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
}
