<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';

defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        label: string;
        error?: string;
        warning?: string;
        // Pesos y cantidades: alineado a la derecha, cifras tabulares.
        numeric?: boolean;
        inputmode?: 'decimal' | 'numeric' | 'text';
        type?: string;
    }>(),
    { numeric: false, inputmode: 'text', type: 'text' },
);

const model = defineModel<string>({ default: '' });
const id = useId();
const attrs = useAttrs();
// La clase del padre (ancho, flex) va a la raíz; el resto de atributos, al campo.
const inputAttrs = computed(() => {
    const { class: _class, ...rest } = attrs;

    return rest;
});

const describedBy = computed(() => {
    const ids: string[] = [];
    if (props.error) {
        ids.push(`${id}-error`);
    }
    if (props.warning) {
        ids.push(`${id}-warning`);
    }

    return ids.length > 0 ? ids.join(' ') : undefined;
});
</script>

<template>
    <div :class="['flex flex-col gap-1', attrs.class]">
        <label :for="id" class="text-[14px] font-semibold leading-5 text-ink">{{ label }}</label>
        <input
            :id="id"
            v-model="model"
            v-bind="inputAttrs"
            :type="type"
            :inputmode="inputmode"
            :aria-invalid="error ? 'true' : undefined"
            :aria-describedby="describedBy"
            :class="[
                'h-[52px] w-full rounded-[14px] border-2 bg-surface px-3 text-ink placeholder:text-ink-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/25 disabled:cursor-not-allowed disabled:bg-canvas disabled:text-ink-muted',
                error ? 'border-brand' : warning ? 'border-warning' : 'border-line',
                numeric ? 'text-right text-[18px] font-bold tabular-nums' : 'text-[16px]',
            ]"
        >
        <p v-if="error" :id="`${id}-error`" role="alert" class="text-[14px] font-semibold text-brand">{{ error }}</p>
        <p v-if="warning" :id="`${id}-warning`" class="text-[13px] font-semibold text-warning">{{ warning }}</p>
    </div>
</template>
