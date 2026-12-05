{{-- Inicio de la oficina (d-dashboard.html, DEC-03 A): saludo, accesos rápidos y resumen ejecutivo.
     Solo tokens de docs/design.md §2 y §3: la vista no calcula nada (C5, C9); los importes, kg,
     porcentajes y barras llegan resueltos del servidor. Los bloques con cifras solo existen para
     quien tiene permiso de reportes (C14). Responsive a 390 px: KPIs en una columna, tablas y
     bandeja con desplazamiento horizontal. --}}
<x-filament-panels::page>
    @if ($quickLinks !== [])
        <section aria-label="Accesos rápidos" class="flex flex-col gap-3">
            <h2 class="font-display text-base font-bold text-ink dark:text-white">Accesos rápidos</h2>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($quickLinks as $link)
                    <a
                        href="{{ $link['url'] }}"
                        class="flex min-h-14 items-start gap-3 rounded-[1.25rem] bg-surface p-4 ring-1 ring-line transition-colors hover:bg-canvas dark:bg-gray-900 dark:ring-white/10 dark:hover:bg-white/5"
                    >
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-[12px] bg-canvas text-brand dark:bg-white/10 dark:text-red-300">
                            <x-filament::icon :icon="$link['icon']" class="h-5 w-5" />
                        </span>
                        <span class="flex min-w-0 flex-col gap-0.5">
                            <strong class="text-sm font-semibold text-ink dark:text-white">{{ $link['label'] }}</strong>
                            <span class="text-xs text-ink-muted dark:text-gray-400">{{ $link['description'] }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($executive !== null)
        @php
            $kpis = $this->getKpis($executive);
            $bars = $this->chartBars($executive);
            $shares = $this->paymentShares($executive['payments_today']);
            $marginRows = $executive['margin_rows'];
            $marginTotals = $executive['margin_totals'];
            $butchers = $executive['butchers'];
            $alerts = $executive['alerts'];
            $hasSales = collect($bars)->contains(fn (array $bar): bool => ! $bar['muted']);
            $groupLabels = [
                'inventory' => 'Inventario',
                'butchery' => 'Despiece',
                'purchases' => 'Compras',
                'sales' => 'Ventas',
            ];
        @endphp

        <section aria-label="Resumen ejecutivo" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($kpis as $kpi)
                @include('filament.reports.kpi-card', [
                    'label' => $kpi['label'],
                    'lines' => $kpi['lines'],
                    'tone' => $kpi['tone'],
                ])
            @endforeach
        </section>

        <div class="grid items-start gap-5 xl:grid-cols-3">
            <div class="flex min-w-0 flex-col gap-5 xl:col-span-2">
                <section
                    aria-label="Ventas de los últimos 14 días"
                    class="flex flex-col gap-4 rounded-[1.375rem] bg-surface p-5 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="font-display text-base font-bold text-ink dark:text-white">Ventas · últimos 14 días</h2>
                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Métrica del gráfico">
                            @foreach ($this->chartMetricOptions() as $option)
                                <button
                                    type="button"
                                    wire:click="setChartMetric('{{ $option['value'] }}')"
                                    aria-pressed="{{ $this->chartMetric === $option['value'] ? 'true' : 'false' }}"
                                    @class([
                                        'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                                        'bg-brand font-semibold text-white' => $this->chartMetric === $option['value'],
                                        'bg-canvas font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $this->chartMetric !== $option['value'],
                                    ])
                                >{{ $option['label'] }}</button>
                            @endforeach
                        </div>
                    </div>

                    @include('filament.reports.bar-chart', [
                        'bars' => $bars,
                        'ariaLabel' => 'Ventas de los últimos 14 días con la métrica elegida',
                        'tone' => 'brand',
                        'height' => 'h-32',
                    ])

                    @if (! $hasSales)
                        <p class="text-sm text-ink-muted dark:text-gray-400">Sin ventas registradas en los últimos 14 días.</p>
                    @endif
                </section>

                <section
                    aria-label="Margen por corte de los últimos 7 días"
                    class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-4">
                        <h2 class="font-display text-base font-bold text-ink dark:text-white">Margen por corte · últimos 7 días</h2>
                        <a href="{{ \App\Filament\Pages\Reports\CutMarginReport::getUrl() }}" class="text-sm font-semibold text-brand dark:text-red-300">
                            Ver reporte
                        </a>
                    </div>
                    <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
                        @if ($marginTotals['margin_percent'] === null)
                            Ingreso neto de IVA menos costo asignado de las ventas confirmadas.
                        @else
                            Margen total {{ $this->decimalLabel($marginTotals['margin_percent'], 2) }} % ·
                            {{ \App\Support\ValueObjects\Money::display($marginTotals['margin_usd'], 'USD') }}
                            sobre {{ \App\Support\ValueObjects\Money::display($marginTotals['revenue_usd'], 'USD') }}
                        @endif
                    </p>

                    @if ($marginRows === [])
                        <p class="px-5 pb-6 text-center text-sm text-ink-muted dark:text-gray-400">
                            No hay ventas confirmadas en los últimos 7 días.
                        </p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full border-collapse text-sm tabular-nums">
                                <thead>
                                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                                        <th scope="col" class="px-5 py-3">Corte</th>
                                        <th scope="col" class="px-4 py-3 text-end">Cantidad</th>
                                        <th scope="col" class="px-4 py-3 text-end">Precio prom.</th>
                                        <th scope="col" class="px-4 py-3 text-end">Costo prom.</th>
                                        <th scope="col" class="px-4 py-3 text-end">Margen</th>
                                        <th scope="col" class="px-5 py-3">Margen %</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                                    @foreach ($marginRows as $row)
                                        <tr @class(['bg-warning-soft/70 dark:bg-amber-950/40' => $row['has_incomplete_cost']])>
                                            <td class="px-5 py-3">
                                                <span class="font-semibold text-ink dark:text-white">{{ $row['product_name'] }}</span>
                                                @if ($row['has_incomplete_cost'])
                                                    <span class="mt-1 block text-xs font-semibold text-warning dark:text-amber-200">Costo incompleto</span>
                                                @endif
                                            </td>
                                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                                {{ $this->decimalLabel($row['quantity'], 3) }} {{ $row['unit'] === 'kg' ? 'kg' : 'piezas' }}
                                            </td>
                                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                                {{ $row['avg_price_usd'] === null ? '—' : \App\Support\ValueObjects\Money::display($row['avg_price_usd'], 'USD') }}
                                            </td>
                                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                                {{ $row['avg_cost_usd'] === null ? '—' : \App\Support\ValueObjects\Money::display($row['avg_cost_usd'], 'USD') }}
                                            </td>
                                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                                {{ \App\Support\ValueObjects\Money::display($row['margin_usd'], 'USD') }}
                                            </td>
                                            <td class="px-5 py-3">
                                                <div class="flex items-center gap-2">
                                                    <svg viewBox="0 0 100 8" preserveAspectRatio="none" role="img" aria-label="Margen {{ $row['margin_percent'] === null ? 'sin ingreso' : $this->decimalLabel($row['margin_percent'], 2).' por ciento' }}" class="h-2 w-16 text-brand dark:text-red-300">
                                                        <rect x="0" y="0" width="100" height="8" rx="4" fill="currentColor" opacity="0.15" />
                                                        <rect x="0" y="0" width="{{ $row['margin_bar'] }}" height="8" rx="4" fill="currentColor" />
                                                    </svg>
                                                    <strong class="text-ink dark:text-white">
                                                        {{ $row['margin_percent'] === null ? '—' : $this->decimalLabel($row['margin_percent'], 2).' %' }}
                                                    </strong>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            </div>

            <div class="flex min-w-0 flex-col gap-5">
                <section
                    aria-label="Requiere atención"
                    class="rounded-[1.375rem] bg-surface p-4 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
                >
                    <h2 class="px-1 pb-2 font-display text-base font-bold text-ink dark:text-white">Requiere atención</h2>

                    @if ($alerts === [])
                        <p class="px-1 pb-2 text-sm text-ink-muted dark:text-gray-400">Sin alertas pendientes.</p>
                    @else
                        <div class="overflow-x-auto">
                            <ul class="flex min-w-0 flex-col gap-1">
                                @foreach ($alerts as $alert)
                                    <li class="flex items-start gap-3 rounded-[14px] px-1 py-2">
                                        <span @class([
                                            'flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px]',
                                            'bg-warning-soft text-warning dark:bg-amber-950/50 dark:text-amber-200' => $alert['tone'] === 'warning',
                                            'bg-brand-soft text-brand dark:bg-red-950/40 dark:text-red-300' => $alert['tone'] === 'danger',
                                        ])>
                                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" class="h-4 w-4">
                                                <path d="M10 2 1 18h18L10 2Zm0 4.5 5.6 9.5H4.4L10 6.5Zm-.9 2.4v3.6h1.8V8.9H9.1Zm0 4.5v1.8h1.8v-1.8H9.1Z" />
                                            </svg>
                                        </span>
                                        <span class="flex min-w-0 flex-col gap-0.5">
                                            <strong class="text-sm font-semibold text-ink dark:text-white">{{ $alert['title'] }}</strong>
                                            <span class="text-xs text-ink-muted dark:text-gray-400">
                                                {{ $groupLabels[$alert['group']] ?? '' }} · {{ $alert['detail'] }}
                                            </span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </section>

                <section
                    aria-label="Cobrado por método de hoy"
                    class="flex flex-col gap-3 rounded-[1.375rem] bg-surface p-5 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
                >
                    <h2 class="font-display text-base font-bold text-ink dark:text-white">Cobrado por método · hoy</h2>

                    @if ($shares === [])
                        <p class="text-sm text-ink-muted dark:text-gray-400">Sin cobros registrados hoy.</p>
                    @else
                        @php
                            $palette = ['text-brand dark:text-red-300', 'text-accent', 'text-brand-strong dark:text-red-200', 'text-chart-neutral dark:text-gray-400'];
                            $offset = 0;
                        @endphp
                        <svg
                            viewBox="0 0 100 4"
                            preserveAspectRatio="none"
                            role="img"
                            aria-label="Cobrado de hoy por método: {{ collect($shares)->map(fn (array $share): string => $share['name'].' '.$share['percent'].' %')->implode(', ') }}"
                            class="h-3.5 w-full"
                        >
                            @foreach ($shares as $index => $share)
                                <rect
                                    x="{{ $offset }}"
                                    y="0"
                                    width="{{ $share['percent'] }}"
                                    height="4"
                                    rx="2"
                                    fill="currentColor"
                                    @class([$palette[$index % 4]])
                                />
                                @php $offset += $share['percent']; @endphp
                            @endforeach
                        </svg>

                        <ul class="flex flex-col gap-2 text-sm tabular-nums">
                            @foreach ($shares as $index => $share)
                                <li class="flex items-center gap-2">
                                    <span @class(['h-2.5 w-2.5 shrink-0 rounded-[3px] bg-current', $palette[$index % 4]])></span>
                                    <span class="flex-1 text-ink dark:text-white">{{ $share['name'] }}</span>
                                    <strong class="text-end text-ink dark:text-white">
                                        {{ $share['amount'] }}
                                        @if ($share['currency'] !== 'USD')
                                            <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">{{ $share['equivalent'] }}</span>
                                        @endif
                                    </strong>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <section
                    aria-label="Rendimiento por carnicero de los últimos 30 días"
                    class="flex flex-col gap-3 rounded-[1.375rem] bg-surface p-5 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
                >
                    <h2 class="font-display text-base font-bold text-ink dark:text-white">Rendimiento por carnicero</h2>

                    @if ($butchers['rows'] === [])
                        <p class="text-sm text-ink-muted dark:text-gray-400">No hay despieces cerrados en los últimos 30 días.</p>
                    @else
                        <ul class="flex flex-col gap-3 text-sm tabular-nums">
                            @foreach ($butchers['rows'] as $row)
                                <li class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="min-w-0 text-ink dark:text-white">
                                        {{ $row['butcher_name'] === '' ? 'Sin carnicero asignado' : $row['butcher_name'] }}
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $row['orders'] === 1 ? '1 orden cerrada' : $row['orders'].' órdenes cerradas' }}
                                        </span>
                                    </span>
                                    <span class="flex items-center gap-2">
                                        <span @class([
                                            'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-bold',
                                            'bg-warning-soft text-warning dark:bg-amber-950/60 dark:text-amber-200' => $row['alert_cuts'] > 0,
                                            'bg-success-soft text-success dark:bg-emerald-950/50 dark:text-emerald-200' => $row['alert_cuts'] === 0,
                                        ])>
                                            {{ $row['actual_yield_percent'] === null ? '—' : $this->decimalLabel($row['actual_yield_percent'], 2).' %' }}
                                        </span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>

                        <p class="text-xs text-ink-muted dark:text-gray-400">
                            Kg de cortes obtenidos frente a la plantilla, ponderado por kg de entrada.
                            Umbral de desviación: {{ $this->decimalLabel($butchers['threshold_percent'], 2) }} puntos.
                        </p>
                    @endif
                </section>
            </div>
        </div>
    @endif
</x-filament-panels::page>
