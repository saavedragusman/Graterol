<script setup lang="ts">
import { computed, onBeforeUnmount, useId, watch } from 'vue';
import AppIcon from './AppIcon.vue';

// Hoja inferior táctil en móvil y diálogo centrado en escritorio (docs/design.md §3, m-vender.html).
const props = withDefaults(
    defineProps<{
        open: boolean;
        title?: string;
        subtitle?: string;
        closeLabel?: string;
        dismissible?: boolean;
        maxWidth?: 'md' | 'lg';
    }>(),
    {
        title: undefined,
        subtitle: undefined,
        closeLabel: 'Cerrar',
        dismissible: true,
        maxWidth: 'md',
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    close: [];
}>();

const titleId = useId();
const widthClass = computed(() => (props.maxWidth === 'lg' ? 'md:max-w-2xl' : 'md:max-w-lg'));

function requestClose(): void {
    if (!props.dismissible) {
        return;
    }

    emit('update:open', false);
    emit('close');
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && props.open && props.dismissible) {
        event.preventDefault();
        requestClose();
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (typeof window === 'undefined') {
            return;
        }

        if (isOpen) {
            window.addEventListener('keydown', onKeydown);
        } else {
            window.removeEventListener('keydown', onKeydown);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    if (typeof window !== 'undefined') {
        window.removeEventListener('keydown', onKeydown);
    }
});
</script>

<template>
    <div
        v-if="open"
        data-sheet-backdrop
        class="fixed inset-0 z-50 flex items-end justify-center bg-ink/45 md:items-center md:p-4"
        @click.self="requestClose"
    >
        <section
            role="dialog"
            aria-modal="true"
            :aria-labelledby="title ? titleId : undefined"
            :aria-label="title ? undefined : closeLabel"
            :class="[
                'flex max-h-[92dvh] w-full flex-col rounded-t-[28px] bg-surface text-ink shadow-xl md:rounded-[28px]',
                widthClass,
            ]"
        >
            <div class="flex justify-center pt-2.5 pb-1">
                <span data-sheet-handle aria-hidden="true" class="h-[5px] w-10 rounded-full bg-line" />
            </div>

            <header
                v-if="title || $slots.header || dismissible"
                class="flex items-start gap-3 px-4 pt-1 pb-2.5 sm:px-5"
            >
                <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <slot name="header">
                        <h2
                            v-if="title"
                            :id="titleId"
                            class="truncate font-display text-[22px] font-bold leading-tight text-ink"
                        >
                            {{ title }}
                        </h2>
                        <p v-if="subtitle" class="text-[14px] text-ink-muted">
                            {{ subtitle }}
                        </p>
                    </slot>
                    <slot name="subtitle" />
                </div>

                <button
                    v-if="dismissible"
                    type="button"
                    data-sheet-close
                    :aria-label="closeLabel"
                    class="flex h-12 w-12 shrink-0 cursor-pointer items-center justify-center rounded-[14px] bg-canvas text-ink transition-colors hover:bg-line-soft active:bg-line focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                    @click="requestClose"
                >
                    <AppIcon name="x" :size="20" />
                </button>
            </header>

            <div class="flex-1 overflow-y-auto px-4 pt-1 pb-[calc(1.25rem+env(safe-area-inset-bottom))] sm:px-5">
                <slot />
            </div>

            <footer
                v-if="$slots.footer"
                class="border-t border-line bg-surface px-4 pt-3 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:px-5 md:rounded-b-[28px]"
            >
                <slot name="footer" />
            </footer>
        </section>
    </div>
</template>
