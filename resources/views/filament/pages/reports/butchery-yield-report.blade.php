{{-- Reporte de rendimiento de despiece (BR-28, BR-08, BR-11, DEC-02, DEC-04 A; sección «Rendimiento»
     de d-dashboard.html y m-despiece.html). Solo tokens de docs/design.md §2 y §3: la vista no calcula
     nada (C5, C9), los kg, los porcentajes y la desviación llegan resueltos del servidor y aquí solo se
     formatean. El desglose por corte se despliega por fila (DEC-02) y las tablas se desplazan en
     horizontal a 390 px. --}}
<x-filament-panels::page>
    @php
        $activeTab = $this->activeTab();
    @endphp

    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Vista del reporte de rendimiento">
            @foreach ($this->tabs() as $item)
                <button
                    type="button"
                    wire:click="$set('tab', '{{ $item['value'] }}')"
                    aria-pressed="{{ $activeTab === $item['value'] ? 'true' : 'false' }}"
                    @class([
                        'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                        'bg-brand font-semibold text-white' => $activeTab === $item['value'],
                        'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $activeTab !== $item['value'],
                    ])
                >{{ $item['label'] }}</button>
            @endforeach
        </div>
    </div>

    @php
        $report = $this->report();
        $view = $report[$this->viewKey()];
        $totals = $view['totals'];
        $rows = $view['rows'];
        $threshold = $report['threshold_percent'];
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

    <section aria-label="Resumen del rendimiento de despiece" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($this->getKpis($totals, $threshold) as $kpi)
            @include('filament.reports.kpi-card', [
                'label' => $kpi['label'],
                'lines' => $kpi['lines'],
                'tone' => $kpi['tone'],
            ])
        @endforeach
    </section>

    <section
        aria-label="Rendimiento real contra la plantilla del despiece"
        class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">
            {{ $this->groupColumnLabel() === 'Orden' ? 'Rendimiento por orden' : 'Rendimiento por '.strtolower($this->groupColumnLabel()) }}
        </h2>
        <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
            Órdenes cerradas del período. Desviación en puntos frente a la plantilla; se marca el corte
            que supera el umbral configurado de {{ $this->decimalLabel($threshold, 2) }} puntos.
        </p>

        @if ($rows === [])
            <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                No hay despieces cerrados en el período consultado.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th scope="col" class="px-5 py-3">{{ $this->groupColumnLabel() }}</th>
                            <th scope="col" class="px-4 py-3 text-end">Entrada</th>
                            <th scope="col" class="px-4 py-3 text-end">Salida</th>
                            <th scope="col" class="px-4 py-3 text-end">Merma</th>
                            <th scope="col" class="px-4 py-3 text-end">Real</th>
                            <th scope="col" class="px-4 py-3 text-end">Plantilla</th>
                            <th scope="col" class="px-4 py-3 text-end">Desviación</th>
                            <th scope="col" class="px-4 py-3">Cortes fuera del umbral</th>
                            <th scope="col" class="px-5 py-3"><span class="sr-only">Desglose por corte</span></th>
                        </tr>
                    </thead>
                    @foreach ($rows as $row)
                        @php
                            $key = $this->rowKey($row);
                            $open = $this->isExpanded($key);
                            $overThreshold = (bool) $row['over_threshold'];
                        @endphp
                        <tbody @class(['divide-y divide-line-soft dark:divide-white/10'])>
                            <tr @class([
                                'bg-warning-soft/60 dark:bg-amber-950/30' => $overThreshold,
                            ])>
                                <td class="px-5 py-3">
                                    @if ($this->groupColumnLabel() === 'Orden')
                                        <span class="font-bold text-ink dark:text-white">{{ $row['code'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $row['closed_at_local'] }} · {{ $row['raw_material_name'] }} · {{ $row['butcher_name'] }}
                                        </span>
                                    @else
                                        <span class="font-bold text-ink dark:text-white">{{ $row['label'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $row['orders'] === 1 ? '1 orden cerrada' : $row['orders'].' órdenes cerradas' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ $this->weightLabel($row['input_kg']) }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ $this->weightLabel($row['output_kg']) }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ $this->weightLabel($row['shrinkage_kg']) }}
                                    <span class="block text-xs text-ink-muted dark:text-gray-400">
                                        {{ $this->percentCell($row['shrinkage_percent']) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                    {{ $this->percentCell($row['actual_yield_percent']) }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ $this->percentCell($row['expected_yield_percent']) }}
                                </td>
                                <td class="px-4 py-3 text-end">
                                    <span @class([
                                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-bold',
                                        'bg-warning-soft text-warning dark:bg-amber-950/60 dark:text-amber-200' => $overThreshold,
                                        'bg-success-soft text-success dark:bg-emerald-950/50 dark:text-emerald-200' => ! $overThreshold,
                                    ])>
                                        @if ($overThreshold)
                                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" class="h-3.5 w-3.5">
                                                <path d="M10 2 1 18h18L10 2Zm0 4.5 5.6 9.5H4.4L10 6.5Zm-.9 2.4v3.6h1.8V8.9H9.1Zm0 4.5v1.8h1.8v-1.8H9.1Z" />
                                            </svg>
                                        @endif
                                        {{ $this->pointsCell($row['deviation_points']) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    @php
                                        $alertCuts = (int) $row['alert_cuts'];
                                        $alertOrders = (int) ($row['alert_orders'] ?? ($alertCuts > 0 ? 1 : 0));
                                    @endphp
                                    @if ($alertCuts === 0)
                                        <span class="text-xs font-semibold text-success dark:text-emerald-300">Dentro del umbral</span>
                                    @else
                                        <span class="text-xs font-bold text-warning dark:text-amber-200">
                                            {{ $alertCuts === 1 ? '1 corte' : $alertCuts.' cortes' }}
                                        </span>
                                        @if ($this->groupColumnLabel() !== 'Orden')
                                            <span class="block text-xs text-ink-muted dark:text-gray-400">
                                                {{ $alertOrders === 1 ? '1 orden con alerta' : $alertOrders.' órdenes con alerta' }}
                                            </span>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-end">
                                    <button
                                        type="button"
                                        wire:click="toggleExpanded('{{ $key }}')"
                                        aria-expanded="{{ $open ? 'true' : 'false' }}"
                                        aria-controls="detalle-{{ str_replace(':', '-', $key) }}"
                                        @class([
                                            'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-xs font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                                            'bg-brand text-white' => $open,
                                            'bg-surface text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => ! $open,
                                        ])
                                    >{{ $open ? 'Ocultar cortes' : 'Ver cortes' }}</button>
                                </td>
                            </tr>

                            @if ($open)
                                <tr>
                                    <td colspan="9" class="bg-canvas/60 px-4 py-4 dark:bg-white/5">
                                        <div class="overflow-x-auto" id="detalle-{{ str_replace(':', '-', $key) }}">
                                            <table class="w-full border-collapse text-sm tabular-nums">
                                                <caption class="px-1 pb-2 text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">
                                                    Desglose por corte {{ $this->groupColumnLabel() === 'Orden' ? 'de la orden' : 'consolidado del grupo' }}
                                                </caption>
                                                <thead>
                                                    <tr class="border-b border-line text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                                                        <th scope="col" class="px-3 py-2">Corte</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Kg esperados</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Kg reales</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Real</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Plantilla</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Desviación</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Participación</th>
                                                        <th scope="col" class="px-3 py-2 text-end">Costo asignado</th>
                                                    </tr>
                                                </thead>
                                                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                                                    @foreach ($row['cuts'] as $cut)
                                                        <tr @class([
                                                            'bg-warning-soft/70 dark:bg-amber-950/40' => (bool) $cut['over_threshold'],
                                                        ])>
                                                            <td class="px-3 py-2">
                                                                <span class="font-semibold text-ink dark:text-white">{{ $cut['cut_name'] }}</span>
                                                                @if ($cut['over_threshold'])
                                                                    <span class="mt-1 inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning ring-1 ring-warning/20 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-500/30">
                                                                        Sobre el umbral
                                                                    </span>
                                                                @endif
                                                            </td>
                                                            <td class="px-3 py-2 text-end text-ink dark:text-white">
                                                                {{ $this->weightLabel($cut['expected_weight_kg']) }}
                                                            </td>
                                                            <td class="px-3 py-2 text-end text-ink dark:text-white">
                                                                {{ $this->weightLabel($cut['actual_weight_kg']) }}
                                                            </td>
                                                            <td class="px-3 py-2 text-end font-semibold text-ink dark:text-white">
                                                                {{ $this->percentCell($cut['actual_yield_percent']) }}
                                                            </td>
                                                            <td class="px-3 py-2 text-end text-ink dark:text-white">
                                                                {{ $this->percentCell($cut['expected_yield_percent']) }}
                                                            </td>
                                                            <td class="px-3 py-2 text-end">
                                                                <span @class([
                                                                    'font-bold',
                                                                    'text-warning dark:text-amber-200' => (bool) $cut['over_threshold'],
                                                                    'text-success dark:text-emerald-300' => ! $cut['over_threshold'],
                                                                ])>{{ $this->pointsCell($cut['deviation_percent']) }}</span>
                                                            </td>
                                                            <td class="px-3 py-2 text-end text-ink dark:text-white">
                                                                {{ $this->percentCell($cut['share_percent']) }}
                                                            </td>
                                                            <td class="px-3 py-2 text-end text-ink dark:text-white">
                                                                {{ $this->moneyLabel($cut['allocated_cost']) }}
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    @endforeach
                    <tfoot>
                        <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                            <td class="px-5 py-3 text-ink dark:text-white">
                                Total del período
                                <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">
                                    {{ $totals['orders'] === 1 ? '1 orden cerrada' : $totals['orders'].' órdenes cerradas' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->weightLabel($totals['input_kg']) }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->weightLabel($totals['output_kg']) }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ $this->weightLabel($totals['shrinkage_kg']) }}
                                <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">
                                    {{ $this->percentCell($totals['shrinkage_percent']) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->percentCell($totals['actual_yield_percent']) }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->percentCell($totals['expected_yield_percent']) }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->pointsCell($totals['deviation_points']) }}</td>
                            <td class="px-4 py-3 text-ink dark:text-white">
                                {{ $totals['alert_cuts'] === 1 ? '1 corte' : $totals['alert_cuts'].' cortes' }}
                            </td>
                            <td class="px-5 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>
</x-filament-panels::page>
