{{-- Inicio de la oficina (d-dashboard.html, DEC-03 A): saludo, resumen ejecutivo y accesos rápidos.
     Solo tokens de docs/design.md §2 y §3: la vista no calcula nada (C5, C9); los importes, kg,
     porcentajes y barras llegan resueltos del servidor. Los bloques con cifras solo existen para
     quien tiene permiso de reportes (C14). Responsive a 390 px: KPIs en una columna, accesos
     rápidos en dos columnas (con la tarjeta del POS destacada en tono de marca), tablas y bandeja
     con desplazamiento horizontal. --}}
<x-filament-panels::page>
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
                        <h2 class="font-display text-lg font-bold text-ink dark:text-white">Ventas · últimos 14 días</h2>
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
                        'ariaLabel' => 'Ventas de los últimos 14 días con la métrica elegida',
                        'tone' => 'brand',
                        'height' => 'h-48 sm:h-52',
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
                                                <div class="flex items-center gap-2.5">
                                                    <div
                                                        role="img"
                                                        aria-label="Margen {{ $row['margin_percent'] === null ? 'sin ingreso' : $this->decimalLabel($row['margin_percent'], 2).' por ciento' }}"
                                                        class="h-2 w-20 overflow-hidden rounded-full bg-line-soft dark:bg-white/10"
                                                    >
                                                        <div
                                                            class="h-full rounded-full bg-brand transition-all duration-300 dark:bg-red-400"
                                                            style="width: {{ max(0, min(100, (int) $row['margin_bar'])) }}%"
                                                        ></div>
                                                    </div>
                                                    <strong class="w-14 text-end text-ink dark:text-white">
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
                            $bgPalette = ['bg-brand dark:bg-red-400', 'bg-accent', 'bg-brand-strong dark:bg-red-300', 'bg-chart-neutral dark:bg-gray-400'];
                        @endphp
                        <div
                            x-data="{ activeShare: null }"
                            @mouseleave="activeShare = null"
                            @keydown.escape.window="activeShare = null"
                            class="flex flex-col gap-3"
                        >
                            <div
                                role="img"
                                aria-label="Cobrado de hoy por método: {{ collect($shares)->map(fn (array $share): string => $share['name'].' '.$share['percent'].' %')->implode(', ') }}"
                                class="relative flex h-3.5 w-full items-center gap-0.5"
                            >
                                @foreach ($shares as $index => $share)
                                    @if ($share['percent'] > 0)
                                        <button
                                            type="button"
                                            @mouseenter="activeShare = {{ $index }}"
                                            @focus="activeShare = {{ $index }}"
                                            @blur="if (activeShare === {{ $index }}) activeShare = null"
                                            @click="activeShare = activeShare === {{ $index }} ? null : {{ $index }}"
                                            aria-label="{{ $share['name'] }}: {{ $share['percent'] }} % ({{ $share['amount'] }})"
                                            style="width: {{ $share['percent'] }}%;"
                                            @class([
                                                'relative h-full cursor-pointer rounded-full transition-all duration-200 focus:outline-none',
                                                $bgPalette[$index % 4],
                                            ])
                                            :class="activeShare === {{ $index }} ? 'scale-y-125 brightness-110 z-20' : (activeShare !== null ? 'opacity-55' : '')"
                                        >
                                            <div
                                                x-show="activeShare === {{ $index }}"
                                                x-cloak
                                                x-transition:enter="transition ease-out duration-150"
                                                x-transition:enter-start="opacity-0 translate-y-1 scale-95"
                                                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                                x-transition:leave="transition ease-in duration-100"
                                                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                                x-transition:leave-end="opacity-0 translate-y-1 scale-95"
                                                class="pointer-events-none absolute bottom-full left-1/2 z-30 mb-2 -translate-x-1/2 whitespace-nowrap rounded-xl bg-brand-night px-3 py-2 text-left text-white shadow-lg ring-1 ring-white/10 dark:bg-gray-800"
                                            >
                                                <span class="block text-[11px] font-medium text-white/70">{{ $share['name'] }} · {{ $share['percent'] }} %</span>
                                                <span class="block font-display text-sm font-bold leading-tight tabular-nums text-white">{{ $share['amount'] }}</span>
                                                <span aria-hidden="true" class="absolute -bottom-1 left-1/2 h-2 w-2 -translate-x-1/2 rotate-45 bg-brand-night dark:bg-gray-800"></span>
                                            </div>
                                        </button>
                                    @endif
                                @endforeach
                            </div>

                            <ul class="flex flex-col gap-1.5 text-sm tabular-nums">
                                @foreach ($shares as $index => $share)
                                    <li
                                        @mouseenter="activeShare = {{ $index }}"
                                        @mouseleave="activeShare = null"
                                        class="flex items-center gap-2 rounded-lg px-1.5 py-1 transition-colors"
                                        :class="activeShare === {{ $index }} ? 'bg-canvas dark:bg-white/5' : ''"
                                    >
                                        <span @class(['h-2.5 w-2.5 shrink-0 rounded-[3px]', $bgPalette[$index % 4]])></span>
                                        <span class="flex-1 text-ink dark:text-white">
                                            {{ $share['name'] }}
                                            <span class="ml-1 text-xs font-medium text-ink-muted dark:text-gray-400">{{ $share['percent'] }} %</span>
                                        </span>
                                        <strong class="text-end text-ink dark:text-white">
                                            {{ $share['amount'] }}
                                            @if ($share['currency'] !== 'USD')
                                                <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">{{ $share['equivalent'] }}</span>
                                            @endif
                                        </strong>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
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

    @if ($quickLinks !== [])
        <section aria-label="Accesos rápidos" class="flex flex-col gap-3">
            <h2 class="font-display text-base font-bold text-ink dark:text-white">Accesos rápidos</h2>
            {{-- Dos columnas desde móvil (tarjetas de ~165 px a 390 px) y cuatro en escritorio. --}}
            <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
                @foreach ($quickLinks as $link)
                    @php($featured = $link['featured'] ?? false)
                    <a
                        href="{{ $link['url'] }}"
                        @class([
                            'flex min-h-14 flex-col items-start gap-2 rounded-[1.25rem] p-3 ring-1 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand sm:flex-row sm:items-start sm:gap-3 sm:p-4',
                            'bg-brand text-white ring-brand hover:bg-brand-strong dark:bg-brand dark:ring-brand dark:hover:bg-brand-strong' => $featured,
                            'bg-surface ring-line hover:bg-canvas dark:bg-gray-900 dark:ring-white/10 dark:hover:bg-white/5' => ! $featured,
                        ])
                    >
                        <span @class([
                            'flex h-10 w-10 shrink-0 items-center justify-center rounded-[12px]',
                            'bg-white/15 text-white' => $featured,
                            'bg-canvas text-brand dark:bg-white/10 dark:text-red-300' => ! $featured,
                        ])>
                            <x-filament::icon :icon="$link['icon']" class="h-5 w-5" />
                        </span>
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="flex min-w-0 items-center justify-between gap-2">
                                <strong @class([
                                    'text-sm font-semibold',
                                    'text-white' => $featured,
                                    'text-ink dark:text-white' => ! $featured,
                                ])>{{ $link['label'] }}</strong>
                                @if (! empty($link['badge']))
                                    <span class="inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold tabular-nums text-warning dark:bg-amber-950/60 dark:text-amber-200">
                                        {{ $link['badge'] }}
                                    </span>
                                @endif
                            </span>
                            <span @class([
                                'text-xs',
                                'text-white/85' => $featured,
                                'text-ink-muted dark:text-gray-400' => ! $featured,
                            ])>{{ $link['description'] }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</x-filament-panels::page>
