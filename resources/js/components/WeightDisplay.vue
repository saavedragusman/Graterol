<script setup lang="ts">
import { computed } from 'vue';

// Pantalla grande de peso o cantidad (docs/design.md §3, m-vender.html).
// Solo muestra cifras ya formateadas o en captura; no realiza cálculos fiscales (C5).
const props = withDefaults(
    defineProps<{
        value: string;
        unit?: 'kg' | 'und' | string;
        subtotalUsd?: string | null;
        subtotalBs?: string | null;
        label?: string;
    }>(),
    {
        unit: 'kg',
        subtotalUsd: null,
        subtotalBs: null,
        label: 'Cantidad ingresada',
    },
);

const isEmpty = computed(() => props.value.trim() === '');
const displayValue = computed(() => (isEmpty.value ? '0' : props.value));
</script>

<template>
    <div
        :aria-label="`${label}: ${displayValue} ${unit}`"
        class="flex items-end justify-between gap-3 border-b-2 border-brand px-1 py-2 tabular-nums"
    >
        <div class="flex min-w-0 items-baseline">
            <span
                data-weight-value
                :data-empty="isEmpty ? 'true' : 'false'"
                :class="[
                    'truncate font-display text-[44px] font-extrabold leading-none tabular-nums sm:text-[48px]',
                    isEmpty ? 'text-ink-muted/60' : 'text-ink',
                ]"
            >
                {{ displayValue }}
            </span>
            <span data-weight-unit class="ml-1.5 shrink-0 font-sans text-[22px] font-semibold leading-none text-ink-muted">
                {{ unit }}
            </span>
        </div>

        <div v-if="$slots.trailing || subtotalUsd || subtotalBs" class="flex shrink-0 flex-col items-end tabular-nums">
            <slot name="trailing">
                <strong v-if="subtotalUsd" data-subtotal-usd class="font-display text-[20px] font-bold leading-tight text-brand-strong">
                    {{ subtotalUsd }}
                </strong>
                <span v-if="subtotalBs" data-subtotal-bs class="text-[13px] font-medium text-ink-muted">
                    {{ subtotalBs }}
                </span>
            </slot>
        </div>
    </div>
</template>
