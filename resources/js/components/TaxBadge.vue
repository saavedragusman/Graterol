<script setup lang="ts">
import { computed } from 'vue';

// Insignia de alícuota fiscal del producto (docs/design.md §3, BR-05, BR-24).
const props = withDefaults(
    defineProps<{
        isExempt?: boolean;
        taxRate?: string | number | null;
        compact?: boolean;
    }>(),
    {
        isExempt: false,
        taxRate: 16,
        compact: false,
    },
);

const parsedRate = computed(() => {
    if (props.taxRate === null || props.taxRate === undefined || props.taxRate === '') {
        return 0;
    }

    const numeric = Number(String(props.taxRate).trim().replace(',', '.'));

    return Number.isFinite(numeric) ? numeric : 0;
});

const effectiveExempt = computed(() => props.isExempt || parsedRate.value <= 0);

const formattedRate = computed(() => {
    const rate = parsedRate.value;

    if (Number.isInteger(rate)) {
        return String(rate);
    }

    return new Intl.NumberFormat('es-VE', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    }).format(rate);
});

const label = computed(() => {
    if (effectiveExempt.value) {
        return props.compact ? '(E)' : '(E) exento';
    }

    return `IVA ${formattedRate.value} %`;
});
</script>

<template>
    <span
        :data-tax-state="effectiveExempt ? 'exempt' : 'taxed'"
        :class="[
            'inline-flex shrink-0 items-center rounded-full px-2.5 py-1 text-[12px] font-bold leading-tight tabular-nums',
            effectiveExempt ? 'bg-success-soft text-success' : 'bg-info-soft text-info',
        ]"
    >
        {{ label }}
    </span>
</template>
