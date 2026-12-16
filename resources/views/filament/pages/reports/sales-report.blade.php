{{-- Reporte de ventas (BR-19, BR-21, BR-24, DEC-05, DEC-08; d-dashboard.html + m-inicio.html).
     Solo tokens de docs/design.md §2 y §3. La vista no calcula: los porcentajes y los montos
     llegan resueltos del servidor (C5, C9); aquí solo se formatean para pantalla. --}}
<x-filament-panels::page>
    @php
        $report = $this->report();
        $kpis = $this->getKpis($report);
        $bars = $this->chartBars($report);
        $payments = $report['payments']['methods'];
        $tax = $report['tax'];
        $salesRows = $report['sales_rows'];
    @endphp

    <div class="flex flex-col gap-3">
        @include('filament.reports.period-presets', [
            'options' => $this->periodOptions(),
            'current' => $this->selectedPeriod()->value,
            'customFrom' => $this->customFrom,
            'customTo' => $this->customTo,
            'rangeLabel' => $report['range']['label'],
        ])
    </div>

    <section aria-label="Resumen de ventas del período" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($kpis as $kpi)
            @include('filament.reports.kpi-card', [
                'label' => $kpi['label'],
                'lines' => $kpi['lines'],
                'tone' => $kpi['tone'],
            ])
        @endforeach
    </section>

    <section
        aria-label="Tendencia diaria de ventas"
        class="flex flex-col gap-3 rounded-[1.375rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-display text-lg font-bold text-ink dark:text-white">Ventas por día</h2>

            <div class="inline-flex items-center gap-1 rounded-xl bg-canvas p-1 dark:bg-gray-800" role="group" aria-label="Métrica del gráfico">
                @foreach ($this->chartMetricOptions() as $option)
                    <button
                        type="button"
                        wire:click="setChartMetric('{{ $option['value'] }}')"
                        aria-pressed="{{ $this->chartMetric === $option['value'] ? 'true' : 'false' }}"
                        @class([
                            'inline-flex min-h-9 cursor-pointer items-center rounded-[9px] px-3.5 py-1.5 text-xs transition-all focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand sm:text-sm',
                            'bg-surface font-bold text-ink shadow-xs dark:bg-gray-900 dark:text-white' => $this->chartMetric === $option['value'],
                            'bg-transparent font-semibold text-ink-muted hover:text-ink dark:text-gray-400 dark:hover:text-white' => $this->chartMetric !== $option['value'],
                        ])
                    >{{ $option['label'] }}</button>
                @endforeach
            </div>
        </div>

        @include('filament.reports.bar-chart', [
            'bars' => $bars,
            'ariaLabel' => 'Ventas por día del período consultado',
            'tone' => 'brand',
            'height' => 'h-48 sm:h-52',
        ])
    </section>

    <div class="grid items-start gap-5 xl:grid-cols-2">
        <section
            aria-label="Cobrado neto por método de pago"
            class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
        >
            <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Cobrado por método</h2>
            <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
                Neto en caja: pagos recibidos menos vueltos entregados.
            </p>

            @if ($payments === [])
                <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                    No hay cobros registrados en el período.
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm tabular-nums">
                        <thead>
                            <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                                <th class="px-5 py-3">Método</th>
                                <th class="px-4 py-3 text-end">Recibido</th>
                                <th class="px-4 py-3 text-end">Vueltos</th>
                                <th class="px-4 py-3 text-end">Neto</th>
                                <th class="px-5 py-3 text-end">Equivalente</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line-soft dark:divide-white/10">
                            @foreach ($payments as $method)
                                <tr>
                                    <td class="px-5 py-3">
                                        <span class="font-bold text-ink dark:text-white">{{ $method['name'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $method['currency'] }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($method['payments_in'], $method['currency']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($method['change_out'], $method['currency']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($method['net_native'], $method['currency']) }}
                                    </td>
                                    <td class="px-5 py-3 text-end text-ink-muted dark:text-gray-400">
                                        {{ \App\Support\ValueObjects\Money::display($method['net_usd'], 'USD') }}
                                        <span class="block text-xs">
                                            {{ \App\Support\ValueObjects\Money::display($method['net_ves'], 'VES') }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                                <td class="px-5 py-3 text-ink dark:text-white">Total neto</td>
                                <td class="px-4 py-3"></td>
                                <td class="px-4 py-3"></td>
                                <td class="px-4 py-3"></td>
                                <td class="px-5 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($report['payments']['total_usd'], 'USD') }}
                                    <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">
                                        {{ \App\Support\ValueObjects\Money::display($report['payments']['total_ves'], 'VES') }}
                                    </span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        <section
            aria-label="Desglose tributario del período"
            class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
        >
            <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Exento, gravable, IVA e IGTF</h2>
            <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
                Totales por alícuota de las ventas confirmadas del período.
            </p>

            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Concepto</th>
                            <th class="px-4 py-3 text-end">Bs</th>
                            <th class="px-5 py-3 text-end">$</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        <tr>
                            <td class="px-5 py-3 text-ink dark:text-white">Exento</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['exempt_ves'], 'VES') }}</td>
                            <td class="px-5 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['exempt_usd'], 'USD') }}</td>
                        </tr>
                        <tr>
                            <td class="px-5 py-3 text-ink dark:text-white">Base gravable</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['taxable_ves'], 'VES') }}</td>
                            <td class="px-5 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['taxable_usd'], 'USD') }}</td>
                        </tr>
                        @foreach ($tax['rates'] as $rate)
                            <tr>
                                <td class="px-5 py-3 text-ink-muted dark:text-gray-400">
                                    IVA {{ \App\Support\Formatting\EsVeNumberFormatter::format($rate['rate'], 2) }} %
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($rate['tax_ves'], 'VES') }}</td>
                                <td class="px-5 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($rate['tax_usd'], 'USD') }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <td class="px-5 py-3 font-semibold text-ink dark:text-white">IVA total</td>
                            <td class="px-4 py-3 text-end font-semibold text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['tax_ves'], 'VES') }}</td>
                            <td class="px-5 py-3 text-end font-semibold text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['tax_usd'], 'USD') }}</td>
                        </tr>
                        <tr>
                            <td class="px-5 py-3 text-ink dark:text-white">IGTF</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['igtf_ves'], 'VES') }}</td>
                            <td class="px-5 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($tax['igtf_usd'], 'USD') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section
        aria-label="Ventas confirmadas del período"
        class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Ventas del período</h2>
        <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
            {{ $report['sales']['tickets'] }} ventas confirmadas · {{ $report['sales']['voided_count'] }} anuladas fuera de los totales
        </p>

        @if ($salesRows === [])
            <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                No hay ventas confirmadas en el período consultado.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Venta</th>
                            <th class="px-4 py-3">Fecha</th>
                            <th class="px-4 py-3">Cliente</th>
                            <th class="px-4 py-3">Condición</th>
                            <th class="px-4 py-3 text-end">Total $</th>
                            <th class="px-5 py-3 text-end">Total Bs</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        @foreach ($salesRows as $row)
                            <tr>
                                <td class="px-5 py-3 font-bold text-ink dark:text-white">{{ $row['code'] }}</td>
                                <td class="px-4 py-3 text-ink-muted dark:text-gray-400">{{ $row['sold_at_local'] }}</td>
                                <td class="px-4 py-3 text-ink dark:text-white">{{ $row['customer_name'] }}</td>
                                <td class="px-4 py-3 text-ink-muted dark:text-gray-400">{{ $row['payment_condition'] }}</td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($row['total_usd'], 'USD') }}
                                </td>
                                <td class="px-5 py-3 text-end font-semibold text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($row['total_ves'], 'VES') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                            <td class="px-5 py-3 text-ink dark:text-white" colspan="4">Ventas brutas del período</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ \App\Support\ValueObjects\Money::display($report['sales']['gross_usd'], 'USD') }}
                            </td>
                            <td class="px-5 py-3 text-end text-ink dark:text-white">
                                {{ \App\Support\ValueObjects\Money::display($report['sales']['gross_ves'], 'VES') }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>
</x-filament-panels::page>
