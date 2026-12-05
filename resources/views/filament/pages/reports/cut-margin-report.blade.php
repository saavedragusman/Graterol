{{-- Reporte de margen por corte (BR-28, DEC-01 C, DEC-04 A; sección «Margen por corte» de
     d-dashboard.html). Solo tokens de docs/design.md §2 y §3: la vista no calcula nada (C5, C9),
     los porcentajes y los montos llegan resueltos del servidor y aquí solo se formatean. --}}
<x-filament-panels::page>
    @php
        $tab = $this->activeTab();
    @endphp

    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Pestañas del reporte">
            @foreach ($this->tabs() as $item)
                <button
                    type="button"
                    wire:click="$set('tab', '{{ $item['value'] }}')"
                    aria-pressed="{{ $tab === $item['value'] ? 'true' : 'false' }}"
                    @class([
                        'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                        'bg-brand font-semibold text-white' => $tab === $item['value'],
                        'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $tab !== $item['value'],
                    ])
                >{{ $item['label'] }}</button>
            @endforeach
        </div>

        <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar por tipo de producto">
            @foreach ($this->productTypeOptions() as $option)
                <button
                    type="button"
                    wire:click="setProductType('{{ $option['value'] }}')"
                    aria-pressed="{{ $this->productType === $option['value'] ? 'true' : 'false' }}"
                    @class([
                        'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                        'bg-brand font-semibold text-white' => $this->productType === $option['value'],
                        'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $this->productType !== $option['value'],
                    ])
                >{{ $option['label'] }}</button>
            @endforeach
        </div>
    </div>

    @if ($tab === 'realized')
        @php
            $report = $this->realizedReport();
            $totals = $report['totals'];
            $rows = $report['rows'];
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

        <section aria-label="Resumen del margen realizado" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($this->getRealizedKpis($report) as $kpi)
                @include('filament.reports.kpi-card', [
                    'label' => $kpi['label'],
                    'lines' => $kpi['lines'],
                    'tone' => $kpi['tone'],
                ])
            @endforeach
        </section>

        <section
            aria-label="Margen por corte de las ventas confirmadas del período"
            class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
        >
            <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Margen por corte</h2>
            <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
                Ventas confirmadas del período, netas de IVA y de devoluciones atribuidas a su venta.
            </p>

            @if ($rows === [])
                <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                    No hay ventas confirmadas de {{ $this->productType === 'all' ? 'ningún producto' : 'derivados (cortes)' }} en el período consultado.
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm tabular-nums">
                        <thead>
                            <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                                <th class="px-5 py-3">Corte</th>
                                <th class="px-4 py-3 text-end">Cantidad</th>
                                <th class="px-4 py-3 text-end">Precio prom.</th>
                                <th class="px-4 py-3 text-end">Costo prom.</th>
                                <th class="px-4 py-3 text-end">Ingreso</th>
                                <th class="px-4 py-3 text-end">Costo</th>
                                <th class="px-4 py-3 text-end">Margen</th>
                                <th class="px-5 py-3">Margen %</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line-soft dark:divide-white/10">
                            @foreach ($rows as $row)
                                <tr @class([
                                    'bg-warning-soft/70 dark:bg-amber-950/40' => $row['has_incomplete_cost'],
                                ])>
                                    <td class="px-5 py-3">
                                        <span class="font-bold text-ink dark:text-white">{{ $row['product_name'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $this->typeLabel($row['product_type']) }} · {{ $this->unitLabel($row['unit']) }}
                                        </span>
                                        @if ($row['has_incomplete_cost'])
                                            <span class="mt-1 inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning ring-1 ring-warning/20 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-500/30">
                                                Costo incompleto
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->quantityLabel($row['quantity'], $row['unit']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->unitAmountLabel($row['avg_price_usd']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->unitAmountLabel($row['avg_cost_usd']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($row['revenue_usd'], 'USD') }}
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ \App\Support\ValueObjects\Money::display($row['revenue_ves'], 'VES') }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($row['cost_usd'], 'USD') }}
                                    </td>
                                    <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display($row['margin_usd'], 'USD') }}
                                    </td>
                                    <td class="px-5 py-3">
                                        <div class="flex items-center gap-2">
                                            <svg
                                                viewBox="0 0 100 8"
                                                preserveAspectRatio="none"
                                                role="img"
                                                aria-label="Margen {{ $this->percentLabel($row['margin_percent']) }} % sobre el ingreso"
                                                class="h-2 w-20 text-brand dark:text-red-300"
                                            >
                                                <rect x="0" y="0" width="100" height="8" rx="4" fill="currentColor" opacity="0.18" />
                                                <rect x="0" y="0" width="{{ $row['margin_bar'] }}" height="8" rx="4" fill="currentColor" />
                                            </svg>
                                            <strong class="min-w-14 text-end text-ink dark:text-white">
                                                {{ $this->percentCell($row['margin_percent']) }}
                                            </strong>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                                <td class="px-5 py-3 text-ink dark:text-white">Total del período</td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ $this->decimalLabel($totals['quantity'], 3) }}
                                </td>
                                <td class="px-4 py-3"></td>
                                <td class="px-4 py-3"></td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($totals['revenue_usd'], 'USD') }}
                                    <span class="block text-xs font-semibold text-ink-muted dark:text-gray-400">
                                        {{ \App\Support\ValueObjects\Money::display($totals['revenue_ves'], 'VES') }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($totals['cost_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($totals['margin_usd'], 'USD') }}
                                </td>
                                <td class="px-5 py-3 text-end text-ink dark:text-white">
                                    {{ $this->percentCell($totals['margin_percent']) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>
    @else
        @php
            $catalog = $this->catalogReport();
            $catalogRows = $catalog['rows'];
        @endphp

        <section aria-label="Resumen de la referencia de catálogo" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($this->getCatalogKpis($catalog) as $kpi)
                @include('filament.reports.kpi-card', [
                    'label' => $kpi['label'],
                    'lines' => $kpi['lines'],
                    'tone' => $kpi['tone'],
                ])
            @endforeach
        </section>

        <section
            aria-label="Precio detal vigente contra el último costo asignado del despiece"
            class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10"
        >
            <h2 class="px-5 pt-4 font-display text-base font-bold text-ink dark:text-white">Referencia de catálogo</h2>
            <p class="px-5 pb-3 text-xs text-ink-muted dark:text-gray-400">
                Precio detal vigente contra el costo del último despiece cerrado. Sin precio o sin despiece no se asume nada: la fila queda en «—».
            </p>

            @if ($catalogRows === [])
                <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                    No hay productos activos con el filtro elegido.
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm tabular-nums">
                        <thead>
                            <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                                <th class="px-5 py-3">Corte</th>
                                <th class="px-4 py-3 text-end">Precio detal</th>
                                <th class="px-4 py-3 text-end">Precio USD</th>
                                <th class="px-4 py-3 text-end">Último costo USD</th>
                                <th class="px-4 py-3 text-end">Margen USD</th>
                                <th class="px-4 py-3">Margen %</th>
                                <th class="px-5 py-3">Cierre del despiece</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line-soft dark:divide-white/10">
                            @foreach ($catalogRows as $row)
                                <tr @class([
                                    'bg-warning-soft/70 dark:bg-amber-950/40' => $row['missing_price'] || $row['missing_cost'],
                                ])>
                                    <td class="px-5 py-3">
                                        <span class="font-bold text-ink dark:text-white">{{ $row['product_name'] }}</span>
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">
                                            {{ $this->typeLabel($row['product_type']) }} · {{ $this->unitLabel($row['unit']) }}
                                        </span>
                                        @if ($row['missing_price'] || $row['missing_cost'])
                                            <span class="mt-1 inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning ring-1 ring-warning/20 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-500/30">
                                                {{ $row['missing_price'] ? 'Sin precio detal' : 'Sin despiece cerrado' }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        @if ($row['price_amount'] === null)
                                            —
                                        @else
                                            {{ \App\Support\ValueObjects\Money::display($row['price_amount'], (string) $row['price_currency']) }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->unitAmountLabel($row['price_usd']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end text-ink dark:text-white">
                                        {{ $this->unitAmountLabel($row['cost_usd']) }}
                                    </td>
                                    <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                        {{ $row['margin_usd'] === null ? '—' : \App\Support\ValueObjects\Money::display($row['margin_usd'], 'USD') }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <svg
                                                viewBox="0 0 100 8"
                                                preserveAspectRatio="none"
                                                role="img"
                                                aria-label="Margen de referencia {{ $this->percentLabel($row['margin_percent']) }} % sobre el precio detal"
                                                class="h-2 w-20 text-brand dark:text-red-300"
                                            >
                                                <rect x="0" y="0" width="100" height="8" rx="4" fill="currentColor" opacity="0.18" />
                                                <rect x="0" y="0" width="{{ $row['margin_bar'] ?? 0 }}" height="8" rx="4" fill="currentColor" />
                                            </svg>
                                            <strong class="min-w-14 text-end text-ink dark:text-white">
                                                {{ $this->percentCell($row['margin_percent']) }}
                                            </strong>
                                        </div>
                                    </td>
                                    <td class="px-5 py-3 text-ink-muted dark:text-gray-400">
                                        {{ $row['closed_at_local'] ?? '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif
</x-filament-panels::page>
