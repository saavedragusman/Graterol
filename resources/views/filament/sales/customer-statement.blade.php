{{-- Estado de cuenta del cliente (BR-35, docs/design.md §2 y §4). Solo tokens del tema. --}}
<x-filament-panels::page>
    @php
        $statement = $this->statement();
        $openSales = $statement['open_sales'];
        $payments = $statement['payments'];
        $entries = $statement['entries'];
    @endphp

    <section aria-label="Resumen de crédito" class="grid gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($this->getKpis() as $kpi)
            @include('filament.inventory.kpi-card', ['label' => $kpi['label'], 'lines' => $kpi['lines'], 'tone' => $kpi['tone']])
        @endforeach
    </section>

    @if (\App\Support\ValueObjects\Money::fromString($statement['overdue_usd'])->compareTo(\App\Support\ValueObjects\Money::zero()) > 0)
        <div role="status" class="rounded-2xl bg-warning-soft px-4 py-3 text-sm font-semibold text-warning dark:bg-amber-950/50 dark:text-amber-200 dark:ring-1 dark:ring-amber-500/30">
            Este cliente tiene saldo vencido por {{ \App\Support\ValueObjects\Money::display($statement['overdue_usd'], 'USD') }}. No se aplican intereses ni recargos por mora.
        </div>
    @endif

    {{-- Ventas a crédito con saldo pendiente --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-lg font-bold text-ink dark:text-white">Ventas pendientes</h2>
            <span class="text-xs font-semibold text-ink-muted dark:text-gray-400">
                {{ $openSales->count() === 1 ? '1 factura pendiente' : "{$openSales->count()} facturas pendientes" }}
            </span>
        </div>

        @if ($openSales->isEmpty())
            <p class="px-5 py-6 text-sm text-ink-muted dark:text-gray-400">
                No hay ventas a crédito con saldo pendiente.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Venta</th>
                            <th class="px-4 py-3">Fecha</th>
                            <th class="px-4 py-3">Vencimiento</th>
                            <th class="px-4 py-3 text-end">Financiado</th>
                            <th class="px-4 py-3 text-end">Abonado</th>
                            <th class="px-5 py-3 text-end">Pendiente</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        @foreach ($openSales as $sale)
                            <tr>
                                <td class="px-5 py-3 font-bold text-ink dark:text-white">
                                    <a href="{{ \App\Filament\Resources\SaleResource::getUrl('view', ['record' => $sale['sale_id']]) }}" class="text-brand hover:underline dark:text-red-300">
                                        {{ $sale['code'] }}
                                    </a>
                                </td>
                                <td class="px-4 py-3 text-ink-muted dark:text-gray-300">
                                    {{ $this->formatCaracas($sale['sold_at']) }}
                                </td>
                                <td class="px-4 py-3">
                                    @if ($sale['due_at'])
                                        <span class="block text-ink dark:text-white">{{ $sale['due_at']->format('d/m/Y') }}</span>
                                    @endif
                                    @if ($sale['is_overdue'])
                                        <span class="mt-0.5 inline-flex items-center rounded-full bg-warning-soft px-2 py-0.5 text-xs font-bold text-warning dark:bg-amber-950/60 dark:text-amber-200">
                                            Vencido hace {{ $sale['days_overdue'] }} {{ $sale['days_overdue'] === 1 ? 'día' : 'días' }}
                                        </span>
                                    @else
                                        <span class="mt-0.5 inline-flex items-center rounded-full bg-success-soft px-2 py-0.5 text-xs font-bold text-success dark:bg-emerald-950/60 dark:text-emerald-300">
                                            Al día
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">
                                    {{ \App\Support\ValueObjects\Money::display($sale['credit_amount_usd'], 'USD') }}
                                </td>
                                <td class="px-4 py-3 text-end text-ink-muted dark:text-gray-300">
                                    {{ \App\Support\ValueObjects\Money::display($sale['paid_usd'], 'USD') }}
                                </td>
                                <td class="px-5 py-3 text-end font-bold text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($sale['pending_usd'], 'USD') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Historial de abonos registrados --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-lg font-bold text-ink dark:text-white">Abonos registrados</h2>
        </div>

        @if ($payments->isEmpty())
            <p class="px-5 py-6 text-sm text-ink-muted dark:text-gray-400">
                Aún no se han registrado abonos para este cliente.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Código</th>
                            <th class="px-4 py-3">Fecha</th>
                            <th class="px-4 py-3">Método</th>
                            <th class="px-4 py-3 text-end">Cobrado</th>
                            <th class="px-4 py-3 text-end">Aplicado (USD)</th>
                            <th class="px-4 py-3">Estado</th>
                            <th class="px-5 py-3 text-end">Acción</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        @foreach ($payments as $payment)
                            @php
                                $isVoided = $payment->status === \App\Domain\Sales\Enums\CustomerPaymentStatus::Voided;
                            @endphp
                            <tr>
                                <td class="px-5 py-3 font-bold text-ink dark:text-white">
                                    {{ $payment->code }}
                                    @if ($payment->allocations->isNotEmpty())
                                        <span class="block text-xs font-normal text-ink-muted dark:text-gray-400">
                                            {{ $payment->allocations->map(fn ($a) => $a->sale?->code)->filter()->implode(', ') }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink-muted dark:text-gray-300">
                                    {{ $this->formatCaracas($payment->paid_at) }}
                                </td>
                                <td class="px-4 py-3">
                                    <span class="font-semibold text-ink dark:text-white">{{ $payment->paymentMethod?->name ?? '—' }}</span>
                                    @if ($payment->reference)
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">Ref. {{ $payment->reference }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-end">
                                    <span class="font-semibold text-ink dark:text-white">
                                        {{ \App\Support\ValueObjects\Money::display((string) $payment->amount, (string) $payment->currency) }}
                                    </span>
                                    <span class="block text-xs text-ink-muted dark:text-gray-400">
                                        Tasa {{ $this->formatRate((string) $payment->exchange_rate) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-end font-bold text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display((string) $payment->amount_usd, 'USD') }}
                                </td>
                                <td class="px-4 py-3">
                                    <span @class([
                                        'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold leading-tight',
                                        'bg-success-soft text-success dark:bg-emerald-950/60 dark:text-emerald-300' => ! $isVoided,
                                        'bg-brand-soft text-brand dark:bg-red-950/60 dark:text-red-300' => $isVoided,
                                    ])>
                                        {{ $payment->status->label() }}
                                    </span>
                                    @if ($isVoided && $payment->void_reason)
                                        <span class="mt-0.5 block text-xs text-ink-muted dark:text-gray-400">{{ $payment->void_reason }}</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-end">
                                    @if ($this->canVoidPayment($payment))
                                        <button
                                            type="button"
                                            wire:click="mountAction('voidPayment', { paymentId: {{ $payment->id }} })"
                                            class="inline-flex min-h-9 items-center rounded-lg px-3 py-1.5 text-xs font-bold text-brand ring-1 ring-brand/30 hover:bg-brand-soft dark:text-red-300 dark:ring-red-400/30 dark:hover:bg-red-950/40"
                                        >
                                            Anular abono
                                        </button>
                                    @else
                                        <span class="text-xs text-ink-muted dark:text-gray-400">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- Estado de cuenta cronológico --}}
    <section class="overflow-hidden rounded-[1.375rem] bg-surface ring-1 ring-line dark:bg-gray-900 dark:ring-white/10">
        <div class="border-b border-line-soft px-5 py-4 dark:border-white/10">
            <h2 class="font-display text-lg font-bold text-ink dark:text-white">Movimientos del estado de cuenta</h2>
        </div>

        @if ($entries === [])
            <p class="px-5 py-6 text-sm text-ink-muted dark:text-gray-400">
                Sin movimientos de crédito registrados.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-line-soft text-left text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:text-gray-400">
                            <th class="px-5 py-3">Fecha</th>
                            <th class="px-4 py-3">Referencia</th>
                            <th class="px-4 py-3">Concepto</th>
                            <th class="px-4 py-3 text-end">Cargo (+)</th>
                            <th class="px-4 py-3 text-end">Abono (−)</th>
                            <th class="px-5 py-3 text-end">Saldo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line-soft dark:divide-white/10">
                        @foreach ($entries as $entry)
                            <tr>
                                <td class="px-5 py-3 text-ink-muted dark:text-gray-300">
                                    {{ $this->formatCaracas($entry['occurred_at']) }}
                                </td>
                                <td class="px-4 py-3 font-semibold text-ink dark:text-white">
                                    {{ $entry['reference'] }}
                                </td>
                                <td class="px-4 py-3">
                                    <span class="text-ink dark:text-white">{{ $entry['description'] }}</span>
                                    @if ($entry['meta'])
                                        <span class="block text-xs text-ink-muted dark:text-gray-400">{{ $entry['meta'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-end text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::fromString($entry['debit_usd'])->compareTo(\App\Support\ValueObjects\Money::zero()) > 0
                                        ? \App\Support\ValueObjects\Money::display($entry['debit_usd'], 'USD')
                                        : '—' }}
                                </td>
                                <td class="px-4 py-3 text-end text-success dark:text-emerald-300">
                                    {{ \App\Support\ValueObjects\Money::fromString($entry['credit_usd'])->compareTo(\App\Support\ValueObjects\Money::zero()) > 0
                                        ? \App\Support\ValueObjects\Money::display($entry['credit_usd'], 'USD')
                                        : '—' }}
                                </td>
                                <td class="px-5 py-3 text-end font-bold text-ink dark:text-white">
                                    {{ \App\Support\ValueObjects\Money::display($entry['running_balance_usd'], 'USD') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <x-filament-actions::modals />
</x-filament-panels::page>
