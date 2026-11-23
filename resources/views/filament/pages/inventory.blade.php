{{-- Inventario por lote (d-inventario.html): KPI, filtros en píldora y tabla de lotes. Tokens de docs/design.md §2. --}}
<x-filament-panels::page>
    <section aria-label="Resumen del inventario" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($this->getKpis() as $kpi)
            @include('filament.inventory.kpi-card', ['label' => $kpi['label'], 'lines' => $kpi['lines'], 'tone' => $kpi['tone']])
        @endforeach
    </section>

    @if (($negative = $this->negativeBatchCount()) > 0)
        <div role="status" class="rounded-2xl bg-warning-soft px-4 py-3 text-sm font-semibold text-warning">
            {{ $negative === 1 ? '1 lote tiene saldo negativo' : "{$negative} lotes tienen saldo negativo" }}: ajuste pendiente. Se resuelve con un conteo o una merma.
        </div>
    @endif

    <div class="grid items-start gap-5 xl:grid-cols-3">
    <div class="flex min-w-0 flex-col gap-3.5 xl:col-span-2">
    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Filtrar lotes">
        @foreach ($this->getCachedTabs() as $key => $tab)
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', '{{ $key }}')"
                aria-selected="{{ $this->activeTab === (string) $key ? 'true' : 'false' }}"
                @class([
                    'rounded-full px-3.5 py-2 text-sm',
                    'bg-brand font-semibold text-white' => $this->activeTab === (string) $key,
                    'bg-warning-soft font-bold text-warning' => $this->activeTab !== (string) $key && $key === 'expiring',
                    'bg-canvas font-semibold text-ink' => $this->activeTab !== (string) $key && $key !== 'expiring',
                ])
            >{{ $tab->getLabel() }}</button>
        @endforeach
    </div>

    {{ $this->table }}
    </div>

    @include('filament.inventory.kardex-panel', ['kardex' => $this->getKardex()])
    </div>
</x-filament-panels::page>
