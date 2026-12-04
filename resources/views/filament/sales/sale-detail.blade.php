{{--
    Detalle de venta en oficina (/admin/sales/{id}), modo solo lectura (C12).
    Muestra desglose fiscal Exento/BI/IVA/IGTF (BR-24, BR-20), pagos mixtos y vuelto (BR-19),
    factura manual del talonario (BR-25), alertas de sincronización offline (BR-26) y devoluciones (DEC-09).
    Solo tokens de docs/design.md §2 y soporte dark:.
--}}
@php
    $detail = \App\Filament\Resources\SaleResource::detailViewData($getRecord());
    $statusToneClass = $detail['statusValue'] === 'confirmed'
        ? 'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300'
        : 'bg-brand-soft text-brand dark:bg-red-950/60 dark:text-red-300';
@endphp

<div class="flex flex-col gap-5">
    {{-- 1. Tarjetas KPI de resumen --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="flex flex-col justify-between gap-2 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-start justify-between gap-2">
                <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Venta</span>
                <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-bold leading-tight {{ $statusToneClass }}">
                    {{ $detail['statusLabel'] }}
                </span>
            </div>
            <strong class="font-display text-2xl font-bold leading-tight text-ink tabular-nums dark:text-white">
                {{ $detail['code'] }}
            </strong>
            <p class="text-xs text-ink-muted dark:text-gray-400">
                {{ $detail['soldAt'] }} · Cajero: {{ $detail['cashierName'] }} · Lista {{ $detail['priceListLabel'] }} · {{ $detail['paymentConditionLabel'] }}
            </p>
            <div class="flex flex-wrap gap-1.5">
                @if ($detail['createdOffline'])
                    <span class="inline-flex items-center rounded-full bg-info-soft px-2 py-0.5 text-xs font-bold text-info dark:bg-blue-950/60 dark:text-blue-200">
                        Sin conexión
                    </span>
                @endif
                @if ($detail['hasSyncDiscrepancy'])
                    <span class="inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning dark:bg-amber-950/70 dark:text-amber-200">
                        Diferencia registrada
                    </span>
                @endif
                @if ($detail['needsInventoryAdjustment'])
                    <span class="inline-flex items-center rounded-full bg-brand-soft px-2 py-0.5 text-xs font-bold text-brand dark:bg-red-950/60 dark:text-red-300">
                        Ajuste de inventario pendiente
                    </span>
                @endif
            </div>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] tabular-nums ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Total cobrado</span>
            <strong class="font-display text-3xl font-bold leading-tight text-brand-strong dark:text-white">
                {{ $detail['totalVes'] }}
            </strong>
            <span class="text-xs text-ink-muted dark:text-gray-400">
                {{ $detail['totalUsd'] }} · tasa {{ $detail['exchangeRate'] }}
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Cliente</span>
            <strong class="font-display text-lg font-bold leading-snug text-ink dark:text-white">
                {{ $detail['customerName'] }}
            </strong>
            <span class="text-xs text-ink-muted tabular-nums dark:text-gray-400">
                @if ($detail['customerDocument'])
                    {{ $detail['customerDocument'] }}@if ($detail['customerTypeLabel']) · {{ $detail['customerTypeLabel'] }}@endif
                @else
                    Sin documento registrado
                @endif
            </span>
        </div>

        <div class="flex flex-col justify-between gap-1 rounded-[1.25rem] bg-surface p-[1.125rem] ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-start justify-between gap-2">
                <span class="text-sm font-semibold text-ink-muted dark:text-gray-400">Factura manual</span>
                @if ($detail['fiscal'])
                    <span @class([
                        'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-bold leading-tight',
                        'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' => $detail['fiscal']['statusValue'] === 'registered',
                        'bg-brand-soft text-brand dark:bg-red-950/60 dark:text-red-300' => $detail['fiscal']['statusValue'] !== 'registered',
                    ])>
                        {{ $detail['fiscal']['statusLabel'] }}
                    </span>
                @endif
            </div>
            @if ($detail['fiscal'])
                <strong class="font-display text-xl font-bold leading-tight text-ink tabular-nums dark:text-white">
                    N.º {{ $detail['fiscal']['invoiceNumber'] }}
                </strong>
                <span class="text-xs text-ink-muted tabular-nums dark:text-gray-400">
                    Control: {{ $detail['fiscal']['controlNumber'] }}
                </span>
                @if ($detail['fiscal']['isDuplicate'])
                    <span class="mt-1 inline-flex w-fit items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning dark:bg-amber-950/70 dark:text-amber-200">
                        Número repetido
                    </span>
                @endif
                @if ($detail['fiscal']['isContingency'])
                    <span class="mt-1 inline-flex w-fit items-center rounded-full bg-info-soft px-2 py-0.5 text-xs font-bold text-info dark:bg-blue-950/60 dark:text-blue-200">
                        Formato de contingencia
                    </span>
                @endif
            @else
                <strong class="font-display text-lg font-semibold text-ink-muted dark:text-gray-400">
                    Sin factura
                </strong>
                <span class="text-xs text-ink-muted dark:text-gray-400">
                    Puede adjuntarse con «Registrar factura manual».
                </span>
            @endif
        </div>
    </div>

    {{-- 2. Avisos semánticos: anulación, discrepancia offline, ajuste de inventario --}}
    @if ($detail['statusValue'] === 'voided' && $detail['voidReason'])
        <div role="alert" class="flex items-start gap-2.5 rounded-[14px] bg-brand-soft px-4 py-3 text-sm font-semibold text-brand dark:bg-red-950/40 dark:text-red-300">
            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 h-5 w-5 shrink-0" />
            <div>
                <span class="block text-xs font-bold uppercase tracking-wider">
                    Venta anulada @if ($detail['voidedAt']) el {{ $detail['voidedAt'] }} @endif @if ($detail['voidedBy']) por {{ $detail['voidedBy'] }} @endif
                </span>
                <p class="mt-0.5 font-normal">{{ $detail['voidReason'] }}</p>
            </div>
        </div>
    @endif

    @if ($detail['hasSyncDiscrepancy'])
        <div role="alert" class="flex flex-col gap-2 rounded-[14px] bg-warning-soft px-4 py-3 text-sm text-warning dark:bg-amber-950/40 dark:text-amber-200">
            <div class="flex items-center gap-2 font-bold">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5 shrink-0" />
                <span>Diferencia registrada al sincronizar</span>
            </div>
            @if ($detail['discrepancyRows'] !== [])
                <div class="grid grid-cols-1 gap-2 text-xs tabular-nums sm:grid-cols-3">
                    @foreach ($detail['discrepancyRows'] as $diff)
                        <div class="rounded-lg bg-surface/80 px-3 py-2 ring-1 ring-warning/25 dark:bg-gray-900/60">
                            <span class="block font-semibold">{{ $diff['label'] }}</span>
                            <span>Provisional: {{ $diff['offline'] }} · Servidor: <strong>{{ $diff['server'] }}</strong></span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($detail['needsInventoryAdjustment'])
        <div role="alert" class="flex items-start gap-2.5 rounded-[14px] bg-brand-soft px-4 py-3 text-sm font-semibold text-brand dark:bg-red-950/40 dark:text-red-300">
            <x-filament::icon icon="heroicon-o-archive-box-x-mark" class="mt-0.5 h-5 w-5 shrink-0" />
            <p>Ajuste de inventario pendiente: esta venta sin conexión se sincronizó cuando un producto no tenía stock suficiente o lote activo.</p>
        </div>
    @endif

    @if ($detail['isCredit'])
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-[14px] bg-warning-soft px-4 py-3 text-sm text-warning dark:bg-amber-950/40 dark:text-amber-200">
            <div class="flex flex-col gap-0.5 tabular-nums">
                <span class="font-bold">
                    Venta a crédito · Financiado: {{ $detail['creditAmountUsd'] }} · Saldo pendiente: {{ $detail['creditPendingUsd'] }}
                </span>
                <span class="text-xs">
                    @if ($detail['creditDueAt']) Vence el {{ $detail['creditDueAt'] }}. @endif
                    @if ($detail['creditOverrideBy'])
                        Límite excedido autorizado por {{ $detail['creditOverrideBy'] }}@if ($detail['creditOverrideReason']) ({{ $detail['creditOverrideReason'] }})@endif.
                    @endif
                </span>
            </div>
            @if ($detail['customerStatementUrl'] && \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Domain\Sales\Models\CustomerPayment::class))
                <a href="{{ $detail['customerStatementUrl'] }}" class="inline-flex min-h-9 items-center rounded-lg bg-surface px-3 py-1.5 text-xs font-bold text-ink ring-1 ring-line hover:bg-canvas dark:bg-gray-900 dark:text-white dark:ring-white/15">
                    Ver estado de cuenta
                </a>
            @endif
        </div>
    @endif

    {{-- 3. Líneas vendidas --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-xl font-bold text-ink dark:text-white">Artículos vendidos</h2>
            <span class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">
                Sesión de caja #{{ $detail['cashSessionId'] }}
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm tabular-nums">
                <thead>
                    <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                        <th class="px-5 py-3">Producto</th>
                        <th class="px-4 py-3">Impuesto</th>
                        <th class="px-4 py-3 text-end">Cantidad</th>
                        <th class="px-4 py-3 text-end">Precio unitario</th>
                        <th class="px-5 py-3 text-end">Subtotal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line-soft dark:divide-white/10">
                    @foreach ($detail['lines'] as $line)
                        <tr>
                            <td class="px-5 py-3">
                                <span class="font-bold text-ink dark:text-white">{{ $line['productName'] }}</span>
                                @if ($line['scaleBarcode'])
                                    <span class="block text-xs text-ink-muted dark:text-gray-400">EAN-13: {{ $line['scaleBarcode'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span @class([
                                    'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold leading-tight',
                                    'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' => $line['isTaxExempt'],
                                    'bg-info-soft text-info dark:bg-blue-950/60 dark:text-blue-200' => ! $line['isTaxExempt'],
                                ])>
                                    {{ $line['taxLabel'] }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-end font-semibold text-ink dark:text-white">
                                {{ $line['quantityFormatted'] }}
                            </td>
                            <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">
                                <div>{{ $line['unitPriceVes'] }}</div>
                                <div class="text-xs">{{ $line['unitPriceUsd'] }}</div>
                            </td>
                            <td class="px-5 py-3 text-end">
                                <div class="font-bold text-ink dark:text-white">{{ $line['subtotalVes'] }}</div>
                                <div class="text-xs text-ink-muted dark:text-gray-400">{{ $line['subtotalUsd'] }}</div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- 4. Desglose fiscal y pagos/vuelto en dos columnas --}}
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
        {{-- Desglose fiscal (BR-24, BR-20) --}}
        <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-line-soft px-5 py-4 dark:border-white/10">
                <h2 class="font-display text-lg font-bold text-ink dark:text-white">Desglose fiscal</h2>
            </div>
            <div class="divide-y divide-line-soft px-5 py-2 text-sm tabular-nums dark:divide-white/10">
                <div class="flex items-center justify-between py-2.5">
                    <span class="text-ink-muted dark:text-gray-400">Exento (E)</span>
                    <div class="text-end">
                        <span class="font-semibold text-ink dark:text-white">{{ $detail['exemptSubtotalVes'] }}</span>
                        <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">{{ $detail['exemptSubtotalUsd'] }}</span>
                    </div>
                </div>
                <div class="flex items-center justify-between py-2.5">
                    <span class="text-ink-muted dark:text-gray-400">Base imponible (BI)</span>
                    <div class="text-end">
                        <span class="font-semibold text-ink dark:text-white">{{ $detail['taxableSubtotalVes'] }}</span>
                        <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">{{ $detail['taxableSubtotalUsd'] }}</span>
                    </div>
                </div>
                @foreach ($detail['taxBreakdown'] as $bucket)
                    <div class="flex items-center justify-between py-2.5">
                        <span class="text-ink-muted dark:text-gray-400">IVA {{ $bucket['rateLabel'] }} (sobre {{ $bucket['baseVes'] }})</span>
                        <div class="text-end">
                            <span class="font-semibold text-ink dark:text-white">{{ $bucket['taxVes'] }}</span>
                            <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">{{ $bucket['taxUsd'] }}</span>
                        </div>
                    </div>
                @endforeach
                @if ($detail['taxBreakdown'] === [])
                    <div class="flex items-center justify-between py-2.5">
                        <span class="text-ink-muted dark:text-gray-400">IVA</span>
                        <div class="text-end">
                            <span class="font-semibold text-ink dark:text-white">{{ $detail['taxTotalVes'] }}</span>
                            <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">{{ $detail['taxTotalUsd'] }}</span>
                        </div>
                    </div>
                @endif
                @if ($detail['hasIgtf'])
                    <div class="flex items-center justify-between py-2.5">
                        <span class="text-ink-muted dark:text-gray-400">IGTF {{ $detail['igtfRateLabel'] }} (base {{ $detail['igtfBaseVes'] }})</span>
                        <div class="text-end">
                            <span class="font-semibold text-ink dark:text-white">{{ $detail['igtfAmountVes'] }}</span>
                            <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">{{ $detail['igtfAmountUsd'] }}</span>
                        </div>
                    </div>
                @endif
                <div class="flex items-center justify-between py-3">
                    <span class="font-display text-base font-bold text-ink dark:text-white">Total</span>
                    <div class="text-end">
                        <span class="font-display text-lg font-bold text-brand-strong dark:text-white">{{ $detail['totalVes'] }}</span>
                        <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $detail['totalUsd'] }} · tasa {{ $detail['exchangeRate'] }}</span>
                    </div>
                </div>
            </div>
        </section>

        {{-- Pagos y vuelto (BR-19) --}}
        <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-line-soft px-5 py-4 dark:border-white/10">
                <h2 class="font-display text-lg font-bold text-ink dark:text-white">Pagos recibidos y vuelto</h2>
            </div>
            <div class="divide-y divide-line-soft px-5 py-2 text-sm tabular-nums dark:divide-white/10">
                @foreach ($detail['payments'] as $payment)
                    <div class="flex items-center justify-between gap-2 py-2.5">
                        <div>
                            <span class="font-semibold text-ink dark:text-white">{{ $payment['methodName'] }}</span>
                            @if ($payment['appliesIgtf'])
                                <span class="ms-1 inline-flex items-center rounded-full bg-info-soft px-2 py-0.5 text-[11px] font-bold text-info dark:bg-blue-950/60 dark:text-blue-200">IGTF</span>
                            @endif
                            @if ($payment['reference'])
                                <span class="block text-xs text-ink-muted dark:text-gray-400">Ref. {{ $payment['reference'] }}</span>
                            @endif
                        </div>
                        <div class="text-end">
                            <span class="font-bold text-ink dark:text-white">{{ $payment['amountFormatted'] }}</span>
                            @if ($payment['currency'] !== 'VES')
                                <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $payment['equivalentVes'] }}</span>
                            @else
                                <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $payment['equivalentUsd'] }}</span>
                            @endif
                        </div>
                    </div>
                @endforeach

                <div class="flex items-center justify-between py-2.5">
                    <span class="text-ink-muted dark:text-gray-400">Total recibido</span>
                    <span class="font-bold text-ink dark:text-white">{{ $detail['paidTotalVes'] }}</span>
                </div>

                @if ($detail['hasChange'])
                    <div class="flex items-center justify-between py-3">
                        <div>
                            <span class="font-semibold text-ink dark:text-white">Vuelto entregado</span>
                            @if ($detail['changeMethodName'])
                                <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $detail['changeMethodName'] }}</span>
                            @endif
                        </div>
                        <div class="text-end">
                            <span class="font-display text-base font-bold text-success dark:text-emerald-300">{{ $detail['changeAmount'] }}</span>
                            <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $detail['changeEquivalentVes'] }} · {{ $detail['changeEquivalentUsd'] }}</span>
                        </div>
                    </div>
                @endif
            </div>
        </section>
    </div>

    {{-- 5. Devoluciones registradas (DEC-09 A) --}}
    @if ($detail['returns'] !== [])
        <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-line-soft px-5 py-4 dark:border-white/10">
                <h2 class="font-display text-lg font-bold text-ink dark:text-white">Devoluciones registradas</h2>
            </div>
            <div class="divide-y divide-line-soft px-5 py-2 text-sm tabular-nums dark:divide-white/10">
                @foreach ($detail['returns'] as $return)
                    <div class="py-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <div>
                                <span class="font-bold text-ink dark:text-white">{{ $return['returnedAt'] }}</span>
                                <span class="ms-2 text-xs text-ink-muted dark:text-gray-400">por {{ $return['userName'] }}</span>
                                <p class="mt-0.5 text-xs text-ink-muted dark:text-gray-400">Motivo: {{ $return['reason'] }}</p>
                            </div>
                            <div class="text-end">
                                <span class="font-bold text-brand dark:text-red-300">{{ $return['totalVes'] }}</span>
                                <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $return['totalUsd'] }}</span>
                            </div>
                        </div>
                        <ul class="mt-2 flex flex-col gap-1 text-xs">
                            @foreach ($return['lines'] as $rLine)
                                <li class="flex items-center justify-between rounded-lg bg-canvas px-3 py-1.5 dark:bg-white/5">
                                    <span>
                                        <strong class="text-ink dark:text-white">{{ $rLine['productName'] }}</strong>
                                        · {{ $rLine['quantityFormatted'] }}
                                        <span class="ms-1.5 inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-bold {{ $rLine['restock'] ? 'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' : 'bg-warning-soft text-warning dark:bg-amber-950/70 dark:text-amber-200' }}">
                                            {{ $rLine['restock'] ? 'Reingresado a lote' : 'Sin reingreso' }}
                                        </span>
                                    </span>
                                    <span class="font-semibold text-ink dark:text-white">{{ $rLine['amountVes'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>
