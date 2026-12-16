{{-- KpiCard de reportes (docs/design.md §3): rótulo pequeño y valores display; solo tokens del tema.
     Variantes: «default» tarjeta neutra, «hero» sobre brand para el KPI principal, «warning» para avisos. --}}
@props(['label', 'lines' => [], 'tone' => 'default'])

<div @class([
    'flex flex-col gap-0.5 rounded-[1.25rem] p-[1.125rem] tabular-nums',
    'bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10' => $tone === 'default',
    'bg-brand text-white' => $tone === 'hero',
    'bg-warning-soft ring-1 ring-warning/20 dark:bg-amber-950/50 dark:ring-amber-500/30' => $tone === 'warning',
])>
    <span @class([
        'text-sm',
        'font-semibold text-ink-muted dark:text-gray-400' => $tone === 'default',
        'font-semibold text-white/80' => $tone === 'hero',
        'font-bold text-warning dark:text-amber-200' => $tone === 'warning',
    ])>{{ $label }}</span>

    @foreach ($lines as $line)
        <strong @class([
            'font-display font-bold leading-tight',
            'text-3xl' => $loop->first,
            'text-xl' => ! $loop->first,
            'text-ink dark:text-white' => $tone === 'default',
            'text-white' => $tone === 'hero',
            'text-warning dark:text-amber-200' => $tone === 'warning',
        ])>{{ $line }}</strong>
    @endforeach
</div>
