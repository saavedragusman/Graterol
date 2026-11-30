{{--
    Detalle de orden de despiece en oficina (/admin/butchery-orders/{id}).
    Adapta docs/design/screens/m-despiece.html a escritorio en modo solo lectura:
    tarjetas resumen, barra apilada de avance, tabla de cortes con desviación y costo
    asignado (USD + Bs) y aviso informativo cuando la orden sigue abierta.
    Solo tokens de docs/design.md §2 y soporte dark:.
--}}
@php
    $detail = \App\Filament\Resources\ButcheryOrderResource::detailViewData($getRecord());
    $statusToneClass = match ($detail['status']) {
        'open' => 'bg-accent-soft text-on-accent-soft dark:bg-amber-950/60 dark:text-amber-200',
        'closed' => 'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300',
        'voided' => 'bg-brand-soft text-brand dark:bg-red-950/60 dark:text-red-300',
        default => 'bg-canvas text-ink-muted dark:bg-white/10 dark:text-gray-300',
    };
@endphp

<div class="flex flex-col gap-5">
    {{-- 1. Resumen de la orden (tarjetas KPI de escritorio) --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="flex flex-col justify-between gap-2 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-start justify-between gap-2">
                <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Orden</span>
                <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-bold leading-tight {{ $statusToneClass }}">
                    {{ $detail['statusLabel'] }}
                </span>
            </div>
            <strong class="font-display text-2xl font-bold leading-tight text-ink tabular-nums dark:text-white">
                {{ $detail['code'] }}
            </strong>
            <p class="text-xs text-ink-muted dark:text-gray-400">
                Lote {{ $detail['batchCode'] }}@if ($detail['rawProductName']) · {{ $detail['rawProductName'] }}@endif · {{ $detail['butcherName'] }}
            </p>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Entrada</span>
            <strong class="font-display text-3xl font-bold leading-tight text-ink dark:text-white">
                {{ $detail['inputWeightKg'] }} kg
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                Merma esperada {{ $detail['expectedShrinkagePercent'] }} %
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Costo del lote</span>
            <strong class="font-display text-3xl font-bold leading-tight text-brand-strong dark:text-white">
                {{ $detail['inputCostMain'] }}
            </strong>
            @if ($detail['inputCostSecondary'] !== null)
                <span class="text-xs text-ink-muted dark:text-gray-400">
                    {{ $detail['inputCostSecondary'] }}@if ($detail['inputCostRate'] !== null) · tasa {{ $detail['inputCostRate'] }}@endif
                </span>
            @endif
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Merma real</span>
            <strong @class([
                'font-display text-3xl font-bold leading-tight',
                'text-ink dark:text-white' => $detail['actualShrinkageKg'] !== null,
                'text-ink-muted dark:text-gray-400' => $detail['actualShrinkageKg'] === null,
            ])>
                {{ $detail['actualShrinkageKg'] !== null ? $detail['actualShrinkageKg'].' kg' : 'Pendiente' }}
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                Umbral de desviación {{ $detail['thresholdPercent'] }} pts
            </span>
        </div>
    </div>

    @if ($detail['status'] === 'voided' && $detail['voidReason'] !== null)
        <div
            role="alert"
            class="flex items-start gap-2.5 rounded-[14px] bg-brand-soft px-4 py-3 text-sm font-semibold text-brand dark:bg-red-950/40 dark:text-red-300"
        >
            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 h-5 w-5 shrink-0" />
            <div>
                <span class="block text-xs font-bold uppercase tracking-wider">Motivo de anulación</span>
                <p class="mt-0.5 font-normal">{{ $detail['voidReason'] }}</p>
            </div>
        </div>
    @endif

    {{-- 2. Avance de pesaje (m-despiece.html: Registrado X de Y kg + barra apilada) --}}
    <section class="flex flex-col gap-3 rounded-[1.375rem] bg-surface p-5 ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="flex flex-wrap items-baseline justify-between gap-2 tabular-nums">
            <div class="flex flex-wrap items-baseline gap-2">
                <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Registrado</span>
                <strong class="font-display text-3xl font-extrabold leading-none text-ink dark:text-white">
                    {{ $detail['registeredKg'] }}
                </strong>
                <span class="text-sm text-ink-muted dark:text-gray-400">de {{ $detail['inputWeightKg'] }} kg</span>
            </div>
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">
                {{ $detail['weighedCount'] }} de {{ $detail['totalCount'] }} cortes pesados
            </span>
        </div>

        <div
            role="img"
            aria-label="{{ $detail['progressLabel'] }}"
            class="flex h-3 w-full gap-0.5 overflow-hidden rounded-full bg-canvas dark:bg-white/10"
        >
            @if ($detail['registeredBarPercent'] > 0)
                <div
                    class="h-full rounded-full bg-brand transition-[width] duration-200"
                    style="width: {{ $detail['registeredBarPercent'] }}%"
                ></div>
            @endif
            @if ($detail['shrinkageBarPercent'] > 0)
                <div
                    class="h-full rounded-full bg-chart-neutral transition-[width] duration-200"
                    style="width: {{ $detail['shrinkageBarPercent'] }}%"
                ></div>
            @endif
        </div>
    </section>

    {{-- 3. Tabla de cortes · real frente a plantilla (una fila por corte, con fila warning-soft fuera de umbral) --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-xl font-bold text-ink dark:text-white">
                Cortes · real frente a plantilla
            </h2>
            <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">
                Umbral ±{{ $detail['thresholdPercent'] }} pts
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead>
                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                        <th class="px-5 py-3">Corte</th>
                        <th class="px-4 py-3 text-end">Esperado</th>
                        <th class="px-4 py-3 text-end">Real (kg)</th>
                        <th class="px-4 py-3 text-end">Desviación (pts)</th>
                        <th class="px-5 py-3 text-end">Costo asignado</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                    @foreach ($detail['lines'] as $line)
                        <tr @class([
                            'bg-warning-soft dark:bg-amber-950/35' => $line['aboveThreshold'],
                        ])>
                            <td class="px-5 py-3">
                                <span class="font-bold text-ink dark:text-white">{{ $line['cutName'] }}</span>
                            </td>
                            <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">
                                <span>{{ $line['expectedWeight'] }} kg</span>
                                <span class="ms-1 text-xs">· {{ $line['expectedYield'] }} %</span>
                            </td>
                            <td class="px-4 py-3 text-end">
                                @if ($line['actualWeight'] !== null)
                                    <span class="font-bold text-ink dark:text-white">{{ $line['actualWeight'] }}</span>
                                @else
                                    <span class="text-ink-muted dark:text-gray-400">Pendiente</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-end">
                                @if ($line['deviationFormatted'] !== null)
                                    <span @class([
                                        'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold leading-tight',
                                        'bg-warning-soft text-warning ring-1 ring-warning/25 dark:bg-amber-950/70 dark:text-amber-200 dark:ring-amber-400/30' => $line['aboveThreshold'],
                                        'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' => ! $line['aboveThreshold'],
                                    ])>
                                        @if ($line['aboveThreshold'])
                                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3.5 w-3.5 shrink-0" />
                                            <span class="sr-only">Fuera de umbral: </span>
                                        @endif
                                        {{ $line['deviationFormatted'] }} pts
                                    </span>
                                @else
                                    <span class="text-ink-muted dark:text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-end">
                                @if ($line['allocatedCostMain'] !== null)
                                    <div class="flex flex-col items-end">
                                        <span class="font-bold text-ink dark:text-white">{{ $line['allocatedCostMain'] }}</span>
                                        @if ($line['allocatedCostSecondary'] !== null)
                                            <span class="text-xs text-ink-muted dark:text-gray-400">{{ $line['allocatedCostSecondary'] }}</span>
                                        @endif
                                    </div>
                                @else
                                    <span class="text-ink-muted dark:text-gray-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- 4. Aviso informativo de reparto de costo cuando la orden sigue abierta (m-despiece.html) --}}
    @if ($detail['status'] === 'open')
        <div
            role="status"
            class="flex items-start gap-2.5 rounded-[14px] bg-info-soft px-4 py-3 text-sm font-semibold text-info dark:bg-blue-950/40 dark:text-blue-200"
        >
            <x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 h-5 w-5 shrink-0" />
            <p>
                Al cerrar, el costo de {{ $detail['inputCostMain'] }} se reparte por valor de mercado de cada corte. La merma no lleva costo.
            </p>
        </div>
    @endif
</div>
