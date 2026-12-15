<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { getCsrfToken } from '../lib/syncQueue';
import { isNotificationSoundMuted, playNotificationBell, setNotificationSoundMuted } from '../lib/bellSound';
import AppIcon from './AppIcon.vue';
import AppNotice from './AppNotice.vue';
import BottomSheet from './BottomSheet.vue';
import StatusBadge from './StatusBadge.vue';

export interface InboxNotificationItem {
    id: string;
    title: string;
    body: string;
    tone: 'info' | 'warning' | 'danger' | 'success' | string;
    category: string;
    url: string;
    read_at: string | null;
    created_at: string | null;
}

const props = withDefaults(
    defineProps<{
        online?: boolean;
        onDark?: boolean;
        pollMs?: number;
    }>(),
    {
        online: true,
        onDark: false,
        pollMs: 30_000,
    },
);

const sheetOpen = ref(false);
const items = ref<InboxNotificationItem[]>([]);
const unreadCount = ref(0);
const muted = ref(isNotificationSoundMuted());
const initialized = ref(false);

let pollTimer: ReturnType<typeof setInterval> | null = null;
let lifecycleController: AbortController | null = null;
let activeFetchController: AbortController | null = null;

const bellLabel = computed(() =>
    unreadCount.value > 0
        ? `Notificaciones, ${unreadCount.value} sin leer`
        : 'Notificaciones',
);

const badgeText = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)));

function badgeTone(tone: string): 'info' | 'warning' | 'danger' | 'success' {
    if (tone === 'warning' || tone === 'danger' || tone === 'success') {
        return tone;
    }
    return 'info';
}

function badgeLabel(tone: string): string {
    switch (tone) {
        case 'danger':
            return 'Urgente';
        case 'warning':
            return 'Atención';
        case 'success':
            return 'Listo';
        default:
            return 'Informativa';
    }
}

function formatRelativeTime(iso: string | null): string {
    if (!iso) {
        return '';
    }
    const diffMs = Date.now() - new Date(iso).getTime();
    if (Number.isNaN(diffMs) || diffMs < 60_000) {
        return 'ahora';
    }
    const mins = Math.floor(diffMs / 60_000);
    if (mins < 60) {
        return `hace ${mins} min`;
    }
    const hours = Math.floor(mins / 60);
    if (hours < 24) {
        return `hace ${hours} h`;
    }
    const days = Math.floor(hours / 24);
    return days === 1 ? 'hace 1 día' : `hace ${days} días`;
}

async function fetchInbox(): Promise<void> {
    if (!props.online || typeof fetch !== 'function') {
        return;
    }
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
        return;
    }

    activeFetchController?.abort();
    const controller = new AbortController();
    activeFetchController = controller;

    try {
        const res = await fetch('/notifications', {
            credentials: 'same-origin',
            signal: controller.signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        if (!res.ok) {
            return;
        }
        const data = (await res.json()) as {
            unread_count?: number;
            items?: InboxNotificationItem[];
        };
        if (!Array.isArray(data.items) || typeof data.unread_count !== 'number') {
            return;
        }

        const previousUnread = unreadCount.value;
        items.value = data.items;
        unreadCount.value = data.unread_count;

        if (initialized.value && data.unread_count > previousUnread && !muted.value) {
            playNotificationBell();
        }
        initialized.value = true;
    } catch {
        // Silencioso ante abort, fallo de red o sesión expirada (C5: no altera estado del POS).
    } finally {
        if (activeFetchController === controller) {
            activeFetchController = null;
        }
    }
}

function toggleMute(): void {
    muted.value = !muted.value;
    setNotificationSoundMuted(muted.value);
}

async function markAllRead(): Promise<void> {
    if (!props.online || unreadCount.value === 0) {
        return;
    }
    try {
        const res = await fetch('/notifications/read-all', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        if (!res.ok) {
            return;
        }
        const nowIso = new Date().toISOString();
        items.value = items.value.map((item) => ({
            ...item,
            read_at: item.read_at ?? nowIso,
        }));
        unreadCount.value = 0;
    } catch {
        // Mantiene estado local intacto si falla la red.
    }
}

async function openNotification(item: InboxNotificationItem): Promise<void> {
    if (!props.online) {
        return;
    }

    if (!item.read_at) {
        try {
            const res = await fetch(`/notifications/${encodeURIComponent(item.id)}/read`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (res.ok) {
                const body = (await res.json()) as { unread_count?: number };
                item.read_at = new Date().toISOString();
                if (typeof body.unread_count === 'number') {
                    unreadCount.value = body.unread_count;
                } else if (unreadCount.value > 0) {
                    unreadCount.value -= 1;
                }
            }
        } catch {
            // Navega igualmente si falla el marcado puntual.
        }
    }

    sheetOpen.value = false;
    if (typeof window !== 'undefined' && item.url) {
        window.location.assign(item.url);
    }
}

function openSheet(): void {
    sheetOpen.value = true;
    if (props.online) {
        void fetchInbox();
    }
}

watch(
    () => props.online,
    (isOnline) => {
        if (isOnline) {
            void fetchInbox();
        }
    },
);

onMounted(() => {
    lifecycleController = new AbortController();
    const { signal } = lifecycleController;

    if (typeof document !== 'undefined') {
        document.addEventListener(
            'visibilitychange',
            () => {
                if (document.visibilityState === 'visible' && props.online) {
                    void fetchInbox();
                }
            },
            { signal },
        );
    }

    if (props.online) {
        void fetchInbox();
    }

    if (props.pollMs > 0) {
        pollTimer = setInterval(() => {
            if (props.online) {
                void fetchInbox();
            }
        }, props.pollMs);
    }
});

onUnmounted(() => {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
    lifecycleController?.abort();
    lifecycleController = null;
    activeFetchController?.abort();
    activeFetchController = null;
});
</script>

<template>
    <div class="inline-flex shrink-0 items-center">
        <button
            type="button"
            data-testid="notifications-bell"
            :aria-label="bellLabel"
            :class="[
                'relative inline-flex h-12 w-12 shrink-0 cursor-pointer items-center justify-center rounded-full transition-colors focus-visible:outline-2 focus-visible:outline-offset-2',
                onDark
                    ? 'bg-surface/15 text-surface outline-surface hover:bg-surface/25 active:bg-surface/30'
                    : 'bg-canvas text-ink outline-brand hover:bg-line-soft active:bg-line',
            ]"
            @click="openSheet"
        >
            <AppIcon name="bell" :size="20" />
            <span
                v-if="unreadCount > 0"
                data-testid="notifications-badge"
                :class="[
                    'absolute -top-0.5 -right-0.5 inline-flex min-h-5 min-w-5 items-center justify-center rounded-full px-1 text-[11px] font-bold leading-none tabular-nums shadow-sm',
                    onDark ? 'bg-accent text-on-accent' : 'bg-brand text-surface',
                ]"
            >
                {{ badgeText }}
            </span>
        </button>

        <BottomSheet v-model:open="sheetOpen" title="Notificaciones">
            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft pb-3">
                    <button
                        type="button"
                        data-testid="notifications-sound-toggle"
                        :aria-pressed="muted ? 'true' : 'false'"
                        :aria-label="muted ? 'Activar sonido de campanita' : 'Silenciar sonido de campanita'"
                        class="inline-flex min-h-12 items-center gap-2 rounded-[12px] bg-canvas px-3.5 text-sm font-semibold text-ink transition-colors hover:bg-line-soft"
                        @click="toggleMute"
                    >
                        <AppIcon :name="muted ? 'volume-x' : 'volume-2'" :size="18" />
                        <span>{{ muted ? 'Sonido silenciado' : 'Sonido activo' }}</span>
                    </button>

                    <button
                        type="button"
                        data-testid="notifications-mark-all"
                        :disabled="!online || unreadCount === 0"
                        class="inline-flex min-h-12 items-center rounded-[12px] px-3.5 text-sm font-bold text-brand transition-colors hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-45"
                        @click="markAllRead"
                    >
                        Marcar todas como leídas
                    </button>
                </div>

                <AppNotice v-if="!online" tone="warning" data-testid="notifications-offline-notice">
                    Sin conexión: puedes revisar las alertas cargadas, pero abrir su detalle requiere conexión.
                </AppNotice>

                <ul v-if="items.length > 0" class="space-y-2">
                    <li v-for="item in items" :key="item.id">
                        <button
                            type="button"
                            data-testid="notification-item"
                            :disabled="!online"
                            :class="[
                                'flex min-h-12 w-full flex-col gap-1.5 rounded-[16px] border p-3.5 text-left transition-colors',
                                item.read_at
                                    ? 'border-line-soft bg-surface text-ink-muted'
                                    : 'border-brand/30 bg-brand-soft/35 text-ink hover:bg-brand-soft/55',
                                !online && 'cursor-not-allowed opacity-75',
                            ]"
                            @click="openNotification(item)"
                        >
                            <div class="flex w-full items-center justify-between gap-2">
                                <StatusBadge :tone="badgeTone(item.tone)">
                                    {{ badgeLabel(item.tone) }}
                                </StatusBadge>
                                <span class="text-xs text-ink-muted tabular-nums">
                                    {{ formatRelativeTime(item.created_at) }}
                                </span>
                            </div>

                            <div class="flex items-start justify-between gap-2">
                                <p class="text-sm font-bold leading-snug text-ink">{{ item.title }}</p>
                                <span
                                    v-if="!item.read_at"
                                    aria-hidden="true"
                                    class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-brand"
                                />
                            </div>

                            <p v-if="item.body" class="text-xs leading-relaxed text-ink-muted">
                                {{ item.body }}
                            </p>
                        </button>
                    </li>
                </ul>

                <p
                    v-else
                    data-testid="notifications-empty"
                    class="rounded-[16px] bg-canvas px-4 py-8 text-center text-sm text-ink-muted"
                >
                    No tienes notificaciones operativas pendientes.
                </p>
            </div>
        </BottomSheet>
    </div>
</template>
