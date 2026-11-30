{{-- KpiCard de la oficina (docs/design.md §2.5 y §3): rótulo 14/600 muted, valor display; solo tokens. --}}
@props(['label', 'lines' => [], 'tone' => 'default'])

<div @class([
    'flex flex-col gap-0.5 rounded-[1.25rem] p-[1.125rem] tabular-nums',
    'bg-surface dark:bg-gray-900 dark:ring-1 dark:ring-white/10' => $tone !== 'warning',
    'bg-warning-soft dark:bg-amber-950/50 dark:ring-1 dark:ring-amber-500/30' => $tone === 'warning',
])>
    <span @class([
        'text-sm',
        'font-semibold text-ink-muted dark:text-gray-400' => $tone !== 'warning',
        'font-bold text-warning dark:text-amber-200' => $tone === 'warning',
    ])>{{ $label }}</span>

    @foreach ($lines as $line)
        <strong @class([
            'font-display font-bold leading-tight',
            'text-3xl' => $loop->first,
            'text-xl' => ! $loop->first,
            'text-ink dark:text-white' => $tone !== 'warning',
            'text-warning dark:text-amber-200' => $tone === 'warning',
        ])>{{ $line }}</strong>
    @endforeach
</div>
