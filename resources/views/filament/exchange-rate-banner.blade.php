{{-- BR-02/C14: alerta visible en oficina cuando no hay tasa BCV vigente (también en teléfono 390 px). --}}
@if ($status !== 'current' && $alertMessage !== null)
    @php
        $onRatesPage = request()->routeIs('filament.admin.resources.exchange-rates.*');
    @endphp
    <div
        role="alert"
        data-testid="office-stale-rate-banner"
        class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-[16px] border border-brand/25 bg-brand-soft/65 px-4 py-3 text-sm text-brand-strong dark:border-red-400/30 dark:bg-red-950/40 dark:text-red-200"
    >
        <span class="inline-flex items-center gap-2 rounded-full border border-brand/25 bg-brand-soft px-3 py-1 text-xs font-bold tabular-nums text-brand-strong dark:border-red-400/30 dark:bg-red-950/70 dark:text-red-100">
            <span class="h-2.5 w-2.5 shrink-0 rounded-full bg-brand dark:bg-red-400" aria-hidden="true"></span>
            <span>{{ $pill }}</span>
        </span>
        <span class="font-medium">{{ $alertMessage }}</span>
        @if ($canManage && $manageUrl !== null && ! $onRatesPage)
            <a
                href="{{ $manageUrl }}"
                class="font-bold text-ink underline decoration-2 underline-offset-2 transition-colors hover:text-brand dark:text-white dark:hover:text-red-200"
            >
                Registrar tasa manual
            </a>
        @endif
    </div>
@endif
