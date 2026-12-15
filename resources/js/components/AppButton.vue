<script setup lang="ts">
import { computed } from 'vue';
import AppIcon, { type IconName } from './AppIcon.vue';

const props = withDefaults(
    defineProps<{
        variant?: 'accent' | 'primary' | 'outline' | 'neutral' | 'ghost' | 'danger';
        size?: 'md' | 'lg' | 'xl';
        icon?: IconName;
        type?: 'button' | 'submit';
        disabled?: boolean;
        block?: boolean;
    }>(),
    { variant: 'primary', size: 'md', type: 'button', disabled: false, block: false },
);

const variantClass = computed(
    () =>
        ({
            accent: 'border-transparent bg-accent font-bold text-on-accent hover:brightness-95 active:brightness-90',
            primary: 'border-transparent bg-brand font-semibold text-surface hover:bg-brand-strong active:bg-brand-strong',
            outline: 'border-brand bg-surface font-semibold text-brand hover:bg-brand-soft hover:text-brand-strong active:bg-brand-soft',
            neutral: 'border-line bg-surface font-semibold text-ink hover:bg-canvas active:bg-canvas',
            ghost: 'border-transparent bg-transparent font-semibold text-ink hover:bg-canvas active:bg-canvas',
            danger: 'border-brand bg-brand-soft font-semibold text-brand hover:bg-brand hover:text-surface active:bg-brand-strong active:text-surface',
        })[props.variant],
);

const sizeClass = computed(
    () =>
        ({
            md: 'h-12 gap-2 rounded-[14px] px-5 text-[16px]',
            lg: 'h-14 md:h-16 gap-2.5 rounded-2xl px-5 md:px-6 text-[17px] md:text-[18px]',
            xl: 'h-16 gap-2.5 rounded-[18px] px-6 text-[18px]',
        })[props.size],
);
</script>

<template>
    <button
        :type="type"
        :disabled="disabled"
        :class="[
            block ? 'flex w-full' : 'inline-flex',
            'cursor-pointer items-center justify-center border-[1.5px] transition-colors outline-brand focus-visible:outline-2 focus-visible:outline-offset-2',
            'disabled:cursor-not-allowed disabled:border-line disabled:bg-canvas disabled:text-ink-muted disabled:hover:bg-canvas disabled:hover:brightness-100 disabled:active:bg-canvas disabled:active:brightness-100',
            variantClass,
            sizeClass,
        ]"
    >
        <AppIcon v-if="icon" :name="icon" />
        <slot />
    </button>
</template>
