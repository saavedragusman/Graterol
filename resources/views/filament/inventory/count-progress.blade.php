{{-- Avance del conteo («N de M lotes pesados»): ProgressBar de design.md §3 con tokens (brand sobre canvas), sin estilos en línea. --}}
@php
    $record = $getRecord();
    $total = $record->lines()->count();
    $weighed = $record->lines()->whereNotNull('counted_weight_kg')->count();
@endphp

<div class="flex flex-col gap-2">
    <span class="text-sm font-semibold tabular-nums text-ink-muted dark:text-gray-400">{{ $weighed }} de {{ $total }} lotes pesados</span>
    <progress
        max="{{ max($total, 1) }}"
        value="{{ $weighed }}"
        aria-label="{{ $weighed }} de {{ $total }} lotes pesados"
        class="h-2 w-full appearance-none overflow-hidden rounded-full bg-canvas dark:bg-white/10 [&::-moz-progress-bar]:rounded-full [&::-moz-progress-bar]:bg-brand [&::-webkit-progress-bar]:bg-canvas dark:[&::-webkit-progress-bar]:bg-white/10 [&::-webkit-progress-value]:rounded-full [&::-webkit-progress-value]:bg-brand"
    ></progress>
</div>
