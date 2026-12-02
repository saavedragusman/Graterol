<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppButton from '../../components/AppButton.vue';
import AppHeader from '../../components/AppHeader.vue';
import AppInput from '../../components/AppInput.vue';
import AppNotice from '../../components/AppNotice.vue';
import ListRow from '../../components/ListRow.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { formatKg, normalizeDecimal } from '../../lib/format';

interface Product {
    name: string;
}

interface Batch {
    id: number;
    code: string;
    product: Product;
}

interface Butcher {
    name: string;
}

interface OpenOrder {
    id: number;
    code: string;
    batch: Batch;
    butcher: Butcher;
    input_weight_kg: string;
}

interface AvailableBatch {
    id: number;
    code: string;
    product_name: string;
    available_weight_kg: string;
}

defineProps<{ openOrders: OpenOrder[]; availableBatches: AvailableBatch[] }>();

const page = usePage<{ errors?: Record<string, string>; flash?: { status?: string | null } }>();
const errors = computed(() => page.props.errors ?? {});
const flashStatus = computed(() => page.props.flash?.status ?? null);

const inputWeight = reactive<Record<number, string>>({});
const submitting = reactive<Record<number, boolean>>({});
const lastAttemptedBatch = ref<number | null>(null);

function openOrder(batchId: number): void {
    const weight = inputWeight[batchId];
    if (!weight || submitting[batchId]) {
        return;
    }

    submitting[batchId] = true;
    lastAttemptedBatch.value = batchId;

    router.post(
        '/butchery/orders',
        { batch_id: batchId, input_weight_kg: normalizeDecimal(weight) },
        { onFinish: () => { submitting[batchId] = false; } },
    );
}

function batchError(batchId: number): string | undefined {
    if (lastAttemptedBatch.value !== batchId) {
        return undefined;
    }

    return errors.value.input_weight_kg ?? errors.value.batch_id;
}
</script>

<template>
    <div class="flex min-h-screen flex-col bg-canvas text-ink">
        <AppHeader variant="floor" title="Despiece" subtitle="Órdenes y lotes disponibles">
            <template #trailing>
                <a
                    href="/admin"
                    data-testid="dashboard-link"
                    class="inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-surface/15 px-3 py-1 text-xs font-semibold text-surface hover:bg-surface/25"
                >
                    Dashboard
                </a>
            </template>
        </AppHeader>

        <main class="mx-auto flex w-full max-w-xl flex-1 flex-col gap-4 px-4 pb-8 pt-3.5">
            <AppNotice v-if="flashStatus" tone="success">{{ flashStatus }}</AppNotice>

            <section v-if="openOrders.length > 0" class="flex flex-col gap-2">
                <h2 class="mx-0.5 font-display text-[20px] font-bold">Órdenes en proceso</h2>
                <ul class="overflow-hidden rounded-[20px] bg-surface py-1">
                    <li v-for="order in openOrders" :key="order.id" class="border-b border-line-soft last:border-b-0">
                        <ListRow
                            :href="`/butchery/orders/${order.id}`"
                            icon="scale"
                            tone="accent"
                            :title="order.code"
                            :subtitle="`Lote ${order.batch.code} · ${order.batch.product.name} · ${formatKg(order.input_weight_kg)} kg · ${order.butcher.name}`"
                        >
                            <StatusBadge tone="accent">En proceso</StatusBadge>
                        </ListRow>
                    </li>
                </ul>
            </section>

            <section class="flex flex-col gap-2">
                <h2 class="mx-0.5 font-display text-[20px] font-bold">Lotes disponibles</h2>
                <p v-if="availableBatches.length === 0" class="rounded-[20px] bg-surface p-5 text-center text-[14px] text-ink-muted">
                    No hay lotes de materia prima con saldo disponible.
                </p>
                <ul class="flex flex-col gap-3 tabular-nums">
                    <li v-for="batch in availableBatches" :key="batch.id" class="rounded-[20px] bg-surface py-2">
                        <ListRow
                            icon="package"
                            tone="brand"
                            :title="batch.product_name"
                            :subtitle="`Lote ${batch.code} · Disponible ${formatKg(batch.available_weight_kg)} kg`"
                        />
                        <form class="flex items-start gap-3 px-4 pb-2 pt-1" @submit.prevent="openOrder(batch.id)">
                            <AppInput
                                v-model="inputWeight[batch.id]"
                                class="flex-1"
                                label="Kg de entrada"
                                numeric
                                inputmode="decimal"
                                placeholder="0,000"
                                :error="batchError(batch.id)"
                            />
                            <AppButton
                                type="submit"
                                variant="primary"
                                :disabled="!inputWeight[batch.id] || submitting[batch.id]"
                                class="mt-[26px]"
                                @click="openOrder(batch.id)"
                            >
                                {{ submitting[batch.id] ? 'Abriendo…' : 'Abrir orden' }}
                            </AppButton>
                        </form>
                    </li>
                </ul>
            </section>
        </main>
    </div>
</template>
