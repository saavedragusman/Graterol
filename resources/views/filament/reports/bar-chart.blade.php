{{-- Gráfico de barras de los reportes (DEC-07: HTML/CSS + Alpine.js, cero dependencias).
     Las barras llegan con el porcentaje ya calculado en el servidor (C5, C9, sin float en la vista):
     'percent' es 0..100 y 'display' es el texto para el tooltip dinámico. --}}
@props(['bars' => [], 'ariaLabel' => '', 'tone' => 'brand', 'height' => 'h-48'])

@php
    $count = count($bars);
    $barToneClasses = match ($tone) {
        'neutral' => [
            'default' => 'bg-chart-neutral/45 group-hover:bg-chart-neutral group-focus-visible:bg-chart-neutral dark:bg-gray-500/45 dark:group-hover:bg-gray-400',
            'highlight' => 'bg-chart-neutral group-hover:bg-ink group-focus-visible:bg-ink dark:bg-gray-400 dark:group-hover:bg-gray-300',
        ],
        'success' => [
            'default' => 'bg-success/35 group-hover:bg-success group-focus-visible:bg-success dark:bg-emerald-400/35 dark:group-hover:bg-emerald-400',
            'highlight' => 'bg-success group-hover:bg-success/90 group-focus-visible:bg-success/90 dark:bg-emerald-400',
        ],
        'warning' => [
            'default' => 'bg-warning/35 group-hover:bg-warning group-focus-visible:bg-warning dark:bg-amber-400/35 dark:group-hover:bg-amber-400',
            'highlight' => 'bg-warning group-hover:bg-warning/90 group-focus-visible:bg-warning/90 dark:bg-amber-400',
        ],
        default => [
            'default' => 'bg-chart-muted group-hover:bg-brand group-focus-visible:bg-brand dark:bg-red-300/35 dark:group-hover:bg-red-400 dark:group-focus-visible:bg-red-400',
            'highlight' => 'bg-brand group-hover:bg-brand-strong group-focus-visible:bg-brand-strong dark:bg-red-400 dark:group-hover:bg-red-300',
        ],
    };
@endphp

<div
    x-data="{ active: null }"
    @mouseleave="active = null"
    @keydown.escape.window="active = null"
    class="flex flex-col gap-2"
>
    <div
        role="img"
        aria-label="{{ $ariaLabel }}"
        class="relative flex w-full items-end gap-1.5 border-b border-line pt-6 dark:border-white/10 sm:gap-2.5 {{ $height }}"
    >
        {{-- Líneas guía horizontales de referencia --}}
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 bottom-0 top-6 flex flex-col justify-between">
            <div class="border-t border-dashed border-line-soft dark:border-white/5"></div>
            <div class="border-t border-dashed border-line-soft dark:border-white/5"></div>
            <div class="border-t border-dashed border-line-soft dark:border-white/5"></div>
            <div></div>
        </div>

        @foreach ($bars as $index => $bar)
            @php
                $percent = max(0, min(100, (int) ($bar['percent'] ?? 0)));
                $isMuted = (bool) ($bar['muted'] ?? false);
                $isLast = $index === $count - 1;
                $tooltipBottom = $isMuted ? '14px' : "calc({$percent}% + 10px)";
                $edgeClass = match (true) {
                    $count <= 1 => 'left-1/2 -translate-x-1/2',
                    $index === 0 || ($count > 4 && $index === 1) => 'left-0',
                    $index === $count - 1 || ($count > 4 && $index === $count - 2) => 'right-0',
                    default => 'left-1/2 -translate-x-1/2',
                };
                $arrowClass = match (true) {
                    $count <= 1 => 'left-1/2 -translate-x-1/2',
                    $index === 0 || ($count > 4 && $index === 1) => 'left-3',
                    $index === $count - 1 || ($count > 4 && $index === $count - 2) => 'right-3',
                    default => 'left-1/2 -translate-x-1/2',
                };
            @endphp

            <button
                type="button"
                @mouseenter="active = {{ $index }}"
                @focus="active = {{ $index }}"
                @blur="if (active === {{ $index }}) active = null"
                @click="active = active === {{ $index }} ? null : {{ $index }}"
                aria-label="{{ $bar['label'] ?? '' }}: {{ $bar['display'] ?? '' }}"
                class="group relative z-10 flex h-full flex-1 cursor-pointer items-end justify-center focus:outline-none"
            >
                {{-- Tooltip flotante dinámico --}}
                <div
                    x-show="active === {{ $index }}"
                    x-cloak
                    x-transition:enter="transition ease-out duration-150"
                    x-transition:enter-start="opacity-0 translate-y-1 scale-95"
                    x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                    x-transition:leave="transition ease-in duration-100"
                    x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                    x-transition:leave-end="opacity-0 translate-y-1 scale-95"
                    style="bottom: {{ $tooltipBottom }};"
                    class="pointer-events-none absolute z-30 whitespace-nowrap rounded-xl bg-brand-night px-3 py-2 text-left text-white shadow-lg ring-1 ring-white/10 dark:bg-gray-800 {{ $edgeClass }}"
                >
                    <span class="block text-[11px] font-medium text-white/70">{{ $bar['label'] ?? '' }}</span>
                    <span class="block font-display text-sm font-bold leading-tight tabular-nums text-white">
                        {{ $bar['display'] ?? '' }}
                    </span>
                    <span
                        aria-hidden="true"
                        class="absolute -bottom-1 h-2 w-2 rotate-45 bg-brand-night dark:bg-gray-800 {{ $arrowClass }}"
                    ></span>
                </div>

                @if ($isMuted)
                    <span class="h-[3px] w-full rounded-t-[4px] bg-line transition-colors duration-200 group-hover:bg-ink-muted/50 group-focus-visible:bg-ink-muted/50 dark:bg-white/15"></span>
                @else
                    <span
                        style="height: {{ $percent }}%;"
                        @class([
                            'min-h-[6px] w-full rounded-t-[6px] transition-all duration-300 ease-out group-hover:-translate-y-0.5 group-hover:shadow-sm',
                            $barToneClasses['highlight'] => $isLast,
                            $barToneClasses['default'] => ! $isLast,
                        ])
                    ></span>
                @endif
            </button>
        @endforeach
    </div>

    @if ($count > 0)
        <div class="flex justify-between text-xs font-medium text-ink-muted dark:text-gray-400">
            <span>{{ $bars[0]['label'] ?? '' }}</span>
            @if ($count >= 5)
                <span>{{ $bars[(int) floor(($count - 1) / 2)]['label'] ?? '' }}</span>
            @endif
            @if ($count > 1)
                <span>{{ $bars[$count - 1]['label'] ?? '' }}</span>
            @endif
        </div>
    @endif
</div>
