{{-- KpiCard de la oficina (docs/design.md §2.5 y §3): rótulo 14/600 muted, valor display; solo tokens. --}}
@props(['label', 'lines' => [], 'tone' => 'default'])

<div @class([
    'flex flex-col gap-0.5 rounded-[1.25rem] p-[1.125rem] tabular-nums',
    'bg-surface' => $tone !== 'warning',
    'bg-warning-soft' => $tone === 'warning',
])>
    <span @class([
        'text-sm',
        'font-semibold text-ink-muted' => $tone !== 'warning',
        'font-bold text-warning' => $tone === 'warning',
    ])>{{ $label }}</span>

    @foreach ($lines as $line)
        <strong @class([
            'font-display font-bold leading-tight',
            'text-3xl' => $loop->first,
            'text-xl' => ! $loop->first,
            'text-ink' => $tone !== 'warning',
            'text-warning' => $tone === 'warning',
        ])>{{ $line }}</strong>
    @endforeach
</div>
