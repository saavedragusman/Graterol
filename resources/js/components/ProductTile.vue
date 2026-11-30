<script setup lang="ts">
import { computed } from 'vue';
import { formatKg, formatMoney } from '@/lib/format';
import TaxBadge from './TaxBadge.vue';

// Tarjeta táctil de producto en el catálogo del POS (docs/design.md §3, m-vender.html, d-pos.html).
const props = withDefaults(
    defineProps<{
        name: string;
        priceUsd: string | number;
        priceBs?: string | number | null;
        unit?: 'kg' | 'piece';
        stock?: string | number | null;
        isExempt?: boolean;
        taxRate?: string | number | null;
        pluCode?: string | null;
        imageUrl?: string | null;
        selected?: boolean;
        inCartQuantity?: number;
        expiringSoon?: boolean;
        disabled?: boolean;
    }>(),
    {
        priceBs: null,
        unit: 'kg',
        stock: null,
        isExempt: false,
        taxRate: 16,
        pluCode: null,
        imageUrl: null,
        selected: false,
        inCartQuantity: 0,
        expiringSoon: false,
        disabled: false,
    },
);

const emit = defineEmits<{ select: [] }>();

const unitSuffix = computed(() => (props.unit === 'piece' ? '/und' : '/kg'));
const isHighlighted = computed(() => props.selected || props.inCartQuantity > 0);

function formatIfRawMoney(value: string | number, currency: 'USD' | 'VES'): string {
    if (typeof value === 'string' && (/^\$|Bs\s/.test(value.trim()))) {
        return value.trim();
    }

    return formatMoney(value, currency);
}

const formattedPriceUsd = computed(() => formatIfRawMoney(props.priceUsd, 'USD'));
const formattedPriceBs = computed(() => (props.priceBs !== null && props.priceBs !== '' ? formatIfRawMoney(props.priceBs, 'VES') : null));

const numericStock = computed(() => {
    if (props.stock === null || props.stock === undefined || props.stock === '') {
        return null;
    }

    const parsed = Number(String(props.stock).trim().replace(',', '.'));

    return Number.isFinite(parsed) ? parsed : null;
});

const isOutOfStock = computed(() => numericStock.value !== null && numericStock.value <= 0);

const formattedStock = computed(() => {
    if (numericStock.value === null) {
        return null;
    }

    if (numericStock.value <= 0) {
        return 'Sin stock';
    }

    if (props.unit === 'piece') {
        return `${Math.trunc(numericStock.value)} und`;
    }

    return `${formatKg(numericStock.value)} kg`;
});

const formattedCartQty = computed(() => {
    if (props.inCartQuantity <= 0) {
        return '';
    }

    if (props.unit === 'piece') {
        return `${Math.trunc(props.inCartQuantity)} und`;
    }

    return `${formatKg(props.inCartQuantity)} kg`;
});

function onClick(): void {
    if (props.disabled) {
        return;
    }

    emit('select');
}
</script>

<template>
    <button
        type="button"
        :disabled="disabled"
        :aria-pressed="isHighlighted ? 'true' : 'false'"
        :data-selected="isHighlighted ? 'true' : 'false'"
        :class="[
            'group flex min-h-[116px] w-full cursor-pointer flex-col justify-between gap-2 rounded-[18px] bg-surface p-3.5 text-left transition-all sm:p-4',
            'hover:bg-canvas/40 active:scale-[0.99] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
            'disabled:cursor-not-allowed disabled:opacity-55 disabled:hover:bg-surface disabled:active:scale-100',
            isHighlighted ? 'ring-2 ring-inset ring-brand' : 'ring-1 ring-inset ring-line-soft',
        ]"
        @click="onClick"
    >
        <div
            v-if="imageUrl"
            class="relative h-24 w-full overflow-hidden rounded-[12px] bg-canvas"
        >
            <img
                :src="imageUrl"
                :alt="name"
                loading="lazy"
                class="h-full w-full object-cover transition-transform duration-200 group-hover:scale-[1.03]"
            />
            <span
                v-if="inCartQuantity > 0"
                data-cart-badge
                class="absolute top-2 right-2 inline-flex items-center rounded-full bg-brand px-2 py-0.5 text-[11px] font-bold text-surface tabular-nums shadow-sm"
            >
                {{ formattedCartQty }}
            </span>
        </div>

        <div class="flex items-start justify-between gap-2">
            <div class="flex min-w-0 flex-col gap-0.5">
                <span class="line-clamp-2 text-[15px] font-bold leading-snug text-ink sm:text-[16px]">
                    {{ name }}
                </span>
                <span v-if="pluCode" class="text-[11px] font-semibold tracking-wide text-ink-muted tabular-nums">
                    PLU {{ pluCode }}
                </span>
            </div>

            <span
                v-if="inCartQuantity > 0 && !imageUrl"
                data-cart-badge
                class="inline-flex shrink-0 items-center rounded-full bg-brand px-2 py-0.5 text-[11px] font-bold text-surface tabular-nums"
            >
                {{ formattedCartQty }}
            </span>
        </div>

        <div class="flex flex-col">
            <span class="font-display text-[20px] font-bold leading-tight text-brand-strong tabular-nums sm:text-[22px]">
                {{ formattedPriceUsd }}<span class="ml-0.5 font-sans text-[13px] font-medium text-ink-muted">{{ unitSuffix }}</span>
            </span>
            <span v-if="formattedPriceBs" class="text-[12px] text-ink-muted tabular-nums">
                {{ formattedPriceBs }}
            </span>
        </div>

        <div class="flex items-center justify-between gap-2 pt-0.5">
            <span
                v-if="formattedStock"
                data-stock-label
                :class="[
                    'truncate text-[12px] tabular-nums',
                    isOutOfStock || expiringSoon ? 'font-semibold text-warning' : 'text-ink-muted',
                ]"
            >
                {{ formattedStock }}<template v-if="expiringSoon && !isOutOfStock"> · vence pronto</template>
            </span>
            <span v-else class="text-[12px] text-ink-muted" />

            <TaxBadge :is-exempt="isExempt" :tax-rate="taxRate" compact />
        </div>
    </button>
</template>
