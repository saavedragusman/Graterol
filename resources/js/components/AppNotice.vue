<script setup lang="ts">
import { computed } from 'vue';
import AppIcon, { type IconName } from './AppIcon.vue';

type NoticeTone = 'warning' | 'error' | 'success' | 'info';

const props = withDefaults(defineProps<{ tone?: NoticeTone }>(), { tone: 'warning' });

const toneClass: Record<NoticeTone, string> = {
    warning: 'bg-warning-soft text-warning',
    error: 'bg-brand-soft text-brand',
    success: 'bg-success-soft text-success',
    info: 'bg-info-soft text-info',
};

const toneIcon: Record<NoticeTone, IconName> = {
    warning: 'alert-triangle',
    error: 'alert-triangle',
    success: 'check',
    info: 'info',
};

const isAssertive = computed(() => props.tone === 'error' || props.tone === 'warning');
</script>

<template>
    <div
        :role="isAssertive ? 'alert' : 'status'"
        :aria-live="isAssertive ? undefined : 'polite'"
        :class="['flex items-start gap-2.5 rounded-[14px] px-3.5 py-3 text-[14px] font-semibold', toneClass[tone]]"
    >
        <AppIcon :name="toneIcon[tone]" :size="20" />
        <p><slot /></p>
    </div>
</template>
