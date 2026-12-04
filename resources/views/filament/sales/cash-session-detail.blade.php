{{--
    Detalle de sesión de caja en oficina (/admin/cash-sessions/{id}), BR-21 y C12.
    Muestra esperado (fondo + pagos − vueltos), contado y diferencia por método de pago.
    Solo tokens de docs/design.md §2 y soporte dark:.
--}}
@php
    $detail = \App\Filament\Resources\CashSessionResource::detailViewData($getRecord());
    $statusToneClass = $detail['isClosed']
        ? 'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300'
        : 'bg-accent-soft text-on-accent-soft dark:bg-amber-950/60 dark:text-amber-200';
@endphp

<div class="flex flex-col gap-5">
    {{-- 1. Tarjetas resumen de la sesión --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="flex flex-col justify-between gap-2 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-start justify-between gap-2">
                <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Sesión</span>
                <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-bold leading-tight {{ $statusToneClass }}">
                    {{ $detail['statusLabel'] }}
                </span>
            </div>
            <strong class="font-display text-2xl font-bold leading-tight text-ink tabular-nums dark:text-white">
                #{{ $detail['id'] }}
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                Cajero: {{ $detail['cashierName'] }}
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Apertura</span>
            <strong class="font-display text-lg font-bold leading-snug text-ink dark:text-white">
                {{ $detail['openedAt'] }}
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                @if ($detail['closedAt'])
                    Cierre: {{ $detail['closedAt'] }}
                @else
                    Turno en curso
                @endif
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Ventas del turno</span>
            <strong class="font-display text-3xl font-bold leading-tight text-ink dark:text-white">
                {{ $detail['confirmedSalesCount'] }}
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                @if ($detail['voidedSalesCount'] > 0)
                    {{ $detail['voidedSalesCount'] }} anulada(s)
                @else
                    Sin anulaciones
                @endif
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Resultado del cuadre</span>
            @if (! $detail['isClosed'])
                <strong class="font-display text-xl font-bold text-ink-muted dark:text-gray-400">
                    Pendiente de cierre
                </strong>
                <span class="text-xs text-ink-muted dark:text-gray-400">
                    Usa «Cerrar caja» para registrar el conteo físico.
                </span>
            @elseif ($detail['hasDifference'])
                <strong class="font-display text-xl font-bold text-warning dark:text-amber-300">
                    Con diferencias
                </strong>
                <span class="text-xs text-ink-muted dark:text-gray-400">
                    Cerrada por {{ $detail['closedByName'] ?? '—' }}
                </span>
            @else
                <strong class="font-display text-xl font-bold text-success dark:text-emerald-300">
                    Cuadrada
                </strong>
                <span class="text-xs text-ink-muted dark:text-gray-400">
                    Cerrada por {{ $detail['closedByName'] ?? '—' }}
                </span>
            @endif
        </div>
    </div>

    @if ($detail['notes'])
        <div role="status" class="flex items-start gap-2.5 rounded-[14px] bg-info-soft px-4 py-3 text-sm text-info dark:bg-blue-950/40 dark:text-blue-200">
            <x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 h-5 w-5 shrink-0" />
            <div>
                <span class="block text-xs font-bold uppercase tracking-wider">Observaciones</span>
                <p class="mt-0.5">{{ $detail['notes'] }}</p>
            </div>
        </div>
    @endif

    {{-- 2. Tabla de cuadre por método de pago (BR-21) --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-xl font-bold text-ink dark:text-white">
                Cuadre por método de pago
            </h2>
            <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">
                Esperado = fondo + pagos − vueltos
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead>
                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                        <th class="px-5 py-3">Método</th>
                        <th class="px-4 py-3 text-end">Fondo inicial</th>
                        <th class="px-4 py-3 text-end">Pagos recibidos</th>
                        <th class="px-4 py-3 text-end">Vueltos entregados</th>
                        <th class="px-4 py-3 text-end">Esperado</th>
                        <th class="px-4 py-3 text-end">Contado</th>
                        <th class="px-5 py-3 text-end">Diferencia</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                    @foreach ($detail['rows'] as $row)
                        <tr @class([
                            'bg-warning-soft dark:bg-amber-950/35' => in_array($row['differenceStatus'], ['short', 'over'], true),
                        ])>
                            <td class="px-5 py-3">
                                <span class="font-bold text-ink dark:text-white">{{ $row['methodName'] }}</span>
                                <span class="ms-1.5 inline-flex items-center rounded-full bg-canvas px-2 py-0.5 text-[11px] font-bold text-ink-muted dark:bg-white/10 dark:text-gray-300">
                                    {{ $row['currency'] }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">{{ $row['openingFormatted'] }}</td>
                            <td class="px-4 py-3 text-end text-ink dark:text-white">{{ $row['paymentsInFormatted'] }}</td>
                            <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">{{ $row['changeOutFormatted'] }}</td>
                            <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">{{ $row['expectedFormatted'] }}</td>
                            <td class="px-4 py-3 text-end">
                                @if ($row['countedFormatted'] !== null)
                                    <span class="font-bold text-ink dark:text-white">{{ $row['countedFormatted'] }}</span>
                                @else
                                    <span class="text-ink-muted dark:text-gray-400">Pendiente</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-end">
                                @if ($row['differenceStatus'] === 'pending')
                                    <span class="text-ink-muted dark:text-gray-400">—</span>
                                @elseif ($row['differenceStatus'] === 'exact')
                                    <span class="inline-flex items-center rounded-full bg-success-soft px-2.5 py-0.5 text-xs font-bold text-success dark:bg-emerald-950/60 dark:text-emerald-300">
                                        {{ $row['differenceFormatted'] }}
                                    </span>
                                @elseif ($row['differenceStatus'] === 'short')
                                    <span class="inline-flex items-center rounded-full bg-brand-soft px-2.5 py-0.5 text-xs font-bold text-brand dark:bg-red-950/60 dark:text-red-300">
                                        {{ $row['differenceFormatted'] }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-warning-soft px-2.5 py-0.5 text-xs font-bold text-warning dark:bg-amber-950/70 dark:text-amber-200">
                                        +{{ $row['differenceFormatted'] }}
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>
