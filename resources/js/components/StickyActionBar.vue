<script setup lang="ts">
import { useVirtualKeyboard } from '../lib/useVirtualKeyboard';

// Barra fija inferior: una acción principal (slot por defecto) y, como mucho, una secundaria.
// El slot `notice` muestra avisos justo encima de las acciones.
// Se desfija automáticamente al abrirse el teclado virtual para no tapar totales ni campos (C3).
const props = withDefaults(
    defineProps<{
        unstickOnKeyboard?: boolean;
    }>(),
    { unstickOnKeyboard: true },
);

const { isKeyboardOpen } = useVirtualKeyboard();
</script>

<template>
    <div
        :data-keyboard-unpinned="props.unstickOnKeyboard && isKeyboardOpen ? 'true' : 'false'"
        :class="[
            'border-t border-line bg-surface px-4 pb-[calc(1.25rem+env(safe-area-inset-bottom))] pt-3',
            props.unstickOnKeyboard && isKeyboardOpen
                ? 'static mt-4 rounded-[20px] border'
                : 'fixed inset-x-0 bottom-0 z-20',
        ]"
    >
        <div class="mx-auto flex w-full max-w-xl flex-col gap-3 md:max-w-3xl lg:max-w-4xl">
            <slot name="notice" />
            <div :class="['grid gap-2.5', $slots.secondary ? 'grid-cols-2' : 'grid-cols-1']">
                <slot name="secondary" />
                <slot />
            </div>
        </div>
    </div>
</template>

<style>
:root {
    scroll-padding-bottom: calc(7.5rem + env(safe-area-inset-bottom, 0px));
}
</style>
