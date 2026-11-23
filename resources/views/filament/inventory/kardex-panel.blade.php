{{-- Kardex del lote (d-inventario.html): una fila por movimiento, más nuevo primero. Solo lectura (C10). Tokens de docs/design.md §2. --}}
@props(['kardex' => null])

<section aria-label="Kardex del lote" class="flex flex-col gap-3.5 rounded-[1.375rem] bg-surface p-5 tabular-nums">
    @if ($kardex === null)
        <p class="text-sm text-ink-muted">Selecciona un lote para ver su kardex.</p>
    @else
        <div class="flex flex-col gap-0.5">
            <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted">Kardex · {{ $kardex['code'] }}</span>
            <h2 class="font-display text-[1.375rem] font-bold text-ink">{{ $kardex['product'] }}</h2>
            <span class="text-sm text-ink-muted">{{ $kardex['subtitle'] }}</span>
        </div>

        <ul class="flex flex-col">
            @foreach ($kardex['rows'] as $row)
                <li class="flex items-center gap-3 border-b border-line-soft py-2.5 last:border-b-0">
                    <span @class([
                        'flex size-10 shrink-0 items-center justify-center rounded-xl',
                        'bg-success-soft text-success' => $row['tone'] === 'success',
                        'bg-info-soft text-info' => $row['tone'] === 'info',
                        'bg-warning-soft text-warning' => $row['tone'] === 'warning',
                        'bg-accent-soft text-on-accent-soft' => $row['tone'] === 'accent',
                        'bg-canvas text-ink' => ! in_array($row['tone'], ['success', 'info', 'warning', 'accent'], true),
                    ])>
                        <x-filament::icon :icon="$row['icon']" class="size-5" />
                    </span>

                    <span class="flex min-w-0 flex-1 flex-col">
                        <strong class="text-sm text-ink">{{ $row['label'] }}</strong>
                        <span class="text-xs text-ink-muted">
                            {{ $row['occurred_at'] }}@if ($row['reference']) · {{ $row['reference'] }}@endif
                        </span>
                        @if ($row['reason'] !== null || $row['responsible'] !== null)
                            <span class="text-xs text-ink-muted">
                                @if ($row['reason'] !== null){{ $row['reason'] }}@endif
                                @if ($row['reason'] !== null && $row['responsible'] !== null) · @endif
                                @if ($row['responsible'] !== null)Responsable: {{ $row['responsible'] }}@endif
                            </span>
                        @endif
                    </span>

                    <span class="flex flex-col items-end">
                        <strong @class([
                            'text-sm',
                            'text-success' => $row['tone'] === 'success',
                            'text-warning' => $row['tone'] === 'warning',
                            'text-ink' => $row['tone'] !== 'success' && $row['tone'] !== 'warning',
                        ])>{{ $row['quantity'] }}</strong>
                        <span class="text-xs text-ink-muted">Saldo {{ $row['running_balance'] }}</span>
                    </span>
                </li>
            @endforeach
        </ul>

        <div class="flex items-center justify-between rounded-2xl bg-canvas p-3.5">
            <span class="text-sm font-semibold text-ink">Saldo</span>
            <strong class="font-display text-2xl text-ink">{{ \App\Support\Formatting\EsVeNumberFormatter::format($kardex['balance'], 3) }} kg</strong>
        </div>

        <span class="text-[0.8125rem] leading-snug text-ink-muted">Los movimientos no se editan ni se borran: un error se corrige con un movimiento inverso.</span>
    @endif
</section>
