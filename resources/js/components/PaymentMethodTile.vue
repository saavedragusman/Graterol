<script setup lang="ts">
import { computed } from 'vue';
import AppIcon, { type IconName } from './AppIcon.vue';

// Tarjeta táctil de método de pago en cobro mixto (docs/design.md §3, BR-19, BR-20, m-cobro.html).
const props = withDefaults(
    defineProps<{
        name: string;
        currency: 'VES' | 'USD';
        icon?: string | null;
        active?: boolean;
        requiresReference?: boolean;
        appliesIgtf?: boolean;
        disabled?: boolean;
    }>(),
    {
        icon: null,
        active: false,
        requiresReference: false,
        appliesIgtf: false,
        disabled: false,
    },
);

const emit = defineEmits<{ select: [] }>();

const iconMap: Record<string, IconName> = {
    banknotes: 'banknotes',
    'currency-dollar': 'currency-dollar',
    smartphone: 'smartphone',
    'credit-card': 'credit-card',
    'building-library': 'building-library',
    'arrow-left-right': 'arrow-left-right',
    bolt: 'bolt',
    wallet: 'wallet',
};

const resolvedIcon = computed<IconName>(() => {
    if (props.icon && props.icon in iconMap) {
        return iconMap[props.icon];
    }

    return props.currency === 'USD' ? 'currency-dollar' : 'banknotes';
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
        :aria-pressed="active ? 'true' : 'false'"
        :data-active="active ? 'true' : 'false'"
        :class="[
            'flex min-h-[76px] w-full cursor-pointer flex-col items-center justify-center gap-1.5 rounded-[16px] px-2.5 py-2.5 text-center transition-all',
            'active:scale-[0.98] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
            'disabled:cursor-not-allowed disabled:opacity-50 disabled:active:scale-100',
            active
                ? 'bg-brand-soft/40 text-brand ring-2 ring-inset ring-brand'
                : 'bg-surface text-ink ring-1 ring-inset ring-line hover:bg-canvas/60',
        ]"
        @click="onClick"
    >
        <AppIcon :name="resolvedIcon" :size="22" />

        <span :class="['line-clamp-2 text-[13px] leading-tight', active ? 'font-bold' : 'font-semibold']">
            {{ name }}
        </span>

        <div class="flex flex-wrap items-center justify-center gap-1">
            <span
                data-currency-badge
                :class="[
                    'rounded-full px-1.5 py-0.5 text-[10px] font-bold tracking-wide uppercase tabular-nums',
                    active ? 'bg-brand/15 text-brand' : 'bg-canvas text-ink-muted',
                ]"
            >
                {{ currency }}
            </span>
            <span
                v-if="requiresReference"
                data-ref-badge
                class="rounded-full bg-info-soft px-1.5 py-0.5 text-[10px] font-bold text-info"
            >
                Ref.
            </span>
            <span
                v-if="appliesIgtf"
                data-igtf-badge
                class="rounded-full bg-warning-soft px-1.5 py-0.5 text-[10px] font-bold text-warning"
            >
                IGTF
            </span>
        </div>
    </button>
</template>
