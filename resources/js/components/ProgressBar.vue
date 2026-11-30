<script setup lang="ts">
import { computed } from 'vue';

// Barra segmentada. `label` es obligatorio: dice los valores a quien no ve la barra (design.md §3).
export type ProgressTone = 'brand' | 'brand-strong' | 'accent' | 'success' | 'neutral';

export interface Segment {
    percent: number;
    tone: ProgressTone;
}

const props = defineProps<{ segments: Segment[]; label: string }>();

const toneClass: Record<ProgressTone, string> = {
    brand: 'bg-brand',
    'brand-strong': 'bg-brand-strong',
    accent: 'bg-accent',
    success: 'bg-success',
    neutral: 'bg-chart-neutral',
};

// Se omiten segmentos sin ancho positivo para evitar huecos fantasma de `gap-0.5`.
const visibleSegments = computed(() => props.segments.filter((segment) => segment.percent > 0));

function clamp(percent: number): number {
    return Math.min(100, Math.max(0, percent));
}
</script>

<template>
    <div role="img" :aria-label="label" class="flex h-2.5 gap-0.5 overflow-hidden rounded-full bg-canvas">
        <div
            v-for="(segment, index) in visibleSegments"
            :key="index"
            :class="['h-full', toneClass[segment.tone]]"
            :style="{ width: `${clamp(segment.percent)}%` }"
        />
    </div>
</template>
