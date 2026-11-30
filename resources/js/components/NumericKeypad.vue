<script setup lang="ts">
import AppIcon from './AppIcon.vue';

// Teclado numérico táctil 3×4 para peso en kg o piezas enteras (docs/design.md §3, BR-18).
const props = withDefaults(
    defineProps<{
        allowDecimal?: boolean;
        disabled?: boolean;
        ariaLabel?: string;
    }>(),
    {
        allowDecimal: true,
        disabled: false,
        ariaLabel: 'Teclado numérico',
    },
);

const emit = defineEmits<{
    press: [key: string];
    backspace: [];
}>();

const digits = ['1', '2', '3', '4', '5', '6', '7', '8', '9'] as const;

function onKeyPress(key: string): void {
    if (props.disabled) {
        return;
    }

    if (key === ',' && !props.allowDecimal) {
        return;
    }

    emit('press', key);
}

function onBackspace(): void {
    if (props.disabled) {
        return;
    }

    emit('backspace');
}

const keyClass =
    'flex min-h-[52px] cursor-pointer select-none items-center justify-center rounded-[14px] bg-canvas font-sans text-[22px] font-semibold text-ink tabular-nums transition-transform duration-75 hover:bg-line-soft active:scale-[0.98] active:bg-line focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:cursor-not-allowed disabled:bg-canvas/60 disabled:text-ink-muted/45 disabled:active:scale-100';
</script>

<template>
    <div role="group" :aria-label="ariaLabel" class="grid grid-cols-3 gap-2">
        <button
            v-for="digit in digits"
            :key="digit"
            type="button"
            :data-key="digit"
            :disabled="disabled"
            :class="keyClass"
            @click="onKeyPress(digit)"
        >
            {{ digit }}
        </button>

        <button
            type="button"
            data-key=","
            aria-label="Coma decimal"
            :disabled="disabled || !allowDecimal"
            :class="keyClass"
            @click="onKeyPress(',')"
        >
            ,
        </button>

        <button
            type="button"
            data-key="0"
            :disabled="disabled"
            :class="keyClass"
            @click="onKeyPress('0')"
        >
            0
        </button>

        <button
            type="button"
            data-key="backspace"
            aria-label="Borrar"
            :disabled="disabled"
            :class="keyClass"
            @click="onBackspace"
        >
            <AppIcon name="backspace" :size="24" />
        </button>
    </div>
</template>
