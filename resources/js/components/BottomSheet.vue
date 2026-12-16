<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import AppIcon from './AppIcon.vue';

// Hoja inferior táctil en móvil y diálogo centrado en tablet/escritorio sobre <dialog> nativo (C1).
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

const dialogRef = ref<HTMLDialogElement | null>(null);
const titleId = useId();
const widthClass = computed(() => (props.maxWidth === 'lg' ? 'md:max-w-2xl' : 'md:max-w-lg'));
const closedByAttr = computed(() => (props.dismissible ? 'any' : 'none'));
let isUnmounting = false;

function openNativeDialog(el: HTMLDialogElement): void {
    if (el.open) {
        return;
    }

    if (typeof el.showModal === 'function') {
        el.showModal();
    } else {
        el.setAttribute('open', '');
    }
}

function closeNativeDialog(el: HTMLDialogElement): void {
    if (!el.open) {
        return;
    }

    if (typeof el.close === 'function') {
        el.close();
    } else {
        el.removeAttribute('open');
    }
}

function requestClose(): void {
    if (!props.dismissible) {
        return;
    }

    const el = dialogRef.value;
    if (el && el.open && typeof el.close === 'function') {
        el.close();
        return;
    }

    if (el && el.open) {
        el.removeAttribute('open');
    }

    if (props.open) {
        emit('update:open', false);
        emit('close');
    }
}

function onCancel(event: Event): void {
    if (!props.dismissible) {
        event.preventDefault();
        return;
    }

    // Dejamos que el cierre nativo complete (o sincronizamos en entornos sin .close() nativo).
    const el = dialogRef.value;
    if (el && typeof el.close !== 'function') {
        event.preventDefault();
        requestClose();
    }
}

function onNativeClose(): void {
    const el = dialogRef.value;
    if (el) {
        el.returnValue = '';
    }

    if (!isUnmounting && props.open) {
        emit('update:open', false);
        emit('close');
    }
}

// Fallback nativo de light-dismiss para navegadores sin soporte de <dialog closedby="any"> (Safari).
function onDialogClick(event: MouseEvent): void {
    const el = dialogRef.value;
    if (!el || !props.dismissible || !props.open) {
        return;
    }

    if (typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype) {
        return;
    }

    if (event.target !== el) {
        return;
    }

    const rect = el.getBoundingClientRect();
    const isInsideDialog =
        rect.width > 0 &&
        rect.height > 0 &&
        rect.top <= event.clientY &&
        event.clientY <= rect.bottom &&
        rect.left <= event.clientX &&
        event.clientX <= rect.right;

    if (!isInsideDialog) {
        requestClose();
    }
}

async function syncDialogState(isOpen: boolean): Promise<void> {
    await nextTick();
    const el = dialogRef.value;
    if (!el) {
        return;
    }

    if (isOpen) {
        openNativeDialog(el);
    } else {
        closeNativeDialog(el);
    }
}

watch(
    () => props.open,
    (isOpen) => {
        void syncDialogState(isOpen);
    },
);

onMounted(() => {
    if (props.open) {
        void syncDialogState(true);
    }
});

onBeforeUnmount(() => {
    isUnmounting = true;
    const el = dialogRef.value;
    if (el && el.open) {
        closeNativeDialog(el);
    }
});
</script>

<template>
    <dialog
        ref="dialogRef"
        data-sheet-dialog
        :closedby="closedByAttr"
        :aria-labelledby="title ? titleId : undefined"
        :aria-label="title ? undefined : closeLabel"
        :class="[
            // S2: en móvil la hoja ocupa el ancho completo (`max-w-none` vence al ancho que el navegador
            // le da a <dialog>); en escritorio/tablet `widthClass` la acota a un panel centrado.
            'bottom-sheet-dialog max-h-[92dvh] w-full max-w-none rounded-t-[28px] bg-surface text-ink shadow-xl md:rounded-[28px]',
            widthClass,
        ]"
        @cancel="onCancel"
        @close="onNativeClose"
        @click="onDialogClick"
    >
        <template v-if="open">
            <div class="flex shrink-0 justify-center pt-2.5 pb-1">
                <span data-sheet-handle aria-hidden="true" class="h-[5px] w-10 rounded-full bg-line" />
            </div>

            <header
                v-if="title || $slots.header || dismissible"
                class="flex shrink-0 items-start gap-3 px-4 pt-1 pb-2.5 sm:px-5"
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

            <div class="min-h-0 flex-1 overflow-y-auto px-4 pt-1 pb-[calc(1.25rem+env(safe-area-inset-bottom))] sm:px-5">
                <slot />
            </div>

            <footer
                v-if="$slots.footer"
                class="shrink-0 border-t border-line bg-surface px-4 pt-3 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:px-5 md:rounded-b-[28px]"
            >
                <slot name="footer" />
            </footer>
        </template>
    </dialog>
</template>

<style>
/* S2: sin `max-width` aquí. Este CSS no vive en una `@layer`, así que anularía el tope de
   escritorio (`md:max-w-lg` / `md:max-w-2xl`) que define la plantilla y la hoja quedaría a
   ancho completo en el centro. El ancho lo resuelven los utilitarios del <dialog>. */
dialog.bottom-sheet-dialog {
    padding: 0;
    border: 0;
    margin: auto 0 0 0;
    max-height: 92dvh;
}

dialog.bottom-sheet-dialog[open] {
    display: flex;
    flex-direction: column;
}

@media (min-width: 768px) {
    dialog.bottom-sheet-dialog {
        margin: auto;
    }
}

dialog.bottom-sheet-dialog:modal {
    overscroll-behavior: contain;
}

dialog.bottom-sheet-dialog::backdrop {
    background-color: color-mix(in srgb, var(--color-ink) 45%, transparent);
    overflow: hidden;
    overscroll-behavior: contain;
}
</style>
