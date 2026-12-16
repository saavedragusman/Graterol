<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppButton from '../../components/AppButton.vue';
import AppHeader from '../../components/AppHeader.vue';
import AppInput from '../../components/AppInput.vue';
import AppNotice from '../../components/AppNotice.vue';
import ListRow from '../../components/ListRow.vue';
import StickyActionBar from '../../components/StickyActionBar.vue';
import { formatKg, normalizeDecimal } from '../../lib/format';

interface Product {
    name: string;
}

interface PurchaseLine {
    id: number;
    product: Product;
    invoiced_weight_kg: string;
    invoiced_pieces: number | null;
}

interface Supplier {
    name: string;
}

interface Purchase {
    id: number;
    supplier: Supplier;
    supplier_invoice_number: string;
    lines: PurchaseLine[];
}

const props = defineProps<{ purchase: Purchase }>();

const page = usePage<{ errors?: Record<string, string> }>();
const errors = computed(() => page.props.errors ?? {});
const generalError = computed(() => {
    if (errors.value.lines) {
        return errors.value.lines;
    }

    const entry = Object.entries(errors.value).find(([key]) => !/^lines\.\d+\./.test(key));

    return entry?.[1];
});

const weighed = reactive<Record<number, { received_weight_kg: string; received_pieces: string; expires_on: string }>>(
    Object.fromEntries(
        props.purchase.lines.map((line) => [
            line.id,
            { received_weight_kg: '', received_pieces: line.invoiced_pieces !== null ? String(line.invoiced_pieces) : '', expires_on: '' },
        ]),
    ),
);

// BR-06: toda recepción se pesa; no se confirma hasta que todas las líneas tengan peso.
const allWeighed = computed(() =>
    props.purchase.lines.every((line) => weighed[line.id].received_weight_kg.trim() !== ''),
);

const submitting = ref(false);

function confirm(): void {
    if (!allWeighed.value || submitting.value) {
        return;
    }

    submitting.value = true;

    router.post(
        `/purchasing/receipts/${props.purchase.id}/confirm`,
        {
            lines: props.purchase.lines.map((line) => ({
                id: line.id,
                received_weight_kg: normalizeDecimal(weighed[line.id].received_weight_kg),
                received_pieces: weighed[line.id].received_pieces === '' ? null : Number(weighed[line.id].received_pieces),
                // DEC-12: «Vence» es opcional; vacío viaja como null.
                expires_on: weighed[line.id].expires_on === '' ? null : weighed[line.id].expires_on,
            })),
        },
        {
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="flex min-h-screen flex-col bg-canvas text-ink">
        <AppHeader
            variant="floor"
            :title="purchase.supplier.name"
            :subtitle="`Factura ${purchase.supplier_invoice_number}`"
            back-href="/purchasing/receipts"
        />

        <form class="flex flex-1 flex-col" @submit.prevent="confirm">
            <main
                :class="[
                    'mx-auto flex w-full max-w-xl flex-1 flex-col gap-3 px-4 pt-3.5 tabular-nums md:max-w-3xl lg:max-w-4xl',
                    generalError ? 'pb-48' : 'pb-32',
                ]"
            >
                <section
                    v-for="(line, index) in purchase.lines"
                    :key="line.id"
                    class="rounded-[20px] bg-surface py-2 [contain-intrinsic-size:auto_188px] [content-visibility:auto]"
                >
                    <ListRow
                        icon="package"
                        tone="brand"
                        :title="line.product.name"
                        :subtitle="`Facturado: ${formatKg(line.invoiced_weight_kg)} kg`"
                    />
                    <div
                        :class="[
                            'grid grid-cols-1 gap-3 px-4 pb-2 pt-1 sm:grid-cols-2',
                            line.invoiced_pieces !== null ? 'md:grid-cols-3' : 'md:grid-cols-2',
                        ]"
                    >
                        <AppInput
                            v-model="weighed[line.id].received_weight_kg"
                            label="Kg recibidos"
                            numeric
                            inputmode="decimal"
                            enterkeyhint="next"
                            placeholder="0,00"
                            :error="errors[`lines.${index}.received_weight_kg`]"
                        />
                        <AppInput
                            v-if="line.invoiced_pieces !== null"
                            v-model="weighed[line.id].received_pieces"
                            label="Piezas"
                            type="text"
                            numeric
                            inputmode="numeric"
                            pattern="[0-9]*"
                            enterkeyhint="next"
                            :error="errors[`lines.${index}.received_pieces`]"
                        />
                        <AppInput
                            v-model="weighed[line.id].expires_on"
                            label="Vence (opcional)"
                            type="date"
                            :error="errors[`lines.${index}.expires_on`]"
                        />
                    </div>
                </section>
            </main>

            <StickyActionBar>
                <template v-if="generalError" #notice>
                    <AppNotice tone="error">{{ generalError }}</AppNotice>
                </template>
                <AppButton type="submit" variant="accent" size="lg" :disabled="!allWeighed || submitting">
                    {{ submitting ? 'Confirmando…' : 'Confirmar recepción' }}
                </AppButton>
            </StickyActionBar>
        </form>
    </div>
</template>
