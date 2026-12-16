<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppIcon, { type IconName } from './AppIcon.vue';

// Estado visible de conexión y cola offline (docs/design.md §3 y §4, BR-26).
export type SyncConnectionStatus = 'online' | 'offline' | 'syncing' | 'synced';

const props = withDefaults(
    defineProps<{
        variant?: 'banner' | 'chip';
        status: SyncConnectionStatus;
        pendingCount?: number;
        onDark?: boolean;
        autoHideMs?: number;
    }>(),
    {
        variant: 'banner',
        pendingCount: 0,
        onDark: false,
        autoHideMs: 3000,
    },
);

const syncedVisible = ref(props.status === 'synced');
let hideTimer: ReturnType<typeof setTimeout> | null = null;

function clearHideTimer(): void {
    if (hideTimer !== null) {
        clearTimeout(hideTimer);
        hideTimer = null;
    }
}

watch(
    () => props.status,
    (nextStatus) => {
        clearHideTimer();

        if (nextStatus === 'synced') {
            syncedVisible.value = true;
            if (props.autoHideMs > 0) {
                hideTimer = setTimeout(() => {
                    syncedVisible.value = false;
                }, props.autoHideMs);
            }
        } else {
            syncedVisible.value = false;
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    clearHideTimer();
});

function pluralSales(count: number): string {
    return count === 1 ? '1 venta' : `${count} ventas`;
}

const bannerVisible = computed(() => {
    if (props.status === 'offline' || props.status === 'syncing') {
        return true;
    }

    if (props.status === 'synced') {
        return syncedVisible.value;
    }

    return props.pendingCount > 0;
});

const bannerToneClass = computed(() => {
    if (props.status === 'offline') {
        return 'bg-warning-soft text-warning';
    }

    if (props.status === 'synced') {
        return 'bg-success-soft text-success';
    }

    return 'bg-info-soft text-info';
});

const bannerIcon = computed<IconName>(() => {
    if (props.status === 'offline') {
        return 'wifi-off';
    }

    if (props.status === 'synced') {
        return 'check';
    }

    return 'refresh-cw';
});

const bannerMessage = computed(() => {
    if (props.status === 'offline') {
        return `Sin conexión · ${pluralSales(props.pendingCount)} en cola`;
    }

    if (props.status === 'syncing') {
        return `Sincronizando ${pluralSales(props.pendingCount)}…`;
    }

    if (props.status === 'synced') {
        return 'Todo sincronizado';
    }

    if (props.pendingCount > 0) {
        return `${pluralSales(props.pendingCount)} ${props.pendingCount === 1 ? 'pendiente' : 'pendientes'} por sincronizar`;
    }

    return '';
});

const chipDotClass = computed(() => {
    if (props.status === 'offline') {
        return 'bg-warning';
    }

    if (props.status === 'syncing') {
        return 'bg-info animate-pulse';
    }

    return 'bg-success';
});

const chipLabel = computed(() => {
    if (props.status === 'offline') {
        return props.pendingCount > 0 ? `Sin conexión · ${props.pendingCount}` : 'Sin conexión';
    }

    if (props.status === 'syncing') {
        return 'Sincronizando…';
    }

    if (props.status === 'synced') {
        return 'Sincronizado';
    }

    return props.pendingCount > 0 ? `En línea · ${props.pendingCount} en cola` : 'En línea';
});
</script>

<template>
    <div
        v-if="variant === 'chip'"
        role="status"
        aria-live="polite"
        data-sync-variant="chip"
        :data-sync-status="status"
        :class="[
            'inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-[12px] font-semibold tabular-nums',
            onDark ? 'bg-surface/15 text-surface' : 'bg-canvas text-ink',
        ]"
    >
        <span data-sync-dot aria-hidden="true" :class="['h-2 w-2 shrink-0 rounded-full', chipDotClass]" />
        <span>{{ chipLabel }}</span>
    </div>

    <div v-else role="status" aria-live="polite" data-sync-variant="banner" :data-sync-status="status">
        <div
            v-if="bannerVisible"
            data-sync-banner-content
            :class="[
                'fixed inset-x-0 top-0 z-40 flex items-center justify-between gap-2.5 px-4 py-2.5 text-[13px] font-semibold tabular-nums shadow-md',
                bannerToneClass,
            ]"
        >
            <div class="flex min-w-0 items-center gap-2">
                <AppIcon
                    :name="bannerIcon"
                    :size="18"
                    :class="status === 'syncing' ? 'animate-spin' : undefined"
                />
                <span class="truncate">{{ bannerMessage }}</span>
            </div>
            <slot name="action" />
        </div>
    </div>
</template>
