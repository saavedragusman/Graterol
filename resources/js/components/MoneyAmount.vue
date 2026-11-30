<script setup lang="ts">
import { computed } from 'vue';

// Doble monto (docs/design.md §3): divisa arriba, Bs debajo en `ink-muted`.
// Solo muestra: los textos ya llegan formateados y convertidos del servidor (C5).
// Si no hay tasa, `bs` llega null y solo se ve la línea de la divisa.
const props = withDefaults(
    defineProps<{
        usd: string | null;
        bs: string | null;
        rate?: string | null;
        size?: 'md' | 'lg' | 'xl';
        /** `on-dark` para usarlo sobre el encabezado `brand-strong`; `brand` para destacar cifra principal. */
        tone?: 'default' | 'on-dark' | 'brand';
    }>(),
    { rate: null, size: 'md', tone: 'default' },
);

const mainClass = computed(
    () =>
        ({
            md: 'font-display text-[17px] font-bold',
            lg: 'font-display text-[22px] font-bold',
            xl: 'font-display text-[40px] leading-tight font-extrabold',
        })[props.size],
);
const mainToneClass = computed(() => (props.tone === 'brand' ? 'text-brand-strong' : ''));
const secondaryClass = computed(() => (props.tone === 'on-dark' ? 'text-surface/85' : 'text-ink-muted'));
</script>

<template>
    <span class="flex min-w-0 flex-col tabular-nums">
        <template v-if="usd === null && bs === null">
            <span data-line="empty" :class="secondaryClass">—</span>
        </template>
        <template v-else>
            <strong v-if="usd !== null" data-line="usd" :class="[mainClass, mainToneClass]">{{ usd }}</strong>
            <span v-if="bs !== null" data-line="bs" :class="[usd === null ? [mainClass, mainToneClass] : ['text-[13px]', secondaryClass]]">
                {{ bs }}<template v-if="rate && usd !== null"> · tasa {{ rate }}</template>
            </span>
        </template>
    </span>
</template>
