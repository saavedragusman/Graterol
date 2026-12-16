<script setup lang="ts">
// Control segmentado accesible (docs/design.md §3, m-vender.html, m-cobro.html).
export interface SegmentOption {
    value: string;
    label: string;
    disabled?: boolean;
}

const props = withDefaults(
    defineProps<{
        options: SegmentOption[];
        ariaLabel?: string;
        tone?: 'canvas' | 'translucent';
        size?: 'md' | 'lg';
    }>(),
    {
        ariaLabel: 'Opciones',
        tone: 'canvas',
        size: 'md',
    },
);

const model = defineModel<string>({ required: true });

function select(option: SegmentOption): void {
    if (option.disabled) {
        return;
    }

    model.value = option.value;
}

function onKeydown(event: KeyboardEvent, currentIndex: number): void {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
        return;
    }

    event.preventDefault();
    const enabled = props.options
        .map((option, index) => ({ option, index }))
        .filter(({ option }) => !option.disabled);

    if (enabled.length < 2) {
        return;
    }

    const pos = enabled.findIndex(({ index }) => index === currentIndex);
    const delta = event.key === 'ArrowRight' ? 1 : -1;
    const next = enabled[(pos + delta + enabled.length) % enabled.length];

    if (next) {
        model.value = next.option.value;
    }
}
</script>

<template>
    <div
        role="radiogroup"
        :aria-label="ariaLabel"
        :class="[
            'grid grid-flow-col auto-cols-fr gap-1 rounded-[14px] p-1',
            tone === 'translucent' ? 'bg-surface/60' : 'bg-canvas',
        ]"
    >
        <button
            v-for="(option, index) in options"
            :key="option.value"
            type="button"
            role="radio"
            :aria-checked="model === option.value ? 'true' : 'false'"
            :disabled="option.disabled"
            :class="[
                'flex cursor-pointer items-center justify-center rounded-[10px] px-3 text-[14px] transition-all focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:cursor-not-allowed disabled:opacity-50',
                size === 'lg' ? 'min-h-[48px]' : 'min-h-[40px] [@media(pointer:coarse)]:min-h-[48px]',
                model === option.value
                    ? 'bg-surface font-semibold text-ink shadow-sm'
                    : 'bg-transparent font-medium text-ink-muted hover:text-ink',
            ]"
            @click="select(option)"
            @keydown="onKeydown($event, index)"
        >
            {{ option.label }}
        </button>
    </div>
</template>
