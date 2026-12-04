{{-- Reporte de cuentas por cobrar por antigüedad (BR-35, docs/design.md §2 y §4). Solo tokens del tema. --}}
<x-filament-panels::page>
    @php
        $report = $this->report();
        $rows = $report['rows'];
        $totals = $report['totals'];
        $canCollect = $this->canCollect();
    @endphp

    <section aria-label="Resumen de cuentas por cobrar" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($this->getKpis() as $kpi)
            @include('filament.inventory.kpi-card', ['label' => $kpi['label'], 'lines' => $kpi['lines'], 'tone' => $kpi['tone']])
        @endforeach
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                wire:click="$set('onlyOverdue', false)"
                aria-pressed="{{ ! $this->onlyOverdue ? 'true' : 'false' }}"
                @class([
                    'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors',
                    'bg-brand font-semibold text-white' => ! $this->onlyOverdue,
                    'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $this->onlyOverdue,
                ])
            >Todos con saldo</button>
            <button
                type="button"
                wire:click="$set('onlyOverdue', true)"
                aria-pressed="{{ $this->onlyOverdue ? 'true' : 'false' }}"
                @class([
                    'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors',
                    'bg-brand font-semibold text-white' => $this->onlyOverdue,
                    'bg-warning-soft font-bold text-warning ring-1 ring-warning/20 hover:bg-warning-soft/80 dark:bg-amber-950/50 dark:text-amber-200 dark:ring-amber-500/30' => ! $this->onlyOverdue,
                ])
            >Solo vencidos</button>
        </div>

        <label class="flex min-w-64 items-center gap-2 rounded-[14px] bg-surface px-3.5 py-2 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4 text-ink-muted dark:text-gray-400" />
            <input
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Buscar cliente o cédula/RIF"
                class="w-full border-0 bg-transparent p-0 text-sm text-ink placeholder:text-ink-muted focus:outline-none focus:ring-0 dark:text-white"
            />
        </label>
    </div>

    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        @if ($rows === [])
            <p class="px-5 py-8 text-center text-sm text-ink-muted dark:text-gray-400">
                No hay clientes con saldo por cobrar bajo los filtros actuales.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Cliente</th>
                            <th class="px-4 py-3 text-end">Al día</th>
                            <th class="px-4 py-3 text-end">1–15 días</th>
                            <th class="px-4 py-3 text-end">16–30 días</th>
                            <th class="px-4 py-3 text-end">&gt; 30 días</th>
                            <th class="px-4 py-3 text-end">Saldo total</th>
                            <th class="px-5 py-3 text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-5 py-3">
                                    <a href="{{ $this->statementUrl($row['customer_id']) }}" class="font-bold text-ink hover:text-brand hover:underline dark:text-white dark:hover:text-red-300">
                                        {{ $row['customer_name'] }}
                                    </a>
                                    <span class="block text-xs text-ink-muted dark:text-gray-400">
                                        {{ $row['document_id'] }}
                                        @if ($row['max_days_overdue'] > 0)
                                            · <span class="font-semibold text-warning dark:text-amber-300">Máx. {{ $row['max_days_overdue'] }} d vencido</span>
                                        @endif
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($row['current_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($row['days_1_15_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end text-warning dark:text-amber-300">
                                    {{ \App\Support\ValueObjects\Money::display($row['days_16_30_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end font-semibold text-brand dark:text-red-300">
                                    {{ \App\Support\ValueObjects\Money::display($row['days_over_30_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($row['total_usd'], 'USD') }}
                                </td>
                                <td class="px-5 py-3 text-end">
                                    <div class="inline-flex items-center gap-2">
                                        <a
                                            href="{{ $this->statementUrl($row['customer_id']) }}"
                                            class="inline-flex min-h-9 items-center rounded-lg px-2.5 py-1.5 text-xs font-semibold text-ink ring-1 ring-line hover:bg-canvas dark:text-gray-200 dark:ring-white/15 dark:hover:bg-white/10"
                                        >
                                            Estado de cuenta
                                        </a>
                                        @if ($canCollect)
                                            <button
                                                type="button"
                                                wire:click="mountAction('registerPayment', { customerId: {{ $row['customer_id'] }} })"
                                                class="inline-flex min-h-9 items-center rounded-lg bg-brand px-3 py-1.5 text-xs font-bold text-white hover:bg-brand-strong"
                                            >
                                                Registrar abono
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-line bg-canvas/70 font-bold dark:border-white/15 dark:bg-white/5">
                            <td class="px-5 py-3 text-ink dark:text-white">Totales ({{ $totals['customers_count'] }})</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($totals['current_usd'], 'USD') }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($totals['days_1_15_usd'], 'USD') }}</td>
                            <td class="px-4 py-3 text-end text-warning dark:text-amber-300">{{ \App\Support\ValueObjects\Money::display($totals['days_16_30_usd'], 'USD') }}</td>
                            <td class="px-4 py-3 text-end text-brand dark:text-red-300">{{ \App\Support\ValueObjects\Money::display($totals['days_over_30_usd'], 'USD') }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ \App\Support\ValueObjects\Money::display($totals['total_usd'], 'USD') }}</td>
                            <td class="px-5 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>

    <x-filament-actions::modals />
</x-filament-panels::page>
