<script setup lang="ts">
import { computed } from 'vue';
import AppNotice from '@/components/AppNotice.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { formatScaled, parseScaled } from '@/lib/posCalculator';
import type { PosCompanyInfo, PosSaleDto } from '@/lib/posTypes';

/**
 * BR-22 / BR-23 / BR-24 / C6: recibo visual del POS con estructura familiar al comprobante
 * venezolano (encabezado empresa, cliente, ítems con (E)/%, resumen tributario, pagos y vuelto).
 * Cumple BR-22 de forma estricta: nunca contiene la palabra «factura» ni «SENIAT».
 */
const props = defineProps<{
    sale: PosSaleDto;
    company: PosCompanyInfo;
}>();

const moneyFmt = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const kgFmt = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 3,
});

const intFmt = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
});

function fmtMoney(raw: string): string {
    const n = Number(raw);
    return Number.isFinite(n) ? moneyFmt.format(n) : raw;
}

function fmtQty(raw: string, unit: 'kg' | 'piece'): string {
    const n = Number(raw);
    if (!Number.isFinite(n)) {
        return raw;
    }
    return unit === 'piece' ? `${intFmt.format(n)} und` : `${kgFmt.format(n)} kg`;
}

const formattedDateTime = computed(() => {
    const d = new Date(props.sale.sold_at);
    if (Number.isNaN(d.getTime())) {
        return { date: '', time: '' };
    }

    const date = new Intl.DateTimeFormat('es-VE', {
        timeZone: 'America/Caracas',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).format(d);

    const time = new Intl.DateTimeFormat('es-VE', {
        timeZone: 'America/Caracas',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    }).format(d);

    return { date, time };
});

const subtotalBeforeTaxVes = computed(() => {
    const exempt = parseScaled(props.sale.exempt_subtotal_ves, 2);
    const taxable = parseScaled(props.sale.taxable_subtotal_ves, 2);
    return formatScaled(exempt + taxable, 2);
});

const hasIgtf = computed(() => props.sale.igtf_amount_ves !== '0.00' && Number(props.sale.igtf_amount_ves) > 0);
const hasChange = computed(() => props.sale.change_amount !== '0.00' && Number(props.sale.change_amount) > 0);
const isCreditSale = computed(() => props.sale.payment_condition === 'credit');
const formattedDueDate = computed(() => {
    if (!props.sale.credit_due_at) {
        return null;
    }
    const [y, m, d] = props.sale.credit_due_at.split('-');
    return y && m && d ? `${d}/${m}/${y}` : props.sale.credit_due_at;
});

/**
 * Prefijo de alícuota fiscal venezolana (SNAT/2011/0071):
 * G = General (16 %), R = Reducida (8 %), A = Adicional (31 %).
 */
function taxBracketPrefix(rate: string): string {
    const scaled = parseScaled(rate, 2);

    if (scaled === 1600n) {
        return 'G';
    }

    if (scaled === 800n) {
        return 'R';
    }

    if (scaled === 3100n) {
        return 'A';
    }

    return '';
}
</script>

<template>
    <article
        data-testid="pos-receipt"
        class="receipt-paper mx-auto my-2 w-full max-w-md px-5 py-6 text-ink sm:px-6 sm:py-7"
    >
        <!-- Encabezado de empresa (C6: siempre desde CompanySettings) -->
        <header class="border-b border-dashed border-line pb-4 text-center">
            <p v-if="company.rif" class="text-xs font-semibold tracking-wider text-ink-muted uppercase">
                RIF {{ company.rif }}
            </p>
            <h2 class="mt-0.5 font-display text-xl font-extrabold text-ink uppercase">
                {{ company.name }}
            </h2>
            <p v-if="company.fiscal_address" class="mt-1 text-xs leading-relaxed text-ink-muted">
                {{ company.fiscal_address }}
            </p>

            <div class="mt-3 flex items-center justify-between text-xs text-ink-muted tabular-nums">
                <span>{{ formattedDateTime.date }} · {{ formattedDateTime.time }}</span>
                <span class="font-semibold text-ink">Recibo # {{ sale.code }}</span>
            </div>
        </header>

        <!-- Datos del cliente / consumidor (BR-23) -->
        <section class="border-b border-dashed border-line py-3 text-xs">
            <p class="mb-1.5 text-center font-semibold tracking-wider text-ink-muted uppercase">
                Datos del consumidor
            </p>
            <dl class="space-y-1">
                <div class="flex justify-between gap-3">
                    <dt class="shrink-0 text-ink-muted">Nombre / Razón:</dt>
                    <dd class="min-w-0 break-words text-right font-semibold text-ink">
                        {{ sale.customer?.name ?? 'Consumidor final' }}
                    </dd>
                </div>
                <div v-if="sale.customer?.document_id" class="flex justify-between gap-3">
                    <dt class="shrink-0 text-ink-muted">C.I. / RIF:</dt>
                    <dd class="min-w-0 break-words text-right font-semibold text-ink tabular-nums">{{ sale.customer.document_id }}</dd>
                </div>
                <div v-if="sale.customer?.address" class="flex justify-between gap-3">
                    <dt class="shrink-0 text-ink-muted">Dirección:</dt>
                    <dd class="min-w-0 break-words text-right text-ink">{{ sale.customer.address }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="shrink-0 text-ink-muted">Condición / Cajero:</dt>
                    <dd class="min-w-0 break-words text-right text-ink">
                        {{ isCreditSale ? 'CRÉDITO' : 'CONTADO' }} · {{ sale.cashier_name }}
                    </dd>
                </div>
            </dl>
        </section>

        <!-- Título y leyenda no fiscal obligatoria (BR-22) -->
        <div class="border-b border-dashed border-line py-3">
            <div class="flex flex-wrap items-center justify-center gap-2">
                <span class="font-display text-base font-extrabold tracking-wide text-ink uppercase">
                    RECIBO DE VENTA
                </span>
                <StatusBadge v-if="sale.status === 'pending_offline'" tone="warning">
                    Guardada sin conexión
                </StatusBadge>
                <StatusBadge v-else-if="sale.has_sync_discrepancy" tone="warning">
                    Diferencia registrada
                </StatusBadge>
                <StatusBadge v-else-if="sale.status === 'voided'" tone="danger">
                    Anulada
                </StatusBadge>
                <StatusBadge v-else tone="success">
                    Confirmada
                </StatusBadge>
            </div>

            <AppNotice tone="info" class="mt-2.5 text-center">
                El ticket no es comprobante fiscal
            </AppNotice>
        </div>

        <!-- Líneas de artículos -->
        <section class="border-b border-dashed border-line py-3">
            <div class="grid grid-cols-12 gap-1 pb-1.5 text-[11px] font-semibold tracking-wider text-ink-muted uppercase">
                <span class="col-span-5">Artículo</span>
                <span class="col-span-3 text-right">Cant.</span>
                <span class="col-span-4 text-right">Total (Bs)</span>
            </div>

            <ul class="divide-y divide-line-soft">
                <li
                    v-for="(line, idx) in sale.lines"
                    :key="line.id ?? `${line.product_id}-${idx}`"
                    class="grid grid-cols-12 items-start gap-1 py-2 text-xs"
                >
                    <div class="col-span-5 pr-1">
                        <p class="font-semibold leading-snug text-ink">
                            {{ line.name }}
                            <span
                                class="ml-0.5 font-bold"
                                :class="line.is_tax_exempt ? 'text-success' : 'text-info'"
                            >
                                {{ line.is_tax_exempt ? '(E)' : `(${fmtMoney(line.tax_rate)}%)` }}
                            </span>
                        </p>
                        <p class="text-[11px] text-ink-muted tabular-nums">
                            P/U Bs {{ fmtMoney(line.unit_price_ves) }}
                        </p>
                    </div>
                    <div class="col-span-3 text-right text-ink-muted tabular-nums">
                        {{ fmtQty(line.quantity, line.unit) }}
                    </div>
                    <div class="col-span-4 text-right tabular-nums">
                        <p class="font-semibold text-ink">Bs {{ fmtMoney(line.line_subtotal_ves) }}</p>
                        <p class="text-[11px] text-ink-muted">$ {{ fmtMoney(line.line_subtotal_usd) }}</p>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Totales tributarios (BR-24, BR-20, C13) -->
        <section class="border-b border-dashed border-line py-3 text-xs tabular-nums">
            <dl class="space-y-1.5">
                <div class="flex justify-between gap-2">
                    <dt class="min-w-0 break-words text-ink-muted">SUB-TOTAL (Bs):</dt>
                    <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(subtotalBeforeTaxVes) }}</dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt class="min-w-0 break-words text-ink-muted">EXENTO (E) (Bs):</dt>
                    <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(sale.exempt_subtotal_ves) }}</dd>
                </div>
                <template v-for="bucket in sale.tax_breakdown" :key="bucket.rate">
                    <div class="flex justify-between gap-2">
                        <dt class="min-w-0 break-words text-ink-muted">BASE IMPONIBLE {{ taxBracketPrefix(bucket.rate) }}{{ fmtMoney(bucket.rate) }}% (Bs):</dt>
                        <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(bucket.base_ves) }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="min-w-0 break-words text-ink-muted">IVA {{ fmtMoney(bucket.rate) }}% (Bs):</dt>
                        <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(bucket.tax_ves) }}</dd>
                    </div>
                </template>
                <template v-if="hasIgtf">
                    <div class="flex justify-between gap-2">
                        <dt class="min-w-0 break-words text-ink-muted">BI IGTF (Bs):</dt>
                        <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(sale.igtf_base_ves) }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="min-w-0 break-words text-ink-muted">IGTF ({{ fmtMoney(sale.igtf_rate) }}%) (Bs):</dt>
                        <dd class="shrink-0 font-semibold text-ink">Bs {{ fmtMoney(sale.igtf_amount_ves) }}</dd>
                    </div>
                </template>
            </dl>

            <div class="mt-3 flex items-baseline justify-between border-t border-line-soft pt-3">
                <div>
                    <p class="text-xs font-bold tracking-wide text-ink uppercase">TOTAL A CANCELAR</p>
                    <p class="text-[11px] text-ink-muted">
                        Ref. $ {{ fmtMoney(sale.total_usd) }} · tasa {{ fmtMoney(sale.exchange_rate) }}
                    </p>
                </div>
                <p class="font-display text-2xl font-extrabold text-brand-strong">
                    Bs {{ fmtMoney(sale.total_ves) }}
                </p>
            </div>
        </section>

        <!-- Formas de pago y vuelto (BR-19) -->
        <section class="border-b border-dashed border-line py-3 text-xs tabular-nums">
            <p class="mb-2 font-semibold tracking-wider text-ink-muted uppercase">Forma de pago</p>
            <ul v-if="sale.payments.length > 0" class="space-y-1.5">
                <li
                    v-for="(payment, idx) in sale.payments"
                    :key="payment.id ?? idx"
                    class="flex items-start justify-between gap-2"
                >
                    <div>
                        <p class="font-semibold text-ink">{{ payment.payment_method_name }}</p>
                        <p v-if="payment.reference" class="text-[11px] text-ink-muted">
                            Ref. {{ payment.reference }}
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="font-semibold text-ink">
                            {{ payment.currency === 'USD' ? `$ ${fmtMoney(payment.amount)}` : `Bs ${fmtMoney(payment.amount)}` }}
                        </p>
                        <p v-if="payment.currency === 'USD'" class="text-[11px] text-ink-muted">
                            =&gt; Bs {{ fmtMoney(payment.equivalent_ves) }}
                        </p>
                    </div>
                </li>
            </ul>
            <p v-else-if="isCreditSale" class="text-ink-muted">
                Crédito total (sin abono inicial).
            </p>

            <div
                v-if="isCreditSale"
                class="mt-3 rounded-[14px] bg-warning-soft px-3 py-2 text-warning"
            >
                <div class="flex items-center justify-between gap-2 font-semibold">
                    <span>Saldo financiado a crédito</span>
                    <span class="font-display text-base font-bold">
                        $ {{ fmtMoney(sale.credit_amount_usd ?? sale.total_usd) }}
                    </span>
                </div>
                <p v-if="formattedDueDate" class="mt-0.5 text-[11px]">
                    Vencimiento: {{ formattedDueDate }}
                </p>
            </div>

            <div
                v-if="hasChange"
                class="mt-3 flex items-center justify-between rounded-[14px] bg-accent-soft px-3 py-2 text-on-accent-soft"
            >
                <span class="font-semibold">Vuelto entregado ({{ sale.change_currency }})</span>
                <span class="font-display text-base font-bold text-on-accent">
                    {{ sale.change_currency === 'USD' ? `$ ${fmtMoney(sale.change_amount)}` : `Bs ${fmtMoney(sale.change_amount)}` }}
                </span>
            </div>
        </section>

        <!-- Pie del recibo -->
        <footer class="pt-3 text-center text-[11px] text-ink-muted">
            <p class="font-semibold text-ink tabular-nums">{{ sale.code }} · {{ sale.cashier_name }}</p>
            <p class="mt-1">
                Comprobante interno no fiscal.
                <span v-if="sale.status === 'pending_offline'">
                    Se sincronizará automáticamente al volver la conexión.
                </span>
            </p>
        </footer>
    </article>
</template>
