<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import {
    getCurrentPushSubscription,
    isWebPushSupported,
    subscribeToWebPush,
    unsubscribeFromWebPush,
} from '../lib/webPush';

type PushState = 'idle' | 'loading' | 'subscribed' | 'denied' | 'insecure';

const page = usePage<{
    auth?: { user?: { permissions?: string[] } | null };
    webPush?: { vapidPublicKey?: string | null };
}>();

const canReceive = computed(() => page.props.auth?.user?.permissions?.includes('purchases.receive') ?? false);
const vapidPublicKey = computed(() => page.props.webPush?.vapidPublicKey ?? null);
const isVisible = computed(() => canReceive.value && Boolean(vapidPublicKey.value));

const state = ref<PushState>('idle');

onMounted(async () => {
    if (!isVisible.value) {
        return;
    }

    if (typeof window !== 'undefined' && !window.isSecureContext) {
        state.value = 'insecure';
        return;
    }

    if (!isWebPushSupported()) {
        return;
    }

    if (Notification.permission === 'denied') {
        state.value = 'denied';
        return;
    }

    try {
        const current = await getCurrentPushSubscription();
        state.value = current ? 'subscribed' : 'idle';
    } catch {
        state.value = 'idle';
    }
});

const label = computed(() => {
    switch (state.value) {
        case 'loading':
            return 'Activando…';
        case 'subscribed':
            return 'Avisos activos';
        case 'denied':
            return 'Avisos bloqueados';
        case 'insecure':
            return 'Requiere HTTPS';
        default:
            return 'Activar avisos';
    }
});

async function toggle(): Promise<void> {
    if (state.value === 'loading' || state.value === 'denied' || state.value === 'insecure' || !vapidPublicKey.value) {
        return;
    }

    if (state.value === 'subscribed') {
        state.value = 'loading';
        try {
            await unsubscribeFromWebPush();
            state.value = 'idle';
        } catch {
            state.value = 'subscribed';
        }
        return;
    }

    state.value = 'loading';
    try {
        const result = await subscribeToWebPush(vapidPublicKey.value);
        if (result === 'subscribed') {
            state.value = 'subscribed';
        } else if (result === 'denied') {
            state.value = 'denied';
        } else {
            state.value = 'idle';
        }
    } catch {
        state.value = 'idle';
    }
}
</script>

<template>
    <button
        v-if="isVisible"
        type="button"
        data-testid="push-toggle-button"
        :disabled="state === 'loading' || state === 'denied' || state === 'insecure'"
        :title="state === 'insecure' ? 'Las notificaciones push requieren HTTPS' : undefined"
        :class="[
            'inline-flex min-h-[36px] shrink-0 items-center rounded-full px-3 py-1 text-xs font-semibold transition-colors',
            state === 'subscribed'
                ? 'bg-accent text-on-accent'
                : 'bg-surface/15 text-surface hover:bg-surface/25',
            (state === 'denied' || state === 'insecure') && 'cursor-not-allowed opacity-65',
        ]"
        @click="toggle"
    >
        {{ label }}
    </button>
</template>
