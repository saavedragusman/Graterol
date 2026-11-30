{{-- Kardex del lote (d-inventario.html): una fila por movimiento, más nuevo primero. Solo lectura (C10). Tokens de docs/design.md §2. --}}
@props(['kardex' => null])

<section
    aria-label="{{ $kardex === null ? 'Kardex del lote' : 'Kardex del lote '.$kardex['code'] }}"
    class="flex flex-col gap-3.5 rounded-[1.375rem] bg-surface p-5 tabular-nums dark:bg-gray-900 dark:ring-1 dark:ring-white/10"
>
    @if ($kardex === null)
        <p class="text-sm text-ink-muted dark:text-gray-400">Selecciona un lote para ver su kardex.</p>
    @else
        <div class="flex flex-col gap-0.5">
            <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Kardex · {{ $kardex['code'] }}</span>
            <h2 class="font-display text-[1.375rem] font-bold text-ink dark:text-white">{{ $kardex['product'] }}</h2>
            <span class="text-sm text-ink-muted dark:text-gray-400">{{ $kardex['subtitle'] }}</span>
        </div>

        <ul class="flex flex-col">
            @foreach ($kardex['rows'] as $row)
                <li class="flex min-h-14 items-center gap-3 border-b border-line-soft py-2.5 last:border-b-0 dark:border-white/10">
                    <span @class([
                        'flex size-10 shrink-0 items-center justify-center rounded-xl',
                        'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' => $row['tone'] === 'success',
                        'bg-info-soft text-info dark:bg-blue-950/60 dark:text-blue-300' => $row['tone'] === 'info',
                        'bg-warning-soft text-warning dark:bg-amber-950/60 dark:text-amber-300' => $row['tone'] === 'warning',
                        'bg-accent-soft text-on-accent-soft dark:bg-amber-900/50 dark:text-amber-200' => $row['tone'] === 'accent',
                        'bg-canvas text-ink dark:bg-white/10 dark:text-gray-200' => ! in_array($row['tone'], ['success', 'info', 'warning', 'accent'], true),
                    ])>
                        <x-filament::icon :icon="$row['icon']" class="size-5" />
                    </span>

                    <span class="flex min-w-0 flex-1 flex-col">
                        <strong class="text-[15px] font-bold text-ink dark:text-white">{{ $row['label'] }}</strong>
                        <span class="text-[13px] text-ink-muted dark:text-gray-400">
                            {{ $row['occurred_at'] }}@if ($row['reference']) · {{ $row['reference'] }}@endif
                        </span>
                        @if ($row['reason'] !== null || $row['responsible'] !== null)
                            <span class="text-[13px] text-ink-muted dark:text-gray-400">
                                @if ($row['reason'] !== null){{ $row['reason'] }}@endif
                                @if ($row['reason'] !== null && $row['responsible'] !== null) · @endif
                                @if ($row['responsible'] !== null)Responsable: {{ $row['responsible'] }}@endif
                            </span>
                        @endif
                    </span>

                    <span class="flex flex-col items-end">
                        <strong @class([
                            'text-[15px] font-bold',
                            'text-success dark:text-emerald-400' => $row['tone'] === 'success',
                            'text-warning dark:text-amber-300' => $row['tone'] === 'warning',
                            'text-ink dark:text-white' => $row['tone'] !== 'success' && $row['tone'] !== 'warning',
                        ])>{{ $row['quantity'] }}</strong>
                        <span class="text-[13px] text-ink-muted dark:text-gray-400">Saldo {{ $row['running_balance'] }}</span>
                    </span>
                </li>
            @endforeach
        </ul>

        <div class="flex items-center justify-between rounded-2xl bg-canvas p-3.5 dark:bg-white/5">
            <span class="text-sm font-semibold text-ink dark:text-gray-200">Saldo</span>
            <strong class="font-display text-2xl text-ink dark:text-white">{{ \App\Support\Formatting\EsVeNumberFormatter::format($kardex['balance'], 3) }} kg</strong>
        </div>

        <span class="text-[0.8125rem] leading-snug text-ink-muted dark:text-gray-400">Los movimientos no se editan ni se borran: un error se corrige con un movimiento inverso.</span>
    @endif
</section>
