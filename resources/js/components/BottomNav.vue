<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useVirtualKeyboard } from '../lib/useVirtualKeyboard';
import AppIcon, { type IconName } from './AppIcon.vue';

// Barra de navegación inferior móvil con botón central «Vender» elevado (docs/design.md §3, m-inicio.html).
export interface BottomNavItem {
    key: string;
    label: string;
    icon: IconName;
    href?: string;
    elevated?: boolean;
    badge?: number | string | null;
    disabled?: boolean;
}

withDefaults(
    defineProps<{
        items: BottomNavItem[];
        activeKey: string;
        ariaLabel?: string;
    }>(),
    {
        ariaLabel: 'Navegación principal',
    },
);

const emit = defineEmits<{ select: [key: string] }>();
const { isKeyboardOpen } = useVirtualKeyboard();

function onSelect(item: BottomNavItem): void {
    if (item.disabled) {
        return;
    }

    emit('select', item.key);
}
</script>

<template>
    <nav
        v-show="!isKeyboardOpen"
        :aria-label="ariaLabel"
        :data-keyboard-hidden="isKeyboardOpen ? 'true' : 'false'"
        class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-surface px-1.5 pt-1.5 pb-[calc(0.5rem+env(safe-area-inset-bottom))]"
    >
        <div class="mx-auto grid w-full max-w-xl grid-flow-col auto-cols-fr items-end">
            <template v-for="item in items" :key="item.key">
                <Link
                    v-if="item.href && !item.disabled"
                    :href="item.href"
                    :data-nav-key="item.key"
                    :data-elevated="item.elevated ? 'true' : 'false'"
                    :aria-current="activeKey === item.key ? 'page' : undefined"
                    :class="[
                        'relative flex min-h-[48px] flex-col items-center justify-center gap-1 rounded-[12px] px-1 text-[12px] leading-tight transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                        item.elevated
                            ? 'font-bold text-ink'
                            : activeKey === item.key
                              ? 'font-bold text-brand'
                              : 'font-semibold text-ink-muted hover:text-ink',
                    ]"
                >
                    <span
                        v-if="item.elevated"
                        data-elevated-pill
                        class="-mt-7 flex h-[60px] w-[60px] items-center justify-center rounded-[20px] bg-accent text-on-accent shadow-md transition-transform active:scale-95"
                    >
                        <AppIcon :name="item.icon" :size="26" />
                    </span>
                    <AppIcon v-else :name="item.icon" :size="22" />

                    <span class="truncate">{{ item.label }}</span>

                    <span
                        v-if="item.badge !== undefined && item.badge !== null && item.badge !== 0 && item.badge !== ''"
                        data-nav-badge
                        class="absolute top-0 right-1/2 translate-x-5 rounded-full bg-brand px-1.5 py-0.5 text-[10px] font-bold leading-none text-surface tabular-nums"
                    >
                        {{ item.badge }}
                    </span>
                </Link>

                <button
                    v-else
                    type="button"
                    :disabled="item.disabled"
                    :data-nav-key="item.key"
                    :data-elevated="item.elevated ? 'true' : 'false'"
                    :aria-current="activeKey === item.key ? 'page' : undefined"
                    :class="[
                        'relative flex min-h-[48px] cursor-pointer flex-col items-center justify-center gap-1 rounded-[12px] px-1 text-[12px] leading-tight transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:cursor-not-allowed disabled:opacity-45',
                        item.elevated
                            ? 'font-bold text-ink'
                            : activeKey === item.key
                              ? 'font-bold text-brand'
                              : 'font-semibold text-ink-muted hover:text-ink',
                    ]"
                    @click="onSelect(item)"
                >
                    <span
                        v-if="item.elevated"
                        data-elevated-pill
                        class="-mt-7 flex h-[60px] w-[60px] items-center justify-center rounded-[20px] bg-accent text-on-accent shadow-md transition-transform active:scale-95"
                    >
                        <AppIcon :name="item.icon" :size="26" />
                    </span>
                    <AppIcon v-else :name="item.icon" :size="22" />

                    <span class="truncate">{{ item.label }}</span>

                    <span
                        v-if="item.badge !== undefined && item.badge !== null && item.badge !== 0 && item.badge !== ''"
                        data-nav-badge
                        class="absolute top-0 right-1/2 translate-x-5 rounded-full bg-brand px-1.5 py-0.5 text-[10px] font-bold leading-none text-surface tabular-nums"
                    >
                        {{ item.badge }}
                    </span>
                </button>
            </template>
        </div>
    </nav>
</template>
