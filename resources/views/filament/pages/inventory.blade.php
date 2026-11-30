{{-- Inventario por lote (d-inventario.html): KPI, filtros en píldora y tabla de lotes. Tokens de docs/design.md §2. --}}
<x-filament-panels::page>
    <section aria-label="Resumen del inventario" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($this->getKpis() as $kpi)
            @include('filament.inventory.kpi-card', ['label' => $kpi['label'], 'lines' => $kpi['lines'], 'tone' => $kpi['tone']])
        @endforeach
    </section>

    @if (($negative = $this->negativeBatchCount()) > 0)
        <div role="status" class="rounded-2xl bg-warning-soft px-4 py-3 text-sm font-semibold text-warning dark:bg-amber-950/50 dark:text-amber-200 dark:ring-1 dark:ring-amber-500/30">
            {{ $negative === 1 ? '1 lote tiene saldo negativo' : "{$negative} lotes tienen saldo negativo" }}: ajuste pendiente. Se resuelve con un conteo o una merma.
        </div>
    @endif

    <div class="grid items-start gap-5 xl:grid-cols-3">
    <div class="flex min-w-0 flex-col gap-3.5 xl:col-span-2">
    <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar lotes">
        @foreach ($this->getCachedTabs() as $key => $tab)
            <button
                type="button"
                wire:click="$set('activeTab', '{{ $key }}')"
                aria-pressed="{{ $this->activeTab === (string) $key ? 'true' : 'false' }}"
                @class([
                    'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                    'bg-brand font-semibold text-white' => $this->activeTab === (string) $key,
                    'bg-warning-soft font-bold text-warning ring-1 ring-warning/20 hover:bg-warning-soft/80 dark:bg-amber-950/50 dark:text-amber-200 dark:ring-amber-500/30 dark:hover:bg-amber-950/70' => $this->activeTab !== (string) $key && $key === 'expiring',
                    'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10' => $this->activeTab !== (string) $key && $key !== 'expiring',
                ])
            >{{ $tab->getLabel() }}</button>
        @endforeach
    </div>

    {{ $this->table }}
    </div>

    @include('filament.inventory.kardex-panel', ['kardex' => $this->getKardex()])
    </div>
</x-filament-panels::page>
