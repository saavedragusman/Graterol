{{-- Reporte de inventario valorizado (DEC-06, BR-14, BR-15, BR-17, DEC-04 A; d-inventario.html y
     la sección de inventario de d-dashboard.html). Solo tokens de docs/design.md §2 y §3: la vista no
     calcula nada (C5, C9), los kg, los montos y los promedios llegan resueltos del servidor y aquí
     solo se formatean. Tablas con overflow-x-auto y KPIs en una columna a 390 px. --}}
<x-filament-panels::page>
    @php
        $report = $this->report();
        $kpis = $this->getKpis($report);
        $activeTab = $this->activeTab();
        $groups = $this->productGroups($report);
        $types = $report['types'];
        $shrinkage = $report['shrinkage'];
        $negative = $report['negative_balances'];
    @endphp

    <div class="flex flex-wrap gap-2" role="group" aria-label="Filtro por tipo de producto">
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

    <div class="flex flex-col gap-3">
        @include('filament.reports.period-presets', [
            'options' => $this->periodOptions(),
            'current' => $this->selectedPeriod()->value,
            'customFrom' => $this->customFrom,
            'customTo' => $this->customTo,
            'rangeLabel' => $report['range']['label'],
        ])
        <p class="text-xs text-ink-muted dark:text-gray-400">
            El período afecta solo las mermas: la valorización es a la fecha de consulta.
        </p>
    </div>

    <section aria-label="Resumen del inventario valorizado" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($kpis as $kpi)
            @include('filament.reports.kpi-card', [
                'label' => $kpi['label'],
                'lines' => $kpi['lines'],
                'tone' => $kpi['tone'],
            ])
        @endforeach
    </section>

    <section
        aria-label="Resumen por tipo de producto"
        class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Resumen por tipo de producto</h2>
        <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
            Stock y valor de los lotes vivos por tipo, con el valor en la moneda de cada lote y el total normalizado a USD.
        </p>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead>
                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                        <th scope="col" class="px-5 py-3">Tipo</th>
                        <th scope="col" class="px-4 py-3 text-end">Productos</th>
                        <th scope="col" class="px-4 py-3 text-end">Lotes</th>
                        <th scope="col" class="px-4 py-3 text-end">Stock</th>
                        <th scope="col" class="px-4 py-3 text-end">Valor USD</th>
                        <th scope="col" class="px-4 py-3 text-end">Valor Bs</th>
                        <th scope="col" class="px-4 py-3 text-end">Normalizado USD</th>
                        <th scope="col" class="px-4 py-3 text-end">Por vencer</th>
                        <th scope="col" class="px-5 py-3 text-end">Vencidos</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                    @foreach ($types as $type)
                        <tr>
                            <td class="px-5 py-3">
                                <span class="font-bold text-ink dark:text-white">{{ $type['label'] }}</span>
                                @if (! $type['normalized'])
                                    <span class="mt-1 block text-xs font-bold text-warning dark:text-amber-200">
                                        {{ $type['product_count'] === 1 ? '1 producto sin tasa' : $type['product_count'].' productos, alguno sin tasa' }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $type['product_count'] }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $type['active_batches'] }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->stockLabel($type['stock_by_unit']) }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ $this->moneyLabel($type['value_by_currency']['USD'] ?? null, 'USD') }}
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ $this->moneyLabel($type['value_by_currency']['VES'] ?? null, 'VES') }}
                            </td>
                            <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                {{ $type['normalized_usd'] === null ? '—' : $this->moneyLabel($type['normalized_usd'], 'USD') }}
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $type['expiring_batches'] }}</td>
                            <td class="px-5 py-3 text-end">
                                <span @class([
                                    'font-bold text-warning dark:text-amber-200' => $type['expired_batches'] > 0,
                                    'text-ink dark:text-white' => $type['expired_batches'] === 0,
                                ])>{{ $type['expired_batches'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                        <td class="px-5 py-3 text-ink dark:text-white">Total del inventario</td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ array_sum(array_column($types, 'product_count')) }}
                        </td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $report['totals']['active_batches'] }}</td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->stockLabel($report['totals']['stock_by_unit']) }}</td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ $this->moneyLabel($report['totals']['value_by_currency']['USD'] ?? null, 'USD') }}
                        </td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ $this->moneyLabel($report['totals']['value_by_currency']['VES'] ?? null, 'VES') }}
                        </td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ $report['totals']['normalized_usd'] === null ? '—' : $this->moneyLabel($report['totals']['normalized_usd'], 'USD') }}
                        </td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $report['totals']['expiring_batches'] }}</td>
                        <td class="px-5 py-3 text-end text-ink dark:text-white">{{ $report['totals']['expired_batches'] }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <section
        aria-label="Valorización por producto y moneda del lote"
        class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">
            {{ $activeTab === 'all' ? 'Valorización por producto' : 'Valorización: '.$this->activeTabLabel() }}
        </h2>
        <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
            El valor de cada lote va en su moneda y se normaliza a USD con la tasa con la que se compró;
            el costo promedio del producto se calcula sobre el valor normalizado.
        </p>

        @php
            $hasRows = collect($groups)->contains(fn (array $group): bool => $group['rows'] !== []);
        @endphp

        @if (! $hasRows)
            <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                No hay lotes con stock para el filtro elegido.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th scope="col" class="px-5 py-3">Producto</th>
                            <th scope="col" class="px-4 py-3 text-end">Lotes</th>
                            <th scope="col" class="px-4 py-3 text-end">Stock</th>
                            <th scope="col" class="px-4 py-3">Valor por moneda del lote</th>
                            <th scope="col" class="px-4 py-3 text-end">Costo prom. USD</th>
                            <th scope="col" class="px-4 py-3 text-end">Normalizado USD</th>
                            <th scope="col" class="px-4 py-3 text-end">Por vencer</th>
                            <th scope="col" class="px-5 py-3 text-end">Vencidos</th>
                        </tr>
                    </thead>
                    @foreach ($groups as $group)
                        @if ($group['rows'] === [])
                            @continue
                        @endif
                        <tbody>
                            <tr class="bg-canvas/70 dark:bg-white/5">
                                <th scope="colgroup" colspan="8" class="px-5 py-2 text-left text-xs font-bold uppercase tracking-wider text-ink-muted dark:text-gray-300">
                                    {{ $group['label'] }}
                                </th>
                            </tr>
                            @foreach ($group['rows'] as $row)
                                <tr class="border-b border-line-soft dark:border-white/10">
                                    <td class="px-5 py-3">
                                        <span class="font-bold text-ink dark:text-white">{{ $row['name'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $this->unitLabel($row['unit']) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $row['active_batches'] }}</td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->weightLabel($row['stock']) }} {{ $this->unitLabel($row['unit']) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <ul class="flex flex-col gap-1">
                                            @foreach ($row['currency_breakdown'] as $line)
                                                <li class="flex flex-wrap items-baseline gap-1.5 text-xs">
                                                    <span class="font-bold text-ink dark:text-white">{{ $line['currency'] }}</span>
                                                    <span class="text-ink dark:text-white">{{ $this->moneyLabel($line['value'], $line['currency']) }}</span>
                                                    <span class="text-ink-muted dark:text-gray-400">
                                                        prom. {{ $this->unitCostLabel($line['avg_cost']) }}
                                                        · {{ $this->weightLabel($line['stock']) }} {{ $this->unitLabel($row['unit']) }}
                                                    </span>
                                                    @if (! $line['normalized'])
                                                        <span class="inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 font-bold text-warning ring-1 ring-warning/20 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-500/30">
                                                            Sin tasa: no se normaliza
                                                        </span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->unitCostLabel($row['avg_cost_usd']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                        {{ $row['normalized_usd'] === null ? '—' : $this->moneyLabel($row['normalized_usd'], 'USD') }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $row['expiring_batches'] }}</td>
                                    <td class="px-5 py-3 text-end">
                                        <span @class([
                                            'font-bold text-warning dark:text-amber-200' => $row['expired_batches'] > 0,
                                            'text-ink dark:text-white' => $row['expired_batches'] === 0,
                                        ])>{{ $row['expired_batches'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        @endif
    </section>

    <section
        aria-label="Mermas del período por tipo"
        class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
    >
        <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Mermas del período</h2>
        <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
            Kg perdidos y valor al costo por tipo de merma, en la moneda del lote y normalizado a USD.
        </p>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead>
                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                        <th scope="col" class="px-5 py-3">Tipo de merma</th>
                        <th scope="col" class="px-4 py-3 text-end">Kg</th>
                        <th scope="col" class="px-4 py-3 text-end">Valor USD</th>
                        <th scope="col" class="px-4 py-3 text-end">Valor Bs</th>
                        <th scope="col" class="px-5 py-3 text-end">Normalizado USD</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                    @foreach ($shrinkage['types'] as $row)
                        <tr>
                            <td class="px-5 py-3 font-semibold text-ink dark:text-white">{{ $row['label'] }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->weightLabel($row['kg']) }} kg</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ $this->moneyLabel($row['value_by_currency']['USD'] ?? null, 'USD') }}
                            </td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">
                                {{ $this->moneyLabel($row['value_by_currency']['VES'] ?? null, 'VES') }}
                            </td>
                            <td class="px-5 py-3 text-end font-bold text-ink dark:text-white">
                                {{ $row['normalized_usd'] === null ? '—' : $this->moneyLabel($row['normalized_usd'], 'USD') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                        <td class="px-5 py-3 text-ink dark:text-white">Total de mermas</td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $this->weightLabel($shrinkage['total']['kg']) }} kg</td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ $this->moneyLabel($shrinkage['total']['value_by_currency']['USD'] ?? null, 'USD') }}
                        </td>
                        <td class="px-4 py-3 text-end text-ink dark:text-white">
                            {{ $this->moneyLabel($shrinkage['total']['value_by_currency']['VES'] ?? null, 'VES') }}
                        </td>
                        <td class="px-5 py-3 text-end text-ink dark:text-white">
                            {{ $shrinkage['total']['normalized_usd'] === null ? '—' : $this->moneyLabel($shrinkage['total']['normalized_usd'], 'USD') }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    @if ($negative !== [])
        <section
            aria-label="Saldos negativos del inventario"
            class="overflow-hidden rounded-[1.375rem] bg-warning-soft ring-1 ring-warning/20 dark:bg-amber-950/50 dark:ring-amber-500/30"
        >
            <h2 class="px-5 pt-4 font-display text-base font-bold text-warning dark:text-amber-200">Saldos negativos</h2>
            <p class="px-5 pb-3 text-xs font-semibold text-warning dark:text-amber-200">
                Lotes con saldo negativo (BR-17). Se informan aparte y no se suman al valor del inventario.
            </p>

            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-warning/20 text-left text-xs font-semibold uppercase tracking-wider text-warning dark:border-amber-500/30 dark:text-amber-200">
                            <th scope="col" class="px-5 py-3">Lote</th>
                            <th scope="col" class="px-4 py-3">Producto</th>
                            <th scope="col" class="px-4 py-3">Tipo</th>
                            <th scope="col" class="px-4 py-3 text-end">Saldo</th>
                            <th scope="col" class="px-5 py-3">Moneda</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-warning/10 dark:divide-amber-500/20">
                        @foreach ($negative as $item)
                            <tr>
                                <td class="px-5 py-3 font-bold text-warning dark:text-amber-200">{{ $item['batch_code'] }}</td>
                                <td class="px-4 py-3 text-ink dark:text-white">{{ $item['product_name'] }}</td>
                                <td class="px-4 py-3 text-ink dark:text-white">{{ $item['product_type_label'] }}</td>
                                <td class="px-4 py-3 text-end font-bold text-warning dark:text-amber-200">
                                    {{ $this->weightLabel($item['balance']) }} {{ $this->unitLabel($item['unit']) }}
                                </td>
                                <td class="px-5 py-3 text-ink dark:text-white">{{ $item['currency'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</x-filament-panels::page>
