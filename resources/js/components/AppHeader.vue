<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppIcon from './AppIcon.vue';

withDefaults(
    defineProps<{
        variant?: 'floor' | 'task';
        title: string;
        subtitle?: string;
        backHref?: string;
        backLabel?: string;
        columns?: 2 | 3;
    }>(),
    { variant: 'task', backLabel: 'Volver', columns: 3 },
);
</script>

<template>
    <header
        :class="[
            'px-4 pb-4 pt-3.5',
            variant === 'floor' ? 'bg-brand-strong text-surface' : 'border-b border-line bg-surface text-ink',
        ]"
    >
        <div class="mx-auto flex w-full max-w-xl flex-col gap-3.5 md:max-w-3xl lg:max-w-4xl">
            <div class="flex flex-wrap items-center gap-2.5">
                <Link
                    v-if="backHref"
                    :href="backHref"
                    :aria-label="backLabel"
                    :class="[
                        'flex h-12 w-12 shrink-0 items-center justify-center rounded-[14px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-2',
                        variant === 'floor'
                            ? 'bg-surface/15 text-surface outline-surface hover:bg-surface/20 active:bg-surface/25'
                            : 'bg-canvas text-ink outline-brand hover:bg-line-soft active:bg-line',
                    ]"
                >
                    <AppIcon name="arrow-left" />
                </Link>
                <div class="flex min-w-0 flex-1 flex-col">
                    <h1 class="truncate font-display text-[22px] font-bold leading-tight">{{ title }}</h1>
                    <p v-if="subtitle" :class="['truncate text-[13px]', variant === 'floor' ? 'text-surface/85' : 'text-ink-muted']">
                        {{ subtitle }}
                    </p>
                </div>
                <div v-if="$slots.trailing" class="flex shrink-0 flex-wrap items-center gap-2">
                    <slot name="trailing" />
                </div>
            </div>
            <div v-if="$slots.default" :class="['grid gap-2 tabular-nums', columns === 2 ? 'grid-cols-2' : 'grid-cols-2 sm:grid-cols-3']">
                <slot />
            </div>
        </div>
    </header>
</template>
