<script setup lang="ts">
// BR-11: dentro del umbral -> success; por encima -> warning con ícono de alerta.
// El umbral llega por prop (configuración), nunca fijo.
import { computed } from 'vue';
import { isAboveThreshold } from '../lib/deviation';
import { formatPoints } from '../lib/format';
import AppIcon from './AppIcon.vue';

const props = defineProps<{ deviation: string | null; threshold: string | number }>();

const above = computed(() => isAboveThreshold(props.deviation, props.threshold));
</script>

<template>
    <span
        v-if="deviation !== null"
        :role="above ? 'status' : undefined"
        :aria-live="above ? 'polite' : undefined"
        :data-tone="above ? 'warning' : 'success'"
        :class="['inline-flex items-center gap-1 text-[14px] font-bold tabular-nums', above ? 'text-warning' : 'text-success']"
    >
        <AppIcon v-if="above" name="alert-triangle" :size="16" />
        {{ formatPoints(deviation) }}<span v-if="above" class="sr-only"> (fuera de umbral)</span>
    </span>
</template>
