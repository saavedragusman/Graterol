{{-- Gráfico de barras de los reportes (DEC-07: SVG en Blade, cero dependencias).
     Las barras llegan con el porcentaje ya calculado en el servidor (C9, sin float en la vista):
     'percent' es 0..100 y 'display' es el texto para el tooltip accesible. --}}
@props(['bars' => [], 'ariaLabel' => '', 'tone' => 'brand', 'height' => 'h-28'])

@php
    $count = count($bars);
    $slot = $count > 0 ? bcdiv('100', (string) $count, 6) : '100';
    $barWidth = bcmul($slot, '0.72', 6);
    $inset = bcmul($slot, '0.14', 6);
@endphp

<div class="flex flex-col gap-1">
    <svg
        viewBox="0 0 100 100"
        preserveAspectRatio="none"
        role="img"
        aria-label="{{ $ariaLabel }}"
        @class([
            'w-full',
            $height,
            'text-brand dark:text-red-300' => $tone === 'brand',
            'text-chart-neutral dark:text-gray-400' => $tone === 'neutral',
            'text-success dark:text-emerald-300' => $tone === 'success',
            'text-warning dark:text-amber-300' => $tone === 'warning',
        ])
    >
        @foreach ($bars as $index => $bar)
            @php
                $x = bcadd(bcmul($slot, (string) $index, 6), $inset, 6);
                $percent = max(0, min(100, (int) ($bar['percent'] ?? 0)));
            @endphp
            <rect
                x="{{ $x }}"
                y="{{ 100 - $percent }}"
                width="{{ $barWidth }}"
                height="{{ $percent }}"
                fill="currentColor"
                opacity="{{ ($bar['muted'] ?? false) ? '0.35' : '1' }}"
            >
                <title>{{ $bar['label'] ?? '' }}: {{ $bar['display'] ?? '' }}</title>
            </rect>
        @endforeach
    </svg>

    @if ($count > 0)
        <div class="flex justify-between text-[10px] font-semibold text-ink-muted dark:text-gray-400">
            <span>{{ $bars[0]['label'] ?? '' }}</span>
            @if ($count > 1)
                <span>{{ $bars[$count - 1]['label'] ?? '' }}</span>
            @endif
        </div>
    @endif
</div>
