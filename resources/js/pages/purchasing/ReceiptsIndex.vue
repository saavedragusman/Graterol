<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AppHeader from '../../components/AppHeader.vue';
import AppNotice from '../../components/AppNotice.vue';
import ListRow from '../../components/ListRow.vue';
import NotificationsBell from '../../components/NotificationsBell.vue';
import PushNotificationsButton from '../../components/PushNotificationsButton.vue';

interface Supplier {
    name: string;
}

interface Purchase {
    id: number;
    supplier: Supplier;
    supplier_invoice_number: string;
    lines_count: number;
}

defineProps<{ purchases: Purchase[] }>();

const page = usePage<{ flash?: { status?: string | null } }>();
const flashStatus = computed(() => page.props.flash?.status ?? null);
</script>

<template>
    <div class="flex min-h-screen flex-col bg-canvas text-ink">
        <AppHeader variant="floor" title="Recepciones pendientes" subtitle="Compras listas para pesar y recibir.">
            <template #trailing>
                <div class="flex flex-wrap items-center gap-2">
                    <PushNotificationsButton />
                    <NotificationsBell on-dark />
                    <a
                        href="/admin"
                        data-testid="dashboard-link"
                        class="inline-flex min-h-12 shrink-0 items-center rounded-full bg-surface/15 px-3.5 py-1 text-xs font-semibold text-surface hover:bg-surface/25"
                    >
                        Dashboard
                    </a>
                </div>
            </template>
        </AppHeader>

        <main class="mx-auto flex w-full max-w-xl flex-1 flex-col gap-3 px-4 pb-8 pt-3.5 md:max-w-3xl lg:max-w-4xl">
            <AppNotice v-if="flashStatus" tone="success">{{ flashStatus }}</AppNotice>

            <p v-if="purchases.length === 0" class="rounded-[20px] bg-surface p-6 text-center text-[14px] text-ink-muted">
                No hay compras pendientes de recepción.
            </p>

            <ul v-else class="overflow-hidden rounded-[20px] bg-surface py-1">
                <li v-for="purchase in purchases" :key="purchase.id" class="border-b border-line-soft last:border-b-0">
                    <ListRow
                        :href="`/purchasing/receipts/${purchase.id}`"
                        icon="truck"
                        tone="info"
                        :title="purchase.supplier.name"
                        :subtitle="`Factura ${purchase.supplier_invoice_number} · ${purchase.lines_count} ${purchase.lines_count === 1 ? 'línea' : 'líneas'}`"
                    />
                </li>
            </ul>
        </main>
    </div>
</template>
