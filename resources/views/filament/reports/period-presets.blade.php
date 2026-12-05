{{-- Filtros de período de los reportes (docs/design.md §3 SegmentedControl y §2.5 móvil):
     presets táctiles de una sola selección y, en «Rango personalizado», las dos fechas locales.
     El rango ya resuelto se muestra debajo para que nunca quede ambiguo qué días entran. --}}
@props(['options' => [], 'current' => 'this-month', 'customFrom' => null, 'customTo' => null, 'rangeLabel' => null])

<div class="flex flex-wrap items-center gap-2">
    @foreach ($options as $option)
        <button
            type="button"
            wire:click="setPeriod('{{ $option['value'] }}')"
            aria-pressed="{{ $current === $option['value'] ? 'true' : 'false' }}"
            @class([
                'inline-flex min-h-10 items-center rounded-full px-3.5 py-2 text-sm transition-colors',
                'bg-brand font-semibold text-white' => $current === $option['value'],
                'bg-surface font-semibold text-ink ring-1 ring-line hover:bg-line-soft/60 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $current !== $option['value'],
            ])
        >{{ $option['label'] }}</button>
    @endforeach
</div>

@if ($current === 'custom')
    <div class="flex flex-wrap items-end gap-3">
        <label class="flex flex-col gap-1 text-xs font-semibold text-ink-muted dark:text-gray-400">
            Desde
            <input
                type="date"
                wire:model.live="customFrom"
                class="min-h-10 rounded-[14px] border-0 bg-surface px-3 py-2 text-sm text-ink ring-1 ring-line focus:ring-2 focus:ring-brand dark:bg-gray-900 dark:text-white dark:ring-white/10"
            />
        </label>
        <label class="flex flex-col gap-1 text-xs font-semibold text-ink-muted dark:text-gray-400">
            Hasta
            <input
                type="date"
                wire:model.live="customTo"
                class="min-h-10 rounded-[14px] border-0 bg-surface px-3 py-2 text-sm text-ink ring-1 ring-line focus:ring-2 focus:ring-brand dark:bg-gray-900 dark:text-white dark:ring-white/10"
            />
        </label>
    </div>
@endif

@if ($rangeLabel !== null)
    <p class="text-xs text-ink-muted dark:text-gray-400">Período consultado: {{ $rangeLabel }}</p>
@endif
