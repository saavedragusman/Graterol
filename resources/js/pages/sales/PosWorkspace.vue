<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import AppIcon from '@/components/AppIcon.vue';
import AppInput from '@/components/AppInput.vue';
import AppNotice from '@/components/AppNotice.vue';
import BottomNav, { type BottomNavItem } from '@/components/BottomNav.vue';
import BottomSheet from '@/components/BottomSheet.vue';
import NotificationsBell from '@/components/NotificationsBell.vue';
import NumericKeypad from '@/components/NumericKeypad.vue';
import PaymentMethodTile from '@/components/PaymentMethodTile.vue';
import ProductTile from '@/components/ProductTile.vue';
import ProgressBar from '@/components/ProgressBar.vue';
import SegmentedControl from '@/components/SegmentedControl.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import StickyActionBar from '@/components/StickyActionBar.vue';
import SyncStatus, { type SyncState } from '@/components/SyncStatus.vue';
import TaxBadge from '@/components/TaxBadge.vue';
import WeightDisplay from '@/components/WeightDisplay.vue';
import { evaluateExchangeRateFreshness } from '@/lib/exchangeRateFreshness';
import { formatKg, formatMoney, formatShortDate, formatTime, normalizeDecimal } from '@/lib/format';
import { clonePlain, offlineDb } from '@/lib/offlineDb';
import {
    calculateProvisionalSale,
    formatScaled,
    parseScaled,
    type ClientCalculatedSale,
    type ClientSaleNotQuotable,
} from '@/lib/posCalculator';
import type {
    CreditOverridePayload,
    CurrencyCode,
    CustomerTypeCode,
    OfflineQueueItem,
    PaymentConditionCode,
    PendingOfflineSalePayload,
    PosBootstrapSnapshot,
    PosCustomer,
    PosCustomerReceivables,
    PosExpectedRow,
    PosPaymentMethod,
    PosProduct,
    PosSaleDto,
    PriceListCode,
} from '@/lib/posTypes';
import { parseScaleBarcode } from '@/lib/scaleBarcode';
import {
    createSyncManager,
    generateClientUuid,
    getCsrfToken,
    isNetworkOrTimeoutError,
    SyncHttpError,
} from '@/lib/syncQueue';
import SaleReceipt from '@/pages/sales/SaleReceipt.vue';

/**
 * M5 (BR-18 a BR-26): Shell único del POS PWA.
 * Toda la operación de venta, pesaje/EAN-13, cobro mixto, vuelto, recibo visual y cola offline
 * vive dentro de esta vista para operar sin red sin disparar navegaciones Inertia (BR-26).
 */
const props = defineProps<{
    bootstrap: PosBootstrapSnapshot;
    auth?: {
        user?: {
            id: number;
            name: string;
            permissions?: string[];
        } | null;
    };
}>();

interface CartLine {
    key: string;
    productId: number;
    quantity: string;
    scaleBarcode: string | null;
}

interface DraftPayment {
    id: string;
    paymentMethodId: number;
    amount: string;
    reference: string;
}

type ActiveView = 'sell' | 'checkout' | 'receipt' | 'history' | 'cash';
type CategoryFilter = 'all' | 'natural_meat' | 'charcuteria' | 'other';

const initialSnapshot = clonePlain(props.bootstrap);
const snapshot = ref<PosBootstrapSnapshot>(initialSnapshot);
// Colecciones que crecen durante la jornada (C6): shallowRef evita envolver cientos de ítems en Proxies profundos.
const sessionSales = shallowRef<PosSaleDto[]>(initialSnapshot.session_sales);
const customersList = shallowRef<PosCustomer[]>(initialSnapshot.customers);

function applySnapshotState(next: PosBootstrapSnapshot): void {
    snapshot.value = next;
    sessionSales.value = next.session_sales;
    customersList.value = next.customers;
}

function buildPersistableSnapshot(): PosBootstrapSnapshot {
    return {
        ...snapshot.value,
        session_sales: sessionSales.value,
        customers: customersList.value,
    };
}
const activeView = ref<ActiveView>('sell');
const isOnline = ref<boolean>(typeof navigator !== 'undefined' ? navigator.onLine : true);
const syncState = ref<SyncState>(isOnline.value ? 'online' : 'offline');
const pendingQueue = ref<OfflineQueueItem[]>([]);
const syncManager = createSyncManager(offlineDb);

// Banner / mensajes operativos.
const feedbackNotice = ref<{ tone: 'success' | 'warning' | 'error' | 'info'; message: string } | null>(null);
const submitting = ref(false);

// Catálogo y carrito.
const searchQuery = ref('');
const categoryFilter = ref<CategoryFilter>('all');
const priceList = ref<PriceListCode>('detail');
const cart = ref<CartLine[]>([]);

// Cliente seleccionado (BR-23).
const selectedCustomer = ref<PosCustomer | null>(null);
const customerSheetOpen = ref(false);
const customerSearch = ref('');
const remoteCustomers = ref<PosCustomer[]>([]);
let customerSearchTimer: ReturnType<typeof setTimeout> | null = null;
let customerSearchController: AbortController | null = null;
const newCustomerForm = ref<{
    type: CustomerTypeCode;
    document_id: string;
    name: string;
    phone: string;
    address: string;
}>({
    type: 'final_consumer',
    document_id: '',
    name: '',
    phone: '',
    address: '',
});
const customerError = ref<string | null>(null);
const creatingCustomer = ref(false);

// Hoja de pesaje / piezas / EAN-13 (BR-18).
const weighSheetOpen = ref(false);
const activeProduct = ref<PosProduct | null>(null);
const weighMode = ref<'manual' | 'barcode'>('manual');
const keypadInput = ref('');
const barcodeInput = ref('');
const barcodeError = ref<string | null>(null);
const scannedBarcode = ref<string | null>(null);

// Cobro mixto, vuelto y talonario manual opcional (BR-19, BR-20, BR-25).
const draftPayments = ref<DraftPayment[]>([]);
const selectedMethodId = ref<number | null>(null);
const paymentAmountInput = ref('');
const paymentReferenceInput = ref('');
const paymentError = ref<string | null>(null);
const changeCurrency = ref<CurrencyCode>('VES');
const paymentCondition = ref<PaymentConditionCode>('cash');
const customerReceivables = ref<PosCustomerReceivables | null>(null);
const loadingReceivables = ref(false);
const overrideSheetOpen = ref(false);
const overrideEmail = ref('');
const overridePassword = ref('');
const overrideReason = ref('');
const overrideError = ref<string | null>(null);
const invoiceNumberInput = ref('');
const controlNumberInput = ref('');
const showManualInvoiceFields = ref(false);
const manualInvoiceCardRef = ref<HTMLElement | null>(null);

async function toggleManualInvoiceFields(): Promise<void> {
    showManualInvoiceFields.value = !showManualInvoiceFields.value;
    if (showManualInvoiceFields.value) {
        await nextTick();
        manualInvoiceCardRef.value?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
    }
}

// Recibo actual y carga diferida de talonario (BR-22, DEC-07 A).
const currentReceipt = ref<PosSaleDto | null>(null);
const attachInvoiceOpen = ref(false);
const attachInvoiceNumber = ref('');
const attachControlNumber = ref('');
const attachInvoiceError = ref<string | null>(null);

// Apertura y cierre de caja (BR-21, BR-26).
const openingAmounts = ref<Record<number, string>>({});
const openingNotes = ref('');
const countedAmounts = ref<Record<number, string>>({});
const closingNotes = ref('');
const cashExpectedRows = ref<PosExpectedRow[]>(snapshot.value.cash_session?.expected ?? []);
const loadingCashSummary = ref(false);
const cashCloseError = ref<string | null>(null);

// Prompt de instalación PWA (Android / Windows / Linux).
interface BeforeInstallPromptEvent extends Event {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}
const deferredInstallPrompt = ref<BeforeInstallPromptEvent | null>(null);

const cashierName = computed(() => props.auth?.user?.name ?? 'Cajero');

const effectiveRate = computed(() => snapshot.value.exchange_rate?.rate ?? '0.00');
const canManageRates = computed(() => Boolean(snapshot.value.permissions?.can_manage_rates));

const rateFreshness = computed(() => evaluateExchangeRateFreshness(snapshot.value.exchange_rate));
const isRateStale = computed(() => rateFreshness.value.status === 'stale');
const isRateMissing = computed(() => rateFreshness.value.status === 'missing');

const rateChipLabel = computed(() => {
    if (!snapshot.value.exchange_rate) {
        return 'Sin tasa BCV';
    }
    const formatted = formatMoney(snapshot.value.exchange_rate.rate);
    if (isRateStale.value) {
        return `Tasa BCV del ${formatShortDate(snapshot.value.exchange_rate.date)}: ${formatted}`;
    }
    return `Tasa BCV ${formatted}`;
});

const staleRateMessage = computed(() => {
    if (isRateMissing.value) {
        return canManageRates.value
            ? 'No hay tasa BCV registrada. Regístrala manualmente para poder cobrar.'
            : 'No hay tasa BCV registrada. Avisa a administración para registrarla.';
    }

    const period = rateFreshness.value.isWeekend ? 'del viernes' : 'para hoy';

    return canManageRates.value
        ? `No hay tasa BCV ${period}. Regístrala manualmente.`
        : `No hay tasa BCV ${period}. Avisa a administración para actualizarla.`;
});

function resolvePrice(product: PosProduct, list: PriceListCode) {
    return product.prices[list] ?? product.prices.detail;
}

const productById = computed<Map<number, PosProduct>>(
    () => new Map(snapshot.value.products.map((product) => [product.id, product])),
);

const paymentMethodById = computed<Map<number, PosPaymentMethod>>(
    () => new Map(snapshot.value.payment_methods.map((method) => [method.id, method])),
);

const catalogPriceByProduct = computed<Map<number, string>>(() => {
    const map = new Map<number, string>();
    const list = priceList.value;
    for (const product of snapshot.value.products) {
        const price = resolvePrice(product, list);
        map.set(product.id, formatMoney(price?.amount ?? '0.00', price?.currency ?? 'USD'));
    }

    return map;
});

function formatCatalogPrice(product: PosProduct, list: PriceListCode): string {
    if (list === priceList.value) {
        const cached = catalogPriceByProduct.value.get(product.id);
        if (cached !== undefined) {
            return cached;
        }
    }
    const price = resolvePrice(product, list);
    return formatMoney(price?.amount ?? '0.00', price?.currency ?? 'USD');
}

const filteredProducts = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();

    return snapshot.value.products.filter((product) => {
        if (categoryFilter.value !== 'all' && product.category !== categoryFilter.value) {
            return false;
        }
        if (!q) {
            return true;
        }
        return (
            product.name.toLowerCase().includes(q) ||
            (product.plu_code ?? '').toLowerCase().includes(q)
        );
    });
});

// Precalculado en O(carrito) una sola vez para evitar O(productos × carrito) por cada ProductTile (C6).
const cartQuantityByProduct = computed<Map<number, string>>(() => {
    const totals = new Map<number, bigint>();
    for (const line of cart.value) {
        totals.set(line.productId, (totals.get(line.productId) ?? 0n) + parseScaled(line.quantity, 3));
    }

    const formatted = new Map<number, string>();
    for (const [productId, scaled] of totals) {
        formatted.set(productId, formatScaled(scaled, 3));
    }

    return formatted;
});

function cartQuantityForProduct(productId: number): number {
    const raw = cartQuantityByProduct.value.get(productId);
    return raw ? Number(raw) : 0;
}

type QuoteParams = Parameters<typeof calculateProvisionalSale>[0];

const quoteParams = computed<QuoteParams>(() => {
    const productsMap = productById.value;
    const methodsMap = paymentMethodById.value;
    const lineInputs = cart.value
        .map((line) => {
            const product = productsMap.get(line.productId);
            if (!product) {
                return null;
            }
            const price = resolvePrice(product, priceList.value);
            if (!price) {
                return null;
            }
            return {
                productId: product.id,
                productName: product.name,
                unit: product.unit,
                quantity: line.quantity,
                unitPrice: price.amount,
                priceCurrency: price.currency,
                taxRate: product.tax_rate,
                isTaxExempt: product.is_tax_exempt,
                scaleBarcode: line.scaleBarcode,
            };
        })
        .filter((item): item is NonNullable<typeof item> => item !== null);

    const paymentInputs = draftPayments.value
        .map((p) => {
            const method = methodsMap.get(p.paymentMethodId);
            if (!method) {
                return null;
            }
            return {
                paymentMethodId: method.id,
                currency: method.currency,
                amount: p.amount,
                appliesIgtf: method.applies_igtf,
                reference: p.reference || null,
            };
        })
        .filter((item): item is NonNullable<typeof item> => item !== null);

    return {
        exchangeRate: effectiveRate.value,
        lines: lineInputs,
        payments: paymentInputs,
        igtfEnabled: snapshot.value.settings.igtf_enabled,
        igtfRate: snapshot.value.settings.igtf_rate,
        changeCurrency: changeCurrency.value,
        paymentCondition: paymentCondition.value,
    };
});

/** Cotización de confirmación: bloquea con la tasa ausente y con las entradas que el servidor rechaza (C5). */
const previewResult = computed(() => calculateProvisionalSale(quoteParams.value));

/** Cotización de pantalla (R4-002): reutiliza previewResult para evitar calcular dos veces en el caso válido (C6). */
const displayPreview = computed(() => {
    if (previewResult.value.status === 'quoted' || previewResult.value.reason === 'missing_exchange_rate') {
        return previewResult.value;
    }

    return calculateProvisionalSale({ ...quoteParams.value, validateInputs: false });
});

/** R4-002: solo la falta de tasa BCV reemplaza la sección; una cantidad o un pago en cero se avisan. */
const rateMissing = computed<boolean>(() =>
    previewResult.value.status === 'not_quotable' && previewResult.value.reason === 'missing_exchange_rate',
);

const notQuotable = computed<ClientSaleNotQuotable | null>(() =>
    previewResult.value.status === 'quoted' ? null : previewResult.value,
);

const notQuotableMessage = computed<string>(() => {
    const blocked = notQuotable.value;
    if (blocked === null) {
        return '';
    }
    if (blocked.reason === 'missing_exchange_rate') {
        return 'No hay tasa BCV disponible. La venta no se puede cotizar hasta registrar la tasa del día.';
    }
    if (blocked.reason === 'invalid_line_quantity') {
        return `La cantidad de ${blocked.productName ?? 'un artículo'} debe ser mayor a cero.`;
    }

    return 'El monto de cada pago debe ser mayor a cero.';
});

/** Cotización de pantalla; `null` solo sin tasa BCV, donde la sección completa se reemplaza (C5). */
const provisionalSale = computed<ClientCalculatedSale | null>(() =>
    displayPreview.value.status === 'quoted' ? displayPreview.value : null,
);

// Crédito en mostrador (BR-29, BR-32): solo con conexión, permiso y cliente autorizado.
const canSellCredit = computed<boolean>(() => {
    if (snapshot.value.permissions?.can_sell_credit !== undefined) {
        return snapshot.value.permissions.can_sell_credit;
    }

    return props.auth?.user?.permissions?.includes('sales.credit-sell') ?? false;
});

const canOverrideCredit = computed<boolean>(() => {
    if (snapshot.value.permissions?.can_override_credit !== undefined) {
        return snapshot.value.permissions.can_override_credit;
    }

    return props.auth?.user?.permissions?.includes('sales.credit-override') ?? false;
});

const canUseCreditForCurrentSale = computed<boolean>(() => {
    return (
        isOnline.value &&
        canSellCredit.value &&
        Boolean(selectedCustomer.value?.credit_authorized) &&
        (selectedCustomer.value?.id ?? 0) > 0
    );
});

const creditBlockedOffline = computed<boolean>(() => {
    return (
        !isOnline.value &&
        canSellCredit.value &&
        Boolean(selectedCustomer.value?.credit_authorized) &&
        (selectedCustomer.value?.id ?? 0) > 0
    );
});

// Equivalente en Bs con aritmética exacta BigInt (C9, BR-02).
function creditUsdToBs(amountUsd: string): string | null {
    const rateRaw = snapshot.value.exchange_rate?.rate;
    if (!rateRaw) {
        return null;
    }

    const rate2 = parseScaled(rateRaw, 2);
    if (rate2 <= 0n) {
        return null;
    }

    const usd2 = parseScaled(amountUsd, 2);
    const product4 = usd2 * rate2;
    const rounded2 = (product4 + 50n) / 100n;

    return formatMoney(formatScaled(rounded2, 2), 'VES');
}

const creditBalanceUsd = computed<string>(() => {
    return customerReceivables.value?.credit_balance_usd ?? selectedCustomer.value?.credit_balance_usd ?? '0.00';
});

const creditLimitUsd = computed<string | null>(() => {
    if (customerReceivables.value) {
        return customerReceivables.value.credit_limit_usd;
    }

    return selectedCustomer.value?.credit_limit_usd ?? null;
});

const creditAvailableUsd = computed<string | null>(() => {
    if (creditLimitUsd.value === null) {
        return null;
    }
    const limit2 = parseScaled(creditLimitUsd.value, 2);
    const bal2 = parseScaled(creditBalanceUsd.value, 2);
    const diff = limit2 > bal2 ? limit2 - bal2 : 0n;

    return formatScaled(diff, 2);
});

const creditOverdueCount = computed<number>(() => {
    return customerReceivables.value?.overdue_count ?? selectedCustomer.value?.overdue_count ?? 0;
});

const creditOverdueUsd = computed<string>(() => {
    return customerReceivables.value?.overdue_amount_usd ?? selectedCustomer.value?.overdue_amount_usd ?? '0.00';
});

const exceedsCreditLimit = computed<boolean>(() => {
    if (paymentCondition.value !== 'credit' || creditLimitUsd.value === null) {
        return false;
    }
    const quote = provisionalSale.value;
    if (quote === null) {
        return false;
    }
    const limit2 = parseScaled(creditLimitUsd.value, 2);
    const balance2 = parseScaled(creditBalanceUsd.value, 2);
    const financed2 = parseScaled(quote.creditAmountUsd, 2);

    return balance2 + financed2 > limit2;
});

const creditInitialPaymentCoversTotal = computed<boolean>(() => {
    if (paymentCondition.value !== 'credit') {
        return false;
    }
    const quote = provisionalSale.value;
    if (quote === null) {
        return false;
    }
    const total2 = parseScaled(quote.totalVes, 2);
    const paid2 = parseScaled(quote.paidTotalVes, 2);

    return total2 > 0n && paid2 >= total2;
});

const canSubmitCheckout = computed<boolean>(() => {
    if (!selectedCustomer.value || submitting.value) {
        return false;
    }
    if (paymentCondition.value === 'credit') {
        return (
            canUseCreditForCurrentSale.value &&
            cart.value.length > 0 &&
            !creditInitialPaymentCoversTotal.value
        );
    }

    return provisionalSale.value?.isCovered ?? false;
});

async function loadCustomerReceivables(customerId: number): Promise<void> {
    if (!isOnline.value || customerId <= 0) {
        customerReceivables.value = null;
        return;
    }
    loadingReceivables.value = true;
    try {
        const res = await fetch(`/pos/customers/${customerId}/receivables`, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        if (res.ok) {
            customerReceivables.value = (await res.json()) as PosCustomerReceivables;
        }
    } catch {
        // Si falla la consulta puntual, usamos los valores del snapshot.
    } finally {
        loadingReceivables.value = false;
    }
}

watch(canUseCreditForCurrentSale, (allowed) => {
    if (!allowed && paymentCondition.value === 'credit') {
        paymentCondition.value = 'cash';
        if (!isOnline.value) {
            setFeedback(
                'warning',
                'Se perdió la conexión: la condición de pago cambió a Contado porque las ventas a crédito requieren conexión.',
            );
        }
    }
});

watch(selectedCustomer, (customer) => {
    customerReceivables.value = null;
    overrideError.value = null;
    if (customer && customer.id > 0 && customer.credit_authorized && isOnline.value) {
        void loadCustomerReceivables(customer.id);
    }
});

const selectedMethod = computed<PosPaymentMethod | null>(() => {
    return snapshot.value.payment_methods.find((m) => m.id === selectedMethodId.value) ?? null;
});

const weighPreview = computed(() => {
    if (!activeProduct.value || !keypadInput.value) {
        return { usd: null as string | null, bs: null as string | null, valid: false };
    }

    const normalized = normalizeDecimal(keypadInput.value);
    const qtyScaled = parseScaled(normalized, 3);
    if (qtyScaled <= 0n) {
        return { usd: null, bs: null, valid: false };
    }
    if (activeProduct.value.unit === 'piece' && keypadInput.value.includes(',')) {
        return { usd: null, bs: null, valid: false };
    }

    const price = resolvePrice(activeProduct.value, priceList.value);
    if (!price) {
        return { usd: null, bs: null, valid: false };
    }

    const preview = calculateProvisionalSale({
        exchangeRate: effectiveRate.value,
        lines: [
            {
                productId: activeProduct.value.id,
                productName: activeProduct.value.name,
                unit: activeProduct.value.unit,
                quantity: normalized,
                unitPrice: price.amount,
                priceCurrency: price.currency,
                taxRate: activeProduct.value.tax_rate,
                isTaxExempt: activeProduct.value.is_tax_exempt,
            },
        ],
        payments: [],
        igtfEnabled: false,
        igtfRate: '0.00',
    });

    const line = preview.lines[0];
    if (!line) {
        return { usd: null, bs: null, valid: false };
    }

    return {
        usd: formatMoney(line.lineSubtotalUsd, 'USD'),
        bs: formatMoney(line.lineSubtotalVes, 'VES'),
        valid: true,
    };
});

const isAfterManualBookletDeadline = computed(() => {
    const todayCaracas = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'America/Caracas',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());

    return todayCaracas > '2027-04-18';
});

const usedInvoiceNumberSet = computed<Set<string>>(() => {
    const set = new Set<string>(snapshot.value.used_invoice_numbers);
    for (const item of pendingQueue.value) {
        const inv = (item.payload.invoice_number ?? '').trim();
        if (inv !== '') {
            set.add(inv);
        }
    }

    return set;
});

const usedControlNumberSet = computed<Set<string>>(() => {
    const set = new Set<string>(snapshot.value.used_control_numbers ?? []);
    for (const item of pendingQueue.value) {
        const ctrl = (item.payload.control_number ?? '').trim();
        if (ctrl !== '') {
            set.add(ctrl);
        }
    }

    return set;
});

const isInvoiceNumberDuplicate = computed(() => {
    const inv = invoiceNumberInput.value.trim();
    const ctrl = controlNumberInput.value.trim();

    return (
        (inv !== '' && usedInvoiceNumberSet.value.has(inv)) ||
        (ctrl !== '' && usedControlNumberSet.value.has(ctrl))
    );
});

const coveredPercent = computed(() => {
    const quote = provisionalSale.value;
    if (quote === null) {
        return 0;
    }
    const total = Number(quote.totalVes);
    const paid = Number(quote.paidTotalVes);
    if (total <= 0) {
        return 0;
    }
    return Math.min(100, Math.round((paid / total) * 100));
});

const filteredCustomers = computed(() => {
    const q = customerSearch.value.trim().toLowerCase();
    if (!q) {
        return customersList.value.slice(0, 25);
    }

    const local = customersList.value.filter(
        (c) => c.name.toLowerCase().includes(q) || c.document_id.toLowerCase().includes(q),
    );
    const seen = new Set(local.map((c) => c.id));
    const merged = [...local];

    for (const remote of remoteCustomers.value) {
        if (!seen.has(remote.id)) {
            seen.add(remote.id);
            merged.push(remote);
        }
    }

    return merged.slice(0, 25);
});

watch(customerSearch, (raw) => {
    if (customerSearchTimer !== null) {
        clearTimeout(customerSearchTimer);
        customerSearchTimer = null;
    }
    if (customerSearchController !== null) {
        customerSearchController.abort();
        customerSearchController = null;
    }

    const q = raw.trim();
    if (!isOnline.value || q.length < 2) {
        remoteCustomers.value = [];
        return;
    }

    customerSearchTimer = setTimeout(async () => {
        customerSearchTimer = null;
        const controller = new AbortController();
        customerSearchController = controller;
        try {
            const res = await fetch(`/pos/customers/search?q=${encodeURIComponent(q)}`, {
                credentials: 'same-origin',
                signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) {
                return;
            }
            const body = (await res.json()) as { customers?: PosCustomer[] };
            if (customerSearch.value.trim() === q) {
                remoteCustomers.value = body.customers ?? [];
            }
        } catch {
            // Si falla la red o se cancela la búsqueda, conserva el filtro local.
        } finally {
            if (customerSearchController === controller) {
                customerSearchController = null;
            }
        }
    }, 250);
});

const bottomNavItems = computed<BottomNavItem[]>(() => [
    { key: 'sell', label: 'Vender', icon: 'shopping-cart', elevated: true },
    {
        key: 'checkout',
        label: 'Cobrar',
        icon: 'banknotes',
        badge: cart.value.length > 0 ? cart.value.length : undefined,
        disabled: cart.value.length === 0,
    },
    {
        key: 'history',
        label: 'Historial',
        icon: 'receipt',
        badge: pendingQueue.value.length > 0 ? pendingQueue.value.length : undefined,
    },
    { key: 'cash', label: 'Caja', icon: 'lock' },
]);

function setFeedback(tone: 'success' | 'warning' | 'error' | 'info', message: string): void {
    feedbackNotice.value = { tone, message };
}

const editingCartKey = ref<string | null>(null);

function openProductSheet(product: PosProduct): void {
    editingCartKey.value = null;
    activeProduct.value = product;
    weighMode.value = 'manual';
    keypadInput.value = product.unit === 'piece' ? '1' : '';
    barcodeInput.value = '';
    barcodeError.value = null;
    scannedBarcode.value = null;
    weighSheetOpen.value = true;
}

function openCartLineForEdit(cartItem: CartLine): void {
    const product = productById.value.get(cartItem.productId);
    if (!product) {
        return;
    }

    editingCartKey.value = cartItem.key;
    activeProduct.value = product;
    weighMode.value = 'manual';
    keypadInput.value = product.unit === 'piece'
        ? String(Math.trunc(Number(cartItem.quantity)))
        : cartItem.quantity.replace('.', ',').replace(/,?0+$/, '');
    barcodeInput.value = '';
    barcodeError.value = null;
    scannedBarcode.value = cartItem.scaleBarcode;
    weighSheetOpen.value = true;
}

function openBarcodeScannerSheet(): void {
    editingCartKey.value = null;
    activeProduct.value = null;
    weighMode.value = 'barcode';
    keypadInput.value = '';
    barcodeInput.value = '';
    barcodeError.value = null;
    scannedBarcode.value = null;
    weighSheetOpen.value = true;
}

function handleKeypadPress(key: string): void {
    if (key === ',') {
        if (activeProduct.value?.unit === 'piece' || keypadInput.value.includes(',')) {
            return;
        }
        keypadInput.value = keypadInput.value === '' ? '0,' : `${keypadInput.value},`;
        return;
    }

    const parts = keypadInput.value.split(',');
    if (parts[1] && parts[1].length >= 3) {
        return;
    }
    if (keypadInput.value === '0') {
        keypadInput.value = key;
        return;
    }
    keypadInput.value += key;
}

function handleKeypadBackspace(): void {
    keypadInput.value = keypadInput.value.slice(0, -1);
}

function applyScaleBarcode(): void {
    barcodeError.value = null;
    try {
        const parsed = parseScaleBarcode(barcodeInput.value, snapshot.value.settings.scale_ean13_prefix);
        const strippedPlu = parsed.pluCode.replace(/^0+/, '');
        const match = snapshot.value.products.find((p) => {
            if (!p.plu_code) {
                return false;
            }
            return p.plu_code === parsed.pluCode || p.plu_code.replace(/^0+/, '') === strippedPlu;
        });

        if (!match) {
            barcodeError.value = `No existe un producto activo con código PLU ${parsed.pluCode}.`;
            return;
        }

        activeProduct.value = match;
        keypadInput.value = parsed.weightKg.replace('.', ',');
        scannedBarcode.value = parsed.barcode;
        weighMode.value = 'manual';
    } catch (err) {
        barcodeError.value = err instanceof Error ? err.message : 'Etiqueta EAN-13 inválida.';
    }
}

function addActiveProductToCart(): void {
    if (!activeProduct.value || !weighPreview.value.valid) {
        return;
    }

    const normalizedQty = normalizeDecimal(keypadInput.value);
    const scaled = parseScaled(normalizedQty, 3);
    const qtyStr = formatScaled(scaled, 3);

    if (editingCartKey.value !== null) {
        const targetKey = editingCartKey.value;
        cart.value = cart.value.map((line) =>
            line.key === targetKey
                ? { ...line, quantity: qtyStr, scaleBarcode: scannedBarcode.value }
                : line,
        );
    } else {
        cart.value.push({
            key: `${activeProduct.value.id}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
            productId: activeProduct.value.id,
            quantity: qtyStr,
            scaleBarcode: scannedBarcode.value,
        });
    }

    editingCartKey.value = null;
    weighSheetOpen.value = false;
    activeProduct.value = null;
    scannedBarcode.value = null;
}

function removeCartLine(key: string): void {
    cart.value = cart.value.filter((line) => line.key !== key);
}

function clearCart(): void {
    cart.value = [];
    draftPayments.value = [];
    invoiceNumberInput.value = '';
    controlNumberInput.value = '';
    if (activeView.value === 'checkout') {
        activeView.value = 'sell';
    }
}

function goToCheckout(): void {
    if (cart.value.length === 0) {
        return;
    }
    if (!selectedMethodId.value && snapshot.value.payment_methods.length > 0) {
        selectedMethodId.value = snapshot.value.payment_methods[0].id;
    }
    showManualInvoiceFields.value = snapshot.value.settings.require_manual_invoice;
    paymentError.value = null;
    activeView.value = 'checkout';
}

function selectPaymentMethod(method: PosPaymentMethod): void {
    selectedMethodId.value = method.id;
    paymentError.value = null;
    fillRemainingForSelectedMethod();
}

function fillRemainingForSelectedMethod(): void {
    const method = selectedMethod.value;
    if (!method) {
        return;
    }
    const quote = provisionalSale.value;
    if (quote === null) {
        return;
    }
    const remaining = method.currency === 'USD'
        ? quote.remainingUsd
        : quote.remainingVes;

    paymentAmountInput.value = Number(remaining) > 0 ? remaining.replace('.', ',') : '';
}

function onImeSafeEnter(event: KeyboardEvent, action: () => void): void {
    if (event.isComposing || event.keyCode === 229) {
        return;
    }

    event.preventDefault();
    action();
}

function addDraftPayment(): void {
    paymentError.value = null;
    const method = selectedMethod.value;
    if (!method) {
        paymentError.value = 'Seleccione un método de pago.';
        return;
    }

    const normalized = normalizeDecimal(paymentAmountInput.value);
    const scaled = parseScaled(normalized, 2);
    if (scaled <= 0n) {
        paymentError.value = 'Ingrese un monto mayor a cero.';
        return;
    }

    const refClean = paymentReferenceInput.value.trim();
    if (method.requires_reference && !refClean) {
        paymentError.value = `${method.name} requiere número de referencia.`;
        return;
    }

    const amountStr = formatScaled(scaled, 2);
    draftPayments.value.push({
        id: `${method.id}-${Date.now()}-${Math.random().toString(36).slice(2, 5)}`,
        paymentMethodId: method.id,
        amount: amountStr,
        reference: refClean,
    });

    paymentAmountInput.value = '';
    paymentReferenceInput.value = '';
}

function removeDraftPayment(id: string): void {
    draftPayments.value = draftPayments.value.filter((p) => p.id !== id);
}

function resolveChangePaymentMethodId(currency: CurrencyCode): number | null {
    const cash = snapshot.value.payment_methods.find((m) => m.currency === currency && m.is_cash);
    return cash?.id ?? null;
}

async function submitQuickCustomer(): Promise<void> {
    customerError.value = null;
    const doc = newCustomerForm.value.document_id.trim();
    const name = newCustomerForm.value.name.trim();
    if (!doc || !name) {
        customerError.value = 'Complete el documento y el nombre o razón social.';
        return;
    }

    const normalizedDoc = doc.toUpperCase();
    const isTaxpayer = newCustomerForm.value.type === 'taxpayer';
    const validDoc = isTaxpayer
        ? /^[JVEGPC]-?\d{8}-?\d$/.test(normalizedDoc)
        : /^[VEP]-?\d{5,10}$/.test(normalizedDoc);

    if (!validDoc) {
        customerError.value = isTaxpayer
            ? 'RIF inválido. Use el formato J-12345678-9.'
            : 'Cédula inválida. Use el formato V-12345678.';
        return;
    }

    if (!isOnline.value) {
        // Sin conexión: adjunta datos locales temporales; el servidor hace firstOrCreate al sincronizar.
        const localCustomer: PosCustomer = {
            id: -Date.now(),
            type: newCustomerForm.value.type,
            document_id: normalizedDoc,
            name,
            phone: newCustomerForm.value.phone.trim() || null,
            address: newCustomerForm.value.address.trim() || null,
        };
        selectedCustomer.value = localCustomer;
        customerSheetOpen.value = false;
        return;
    }

    creatingCustomer.value = true;
    try {
        const res = await fetch('/pos/customers', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(newCustomerForm.value),
        });
        const body = (await res.json()) as { customer?: PosCustomer; message?: string };
        if (!res.ok || !body.customer) {
            customerError.value = body.message ?? 'No se pudo registrar el cliente.';
            return;
        }

        customersList.value = [body.customer, ...customersList.value];
        selectedCustomer.value = body.customer;
        newCustomerForm.value = { type: 'final_consumer', document_id: '', name: '', phone: '', address: '' };
        customerSheetOpen.value = false;
        await offlineDb.saveSnapshot(buildPersistableSnapshot());
    } catch {
        customerError.value = 'Error de red al guardar el cliente.';
    } finally {
        creatingCustomer.value = false;
    }
}

async function handleConfirmCheckoutClick(): Promise<void> {
    if (paymentCondition.value === 'credit' && exceedsCreditLimit.value) {
        overrideError.value = null;
        overrideSheetOpen.value = true;
        return;
    }

    await confirmSale();
}

async function submitCreditWithOverride(): Promise<void> {
    overrideError.value = null;

    if (!canOverrideCredit.value && (!overrideEmail.value.trim() || !overridePassword.value)) {
        overrideError.value = 'Ingresa el correo y la contraseña del supervisor autorizado.';
        return;
    }

    const overridePayload: CreditOverridePayload = {
        approved: true,
        email: canOverrideCredit.value ? null : overrideEmail.value.trim(),
        password: canOverrideCredit.value ? null : overridePassword.value,
        reason: overrideReason.value.trim() || null,
    };

    await confirmSale(overridePayload);
}

async function confirmSale(creditOverride: CreditOverridePayload | null = null): Promise<void> {
    paymentError.value = null;

    if (!snapshot.value.cash_session) {
        paymentError.value = 'Debe abrir una sesión de caja antes de confirmar ventas.';
        return;
    }

    const quote = previewResult.value.status === 'quoted' ? previewResult.value : null;
    if (quote === null) {
        paymentError.value = notQuotableMessage.value;
        return;
    }
    if (!selectedCustomer.value) {
        paymentError.value = 'Debe seleccionar o registrar un cliente antes de confirmar la venta.';
        customerSheetOpen.value = true;
        return;
    }
    if (paymentCondition.value === 'credit') {
        if (!isOnline.value) {
            paymentCondition.value = 'cash';
            paymentError.value = 'Las ventas a crédito requieren conexión a internet.';
            return;
        }
        if (!canUseCreditForCurrentSale.value) {
            paymentError.value = 'Este cliente o usuario no está autorizado para ventas a crédito.';
            return;
        }
        if (creditInitialPaymentCoversTotal.value) {
            paymentError.value = 'El pago inicial cubre el total; cambia la condición a Contado.';
            return;
        }
    } else if (!quote.isCovered) {
        paymentError.value = 'El monto pagado aún no cubre el total de la venta.';
        return;
    }

    const invNum = invoiceNumberInput.value.trim();
    const ctrlNum = controlNumberInput.value.trim();
    if ((invNum && !ctrlNum) || (!invNum && ctrlNum)) {
        paymentError.value = 'Si carga factura de talonario debe indicar tanto n.º de factura como n.º de control.';
        return;
    }
    if (snapshot.value.settings.require_manual_invoice && (!invNum || !ctrlNum)) {
        paymentError.value = 'La configuración exige registrar n.º de factura y n.º de control.';
        return;
    }

    const clientUuid = generateClientUuid();
    const soldAt = new Date().toISOString();
    const changeMethodId = Number(quote.changeAmount) > 0
        ? resolveChangePaymentMethodId(changeCurrency.value)
        : null;

    const payload: PendingOfflineSalePayload = {
        client_uuid: clientUuid,
        cash_session_id: snapshot.value.cash_session.id,
        customer_id: selectedCustomer.value && selectedCustomer.value.id > 0 ? selectedCustomer.value.id : null,
        customer: selectedCustomer.value && selectedCustomer.value.id < 0
            ? {
                type: selectedCustomer.value.type,
                document_id: selectedCustomer.value.document_id,
                name: selectedCustomer.value.name,
                phone: selectedCustomer.value.phone,
                address: selectedCustomer.value.address,
            }
            : null,
        price_list: priceList.value,
        payment_condition: paymentCondition.value,
        credit_override: creditOverride,
        lines: cart.value.map((line) => ({
            product_id: line.productId,
            quantity: line.quantity,
            scale_barcode: line.scaleBarcode,
        })),
        payments: draftPayments.value.map((p) => ({
            payment_method_id: p.paymentMethodId,
            amount: p.amount,
            reference: p.reference || null,
        })),
        change_currency: changeCurrency.value,
        change_payment_method_id: changeMethodId,
        invoice_number: invNum || null,
        control_number: ctrlNum || null,
        sold_at: soldAt,
        provisional: {
            exchange_rate: quote.exchangeRate,
            total_ves: quote.totalVes,
            total_usd: quote.totalUsd,
        },
    };

    const previewReceipt = buildOfflineReceiptPreview(payload, invNum, ctrlNum, quote);

    if (!isOnline.value) {
        await saveOfflineSale(payload, previewReceipt);
        return;
    }

    submitting.value = true;
    try {
        const res = await fetch('/pos/sales', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        });

        const body = (await res.json().catch(() => ({}))) as {
            code?: string;
            sale?: PosSaleDto;
            is_duplicate_invoice?: boolean;
            message?: string;
        };

        if (!res.ok || !body.sale) {
            if (body.code === 'credit_limit_exceeded') {
                overrideError.value = body.message ?? 'La venta supera el límite de crédito.';
                overrideSheetOpen.value = true;
                return;
            }
            const fallbackMsg = res.status === 419
                ? 'Tu sesión expiró (419). Recarga la pantalla e intenta nuevamente.'
                : 'No se pudo confirmar la venta.';
            if (overrideSheetOpen.value) {
                overrideError.value = body.message ?? 'No se pudo autorizar el exceso de límite.';
            } else {
                paymentError.value = body.message ?? fallbackMsg;
            }
            return;
        }

        overrideSheetOpen.value = false;
        currentReceipt.value = body.sale;
        sessionSales.value = [body.sale, ...sessionSales.value];
        if (invNum && !usedInvoiceNumberSet.value.has(invNum)) {
            snapshot.value.used_invoice_numbers.unshift(invNum);
        }

        resetDraftAfterSale();
        activeView.value = 'receipt';
        setFeedback(
            body.is_duplicate_invoice ? 'warning' : 'success',
            body.is_duplicate_invoice
                ? `Venta ${body.sale.code} confirmada. Atención: el n.º de factura ${invNum} ya había sido usado.`
                : `Venta ${body.sale.code} confirmada.`,
        );

        await refreshBootstrapFromServer();
    } catch {
        if (paymentCondition.value === 'credit') {
            isOnline.value = false;
            syncState.value = 'offline';
            paymentCondition.value = 'cash';
            paymentError.value = 'Se perdió la conexión; las ventas a crédito requieren conexión a internet.';
            return;
        }
        // Fallo de red real al confirmar: guardamos en cola sin perder la venta (BR-26).
        isOnline.value = false;
        syncState.value = 'offline';
        await saveOfflineSale(payload, previewReceipt);
    } finally {
        submitting.value = false;
    }
}

function buildOfflineReceiptPreview(
    payload: PendingOfflineSalePayload,
    invNum: string,
    ctrlNum: string,
    calc: ClientCalculatedSale,
): PosSaleDto {
    return {
        code: `LOCAL-${payload.client_uuid.slice(0, 6).toUpperCase()}`,
        client_uuid: payload.client_uuid,
        status: 'pending_offline',
        price_list: payload.price_list,
        payment_condition: 'cash',
        exchange_rate: calc.exchangeRate,
        exchange_rate_date: snapshot.value.exchange_rate?.date ?? null,
        exempt_subtotal_ves: calc.exemptSubtotalVes,
        exempt_subtotal_usd: calc.exemptSubtotalUsd,
        taxable_subtotal_ves: calc.taxableSubtotalVes,
        taxable_subtotal_usd: calc.taxableSubtotalUsd,
        tax_total_ves: calc.taxTotalVes,
        tax_total_usd: calc.taxTotalUsd,
        tax_breakdown: calc.taxBreakdown,
        igtf_rate: calc.igtfRate,
        igtf_base_ves: calc.igtfBaseVes,
        igtf_amount_ves: calc.igtfAmountVes,
        igtf_amount_usd: calc.igtfAmountUsd,
        total_ves: calc.totalVes,
        total_usd: calc.totalUsd,
        paid_total_ves: calc.paidTotalVes,
        change_amount: calc.changeAmount,
        change_currency: calc.changeCurrency,
        change_equivalent_ves: calc.changeEquivalentVes,
        change_equivalent_usd: calc.changeEquivalentUsd,
        created_offline: true,
        has_sync_discrepancy: false,
        needs_inventory_adjustment: false,
        sold_at: payload.sold_at,
        cashier_name: cashierName.value,
        customer: selectedCustomer.value
            ? {
                id: selectedCustomer.value.id,
                type: selectedCustomer.value.type,
                document_id: selectedCustomer.value.document_id,
                name: selectedCustomer.value.name,
                address: selectedCustomer.value.address,
            }
            : null,
        fiscal_document: invNum
            ? {
                invoice_number: invNum,
                control_number: ctrlNum,
                is_duplicate_number: isInvoiceNumberDuplicate.value,
                is_contingency: isAfterManualBookletDeadline.value,
                status: 'pending_offline',
            }
            : null,
        lines: calc.lines.map((l) => ({
            product_id: l.productId,
            name: l.productName,
            unit: l.unit,
            quantity: l.quantity,
            unit_price_usd: l.unitPriceUsd,
            unit_price_ves: l.unitPriceVes,
            tax_rate: l.taxRate,
            is_tax_exempt: l.isTaxExempt,
            line_subtotal_ves: l.lineSubtotalVes,
            line_subtotal_usd: l.lineSubtotalUsd,
        })),
        payments: calc.payments.map((p) => {
            const method = snapshot.value.payment_methods.find((m) => m.id === p.paymentMethodId);
            return {
                payment_method_id: p.paymentMethodId,
                payment_method_name: method?.name ?? 'Pago',
                currency: p.currency,
                amount: p.amount,
                equivalent_ves: p.equivalentVes,
                equivalent_usd: p.equivalentUsd,
                reference: p.reference,
            };
        }),
    };
}

async function saveOfflineSale(payload: PendingOfflineSalePayload, preview: PosSaleDto): Promise<void> {
    await syncManager.enqueueSale(payload, preview);
    pendingQueue.value = await syncManager.getPending();
    currentReceipt.value = preview;
    resetDraftAfterSale();
    activeView.value = 'receipt';
    setFeedback('warning', 'Venta guardada · se sincronizará al volver la conexión');
}

function resetDraftAfterSale(): void {
    cart.value = [];
    draftPayments.value = [];
    selectedCustomer.value = null;
    invoiceNumberInput.value = '';
    controlNumberInput.value = '';
    paymentAmountInput.value = '';
    paymentReferenceInput.value = '';
    changeCurrency.value = 'VES';
    paymentCondition.value = 'cash';
    customerReceivables.value = null;
    overrideSheetOpen.value = false;
    overrideEmail.value = '';
    overridePassword.value = '';
    overrideReason.value = '';
    overrideError.value = null;
}

async function attachDeferredInvoice(): Promise<void> {
    if (!currentReceipt.value?.id) {
        return;
    }
    attachInvoiceError.value = null;
    const inv = attachInvoiceNumber.value.trim();
    const ctrl = attachControlNumber.value.trim();
    if (!inv || !ctrl) {
        attachInvoiceError.value = 'Indique ambos números del talonario.';
        return;
    }

    try {
        const res = await fetch(`/pos/sales/${currentReceipt.value.id}/fiscal-document`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ invoice_number: inv, control_number: ctrl }),
        });
        const body = (await res.json()) as {
            fiscal_document?: PosSaleDto['fiscal_document'];
            message?: string;
        };

        if (!res.ok || !body.fiscal_document) {
            attachInvoiceError.value = body.message ?? 'No se pudo registrar el n.º de talonario.';
            return;
        }

        currentReceipt.value = {
            ...currentReceipt.value,
            fiscal_document: body.fiscal_document,
        };
        const updatedSaleId = currentReceipt.value.id;
        sessionSales.value = sessionSales.value.map((sale) =>
            sale.id === updatedSaleId ? { ...sale, fiscal_document: body.fiscal_document } : sale,
        );
        if (!usedInvoiceNumberSet.value.has(inv)) {
            snapshot.value.used_invoice_numbers.push(inv);
        }
        snapshot.value.used_control_numbers ??= [];
        if (!usedControlNumberSet.value.has(ctrl)) {
            snapshot.value.used_control_numbers.push(ctrl);
        }
        await offlineDb.saveSnapshot(buildPersistableSnapshot());
        attachInvoiceOpen.value = false;
        attachInvoiceNumber.value = '';
        attachControlNumber.value = '';
        setFeedback(
            body.fiscal_document.is_duplicate_number ? 'warning' : 'success',
            body.fiscal_document.is_duplicate_number
                ? `Talonario ${inv} registrado con aviso: número ya usado anteriormente.`
                : `Talonario ${inv} registrado correctamente.`,
        );
    } catch {
        attachInvoiceError.value = 'Error de conexión al guardar el talonario.';
    }
}

async function openCashSession(): Promise<void> {
    submitting.value = true;
    feedbackNotice.value = null;
    try {
        const amounts: Record<number, string> = {};
        for (const [methodId, raw] of Object.entries(openingAmounts.value)) {
            if (raw.trim() !== '') {
                const scaled = parseScaled(normalizeDecimal(raw), 2);
                amounts[Number(methodId)] = formatScaled(scaled, 2);
            }
        }

        const res = await fetch('/pos/cash-sessions', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ opening_amounts: amounts, notes: openingNotes.value || null }),
        });
        const body = (await res.json()) as { message?: string };
        if (!res.ok) {
            setFeedback('error', body.message ?? 'No se pudo abrir la caja.');
            return;
        }

        openingAmounts.value = {};
        openingNotes.value = '';
        await refreshBootstrapFromServer();
        setFeedback('success', 'Sesión de caja abierta. Ya puedes vender.');
        activeView.value = 'sell';
    } catch {
        setFeedback('error', 'Sin conexión para abrir la caja.');
    } finally {
        submitting.value = false;
    }
}

async function loadCashSummary(): Promise<void> {
    cashCloseError.value = null;
    if (!isOnline.value || !snapshot.value.cash_session) {
        return;
    }
    loadingCashSummary.value = true;
    try {
        const res = await fetch('/pos/cash-sessions/current/summary', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!res.ok) {
            return;
        }
        const body = (await res.json()) as { expected?: PosExpectedRow[] };
        cashExpectedRows.value = body.expected ?? [];
        for (const row of cashExpectedRows.value) {
            if (countedAmounts.value[row.payment_method_id] === undefined) {
                // El conteo físico en gaveta nunca es negativo; si lo esperado es negativo (p. ej. vueltos en Bs > fondo), prellenar 0,00.
                const isNegative = parseScaled(row.expected_amount, 2) < 0n;
                countedAmounts.value[row.payment_method_id] = isNegative
                    ? '0,00'
                    : row.expected_amount.replace('.', ',');
            }
        }
    } finally {
        loadingCashSummary.value = false;
    }
}

function differenceForMethod(row: PosExpectedRow): string {
    const raw = countedAmounts.value[row.payment_method_id] ?? '0';
    const counted = parseScaled(normalizeDecimal(raw), 2);
    const expected = parseScaled(row.expected_amount, 2);
    return formatScaled(counted - expected, 2);
}

async function closeCashSession(): Promise<void> {
    cashCloseError.value = null;

    if (!snapshot.value.cash_session) {
        return;
    }
    if (pendingQueue.value.length > 0) {
        const msg = `Hay ${pendingQueue.value.length} ventas sin sincronizar. Conéctate para cerrar la caja.`;
        cashCloseError.value = msg;
        setFeedback('warning', msg);
        return;
    }
    if (!isOnline.value) {
        const msg = 'Necesitas conexión para cerrar la caja.';
        cashCloseError.value = msg;
        setFeedback('warning', msg);
        return;
    }

    const payloadCounts: Record<number, string> = {};
    for (const row of cashExpectedRows.value) {
        const raw = (countedAmounts.value[row.payment_method_id] ?? '0').trim();
        const scaled = parseScaled(normalizeDecimal(raw || '0'), 2);
        if (scaled < 0n) {
            const msg = `El monto contado de ${row.name} no puede ser negativo (ingresa 0,00 si la gaveta quedó vacía).`;
            cashCloseError.value = msg;
            setFeedback('error', msg);
            return;
        }
        payloadCounts[row.payment_method_id] = formatScaled(scaled, 2);
    }

    submitting.value = true;
    try {
        const res = await fetch(`/pos/cash-sessions/${snapshot.value.cash_session.id}/close`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
                counted_amounts: payloadCounts,
                notes: closingNotes.value || null,
                has_pending_offline_sales: pendingQueue.value.length > 0,
            }),
        });
        const body = (await res.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        if (!res.ok) {
            const firstFieldError = body.errors ? Object.values(body.errors).flat()[0] : null;
            const msg = firstFieldError ?? body.message ?? 'No se pudo cerrar la caja.';
            cashCloseError.value = msg;
            setFeedback('error', msg);
            return;
        }

        countedAmounts.value = {};
        closingNotes.value = '';
        cashCloseError.value = null;
        await refreshBootstrapFromServer();
        setFeedback('success', 'Cierre de caja registrado y auditado correctamente.');
        activeView.value = 'sell';
        if (typeof window !== 'undefined' && typeof window.scrollTo === 'function') {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    } catch {
        const msg = 'Error de red al cerrar la caja.';
        cashCloseError.value = msg;
        setFeedback('error', msg);
    } finally {
        submitting.value = false;
    }
}

async function refreshBootstrapFromServer(): Promise<void> {
    if (!isOnline.value) {
        return;
    }
    try {
        const res = await fetch('/pos/bootstrap', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!res.ok) {
            return;
        }
        const fresh = (await res.json()) as PosBootstrapSnapshot;
        applySnapshotState(fresh);
        cashExpectedRows.value = fresh.cash_session?.expected ?? [];
        await offlineDb.saveSnapshot(fresh);
    } catch {
        // Conserva el último snapshot local en IndexedDB.
    }
}

async function runSync(): Promise<void> {
    if (!isOnline.value) {
        return;
    }
    pendingQueue.value = await syncManager.getPending();
    if (pendingQueue.value.length === 0) {
        syncState.value = 'online';
        return;
    }

    syncState.value = 'syncing';
    try {
        const summary = await syncManager.syncAll();
        pendingQueue.value = await syncManager.getPending();

        if (summary.failed === 0) {
            syncState.value = 'synced';
            if (summary.discrepancies > 0) {
                setFeedback(
                    'warning',
                    `Sincronizadas ${summary.synced + summary.duplicates} ventas (${summary.discrepancies} con diferencia de precio o tasa registrada).`,
                );
            }
            await refreshBootstrapFromServer();
        } else {
            syncState.value = 'online';
            setFeedback('warning', `${summary.failed} venta(s) requieren revisión para sincronizar.`);
        }
    } catch (error) {
        if (error instanceof SyncHttpError) {
            // Errores HTTP del servidor (419 CSRF vencido, 429, 500) no implican caída de red:
            // mantener isOnline=true evita falsos bloqueos offline (p. ej. Fiao).
            syncState.value = 'online';
            const message = error.status === 419
                ? 'Tu sesión expiró (419). Recarga la pantalla para sincronizar las ventas pendientes.'
                : error.message || `El servidor respondió con error ${error.status} al sincronizar.`;
            setFeedback('error', message);
            return;
        }

        if (isNetworkOrTimeoutError(error)) {
            isOnline.value = false;
            syncState.value = 'offline';
            return;
        }

        syncState.value = 'online';
        setFeedback('error', 'No se pudo completar la sincronización. Intenta nuevamente.');
    }
}

async function discardPendingError(clientUuid: string): Promise<void> {
    const removed = await syncManager.discardFailedItem(clientUuid);
    if (!removed) {
        return;
    }
    pendingQueue.value = await syncManager.getPending();
    setFeedback('warning', 'Venta rechazada descartada de la cola local.');
}

function selectCustomerFromList(customer: PosCustomer): void {
    if (!customersList.value.some((existing) => existing.id === customer.id)) {
        customersList.value = [customer, ...customersList.value];
    }
    selectedCustomer.value = customer;
    customerSheetOpen.value = false;
}

function handleOnline(): void {
    isOnline.value = true;
    void runSync();
}

function handleOffline(): void {
    isOnline.value = false;
    syncState.value = 'offline';
}

function handleBeforeInstallPrompt(event: Event): void {
    event.preventDefault();
    deferredInstallPrompt.value = event as BeforeInstallPromptEvent;
    window.__deferredPwaInstallPrompt = event;
}

function syncDeferredInstallPrompt(): void {
    deferredInstallPrompt.value = (window.__deferredPwaInstallPrompt as BeforeInstallPromptEvent | null) ?? null;
}

function handleAppInstalled(): void {
    deferredInstallPrompt.value = null;
    window.__deferredPwaInstallPrompt = null;
}

function handlePhysicalKeydown(event: KeyboardEvent): void {
    if (!weighSheetOpen.value || weighMode.value !== 'manual' || !activeProduct.value) {
        return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }

    const target = event.target as HTMLElement | null;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT')) {
        return;
    }

    if (/^[0-9]$/.test(event.key)) {
        event.preventDefault();
        handleKeypadPress(event.key);
        return;
    }

    if (event.key === ',' || event.key === '.') {
        event.preventDefault();
        handleKeypadPress(',');
        return;
    }

    if (event.key === 'Backspace') {
        event.preventDefault();
        handleKeypadBackspace();
        return;
    }

    if (event.key === 'Delete') {
        event.preventDefault();
        keypadInput.value = '';
        return;
    }

    if (event.key === 'Enter' && weighPreview.value.valid) {
        event.preventDefault();
        addActiveProductToCart();
    }
}

async function triggerInstallPwa(): Promise<void> {
    if (!deferredInstallPrompt.value) {
        return;
    }
    await deferredInstallPrompt.value.prompt();
    await deferredInstallPrompt.value.userChoice.catch(() => null);
    deferredInstallPrompt.value = null;
    window.__deferredPwaInstallPrompt = null;
}

watch(activeView, (view) => {
    if (view === 'cash') {
        void loadCashSummary();
    }
});

onMounted(async () => {
    // Registro síncrono antes de cualquier await para no perder beforeinstallprompt ni eventos de red (BR-26).
    syncDeferredInstallPrompt();
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
    window.addEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
    window.addEventListener('pwa-install-available', syncDeferredInstallPrompt);
    window.addEventListener('appinstalled', handleAppInstalled);
    window.addEventListener('keydown', handlePhysicalKeydown);

    const cached = await offlineDb.loadSnapshot();
    const shouldRestoreCached =
        cached !== null &&
        (!isOnline.value || cached.snapshot_at > snapshot.value.snapshot_at);

    if (shouldRestoreCached && cached) {
        applySnapshotState(cached);
        cashExpectedRows.value = cached.cash_session?.expected ?? [];
    } else if (isOnline.value || cached === null) {
        await offlineDb.saveSnapshot(buildPersistableSnapshot());
    }

    pendingQueue.value = await syncManager.getPending();

    if (isOnline.value && pendingQueue.value.length > 0) {
        void runSync();
    }
});

onUnmounted(() => {
    if (customerSearchTimer !== null) {
        clearTimeout(customerSearchTimer);
        customerSearchTimer = null;
    }
    if (customerSearchController !== null) {
        customerSearchController.abort();
        customerSearchController = null;
    }
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
    window.removeEventListener('beforeinstallprompt', handleBeforeInstallPrompt);
    window.removeEventListener('pwa-install-available', syncDeferredInstallPrompt);
    window.removeEventListener('appinstalled', handleAppInstalled);
    window.removeEventListener('keydown', handlePhysicalKeydown);
});
</script>

<template>
    <div class="min-h-screen bg-canvas text-ink">
        <!-- BR-26: Banner de estado sin conexión / sincronizando / sincronizado -->
        <SyncStatus
            variant="banner"
            :status="syncState"
            :pending-count="pendingQueue.length"
        >
            <template #action>
                <AppButton
                    v-if="isOnline && pendingQueue.length > 0 && syncState !== 'syncing'"
                    variant="outline"
                    size="md"
                    @click="runSync"
                >
                    Sincronizar
                </AppButton>
            </template>
        </SyncStatus>

        <!-- Encabezado principal del POS (m-vender.html + d-pos.html) -->
        <header class="bg-brand text-white">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-4 py-3.5 sm:px-6">
                <div class="flex min-w-0 items-center gap-3">
                    <img
                        v-if="snapshot.company.logo_url"
                        :src="snapshot.company.logo_url"
                        :alt="snapshot.company.name"
                        class="h-10 w-10 rounded-[12px] bg-surface object-contain p-1"
                    />
                    <div class="min-w-0">
                        <h1 class="truncate font-display text-xl font-extrabold leading-tight">
                            {{ snapshot.company.name }}
                        </h1>
                        <p class="truncate text-xs text-white/85">
                            {{ cashierName }} ·
                            {{ snapshot.cash_session ? 'Caja abierta' : 'Caja sin abrir' }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        data-testid="pos-rate-chip"
                        class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold tabular-nums"
                        :class="
                            isRateMissing
                                ? 'bg-brand-soft text-brand'
                                : isRateStale
                                    ? 'bg-warning-soft text-warning'
                                    : 'bg-white/15 text-white'
                        "
                    >
                        <span
                            v-if="isRateMissing || isRateStale"
                            class="h-2 w-2 shrink-0 rounded-full"
                            :class="isRateMissing ? 'bg-brand' : 'bg-warning'"
                            aria-hidden="true"
                        />
                        {{ rateChipLabel }}
                    </span>

                    <SyncStatus
                        variant="chip"
                        :status="syncState"
                        :pending-count="pendingQueue.length"
                        on-dark
                    />

                    <NotificationsBell :online="isOnline" on-dark />

                    <button
                        v-if="deferredInstallPrompt"
                        type="button"
                        class="inline-flex min-h-12 items-center gap-1.5 rounded-full bg-accent px-3.5 py-1 text-xs font-bold text-on-accent"
                        @click="triggerInstallPwa"
                    >
                        <AppIcon name="download" :size="15" />
                        <span>Instalar POS</span>
                    </button>

                    <a
                        v-if="isOnline"
                        href="/admin"
                        data-testid="pos-dashboard-link"
                        class="inline-flex min-h-12 items-center rounded-full bg-white/15 px-3.5 py-1 text-xs font-semibold text-white hover:bg-white/25"
                    >
                        Dashboard
                    </a>
                </div>
            </div>

            <!-- Navegación desktop/tablet integrada en el shell (cero navegaciones Inertia offline) -->
            <nav
                v-if="snapshot.cash_session"
                aria-label="Secciones del POS"
                class="hidden border-t border-white/15 md:block"
            >
                <div class="mx-auto flex max-w-7xl items-center gap-2 px-6 py-2">
                    <button
                        type="button"
                        class="min-h-12 rounded-[12px] px-4 text-sm font-semibold transition"
                        :class="activeView === 'sell' || activeView === 'checkout' ? 'bg-white text-brand' : 'text-white/90 hover:bg-white/10'"
                        @click="activeView = 'sell'"
                    >
                        Vender
                    </button>
                    <button
                        type="button"
                        class="min-h-12 rounded-[12px] px-4 text-sm font-semibold transition"
                        :class="activeView === 'history' ? 'bg-white text-brand' : 'text-white/90 hover:bg-white/10'"
                        @click="activeView = 'history'"
                    >
                        Historial del turno
                        <span
                            v-if="pendingQueue.length > 0"
                            class="ml-1.5 rounded-full bg-accent px-2 py-0.5 text-xs font-bold text-on-accent"
                        >
                            {{ pendingQueue.length }}
                        </span>
                    </button>
                    <button
                        type="button"
                        class="min-h-12 rounded-[12px] px-4 text-sm font-semibold transition"
                        :class="activeView === 'cash' ? 'bg-white text-brand' : 'text-white/90 hover:bg-white/10'"
                        @click="activeView = 'cash'"
                    >
                        Cierre de caja
                    </button>
                </div>
            </nav>
        </header>

        <!-- Contenido principal -->
        <main class="mx-auto max-w-7xl scroll-pb-[calc(7.5rem+env(safe-area-inset-bottom))] px-4 pb-28 pt-4 sm:px-6 md:pb-8">
            <AppNotice
                v-if="isRateStale || isRateMissing"
                data-testid="pos-stale-rate-banner"
                :tone="isRateMissing ? 'error' : 'warning'"
                class="mb-4"
            >
                <span class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-surface/80 px-2.5 py-0.5 text-xs font-bold tabular-nums">
                        <span
                            class="h-2 w-2 shrink-0 rounded-full"
                            :class="isRateMissing ? 'bg-brand' : 'bg-warning'"
                            aria-hidden="true"
                        />
                        {{ rateChipLabel }}
                    </span>
                    <span>{{ staleRateMessage }}</span>
                    <a
                        v-if="canManageRates && isOnline"
                        href="/admin/exchange-rates"
                        data-testid="pos-register-rate-link"
                        class="inline-flex min-h-12 items-center font-bold underline decoration-2 underline-offset-2"
                    >
                        Registrar tasa manual
                    </a>
                </span>
            </AppNotice>

            <AppNotice
                v-if="feedbackNotice"
                :tone="feedbackNotice.tone"
                class="mb-4"
            >
                <div class="flex items-center justify-between gap-3">
                    <span>{{ feedbackNotice.message }}</span>
                    <button
                        type="button"
                        aria-label="Cerrar aviso"
                        class="inline-flex min-h-12 shrink-0 items-center px-2 text-xs font-semibold underline"
                        @click="feedbackNotice = null"
                    >
                        Cerrar
                    </button>
                </div>
            </AppNotice>

            <!--
                R4-002: solo la falta de tasa BCV reemplaza la sección; una cantidad o un pago en cero
                se avisan sin cerrar el formulario, para que el cajero pueda corregirlos.
            -->
            <AppNotice
                v-if="notQuotable !== null && !rateMissing && (activeView === 'sell' || activeView === 'checkout')"
                data-testid="pos-quote-notice"
                tone="warning"
                class="mb-4"
            >
                {{ notQuotableMessage }}
            </AppNotice>

            <!-- 1. APERTURA DE CAJA (si el cajero no tiene sesión abierta) -->
            <section
                v-if="!snapshot.cash_session"
                class="mx-auto max-w-lg rounded-[24px] border border-line bg-surface p-6"
            >
                <h2 class="font-display text-2xl font-bold text-ink">Abrir caja</h2>
                <p class="mt-1 text-sm text-ink-muted">
                    Registra tu fondo inicial opcional para empezar a vender en este turno.
                </p>

                <AppNotice v-if="!isOnline" tone="warning" class="mt-4">
                    Necesitas conexión al servidor para abrir una sesión de caja nueva.
                </AppNotice>

                <div v-else class="mt-5 space-y-4">
                    <div
                        v-for="method in snapshot.payment_methods.filter((m) => m.is_cash)"
                        :key="method.id"
                    >
                        <AppInput
                            :id="`open-amount-${method.id}`"
                            :model-value="openingAmounts[method.id] ?? ''"
                            :label="`Fondo inicial · ${method.name} (${method.currency})`"
                            placeholder="0,00"
                            numeric
                            inputmode="decimal"
                            enterkeyhint="next"
                            @update:model-value="(val) => (openingAmounts[method.id] = val)"
                        />
                    </div>

                    <AppInput
                        id="open-notes"
                        v-model="openingNotes"
                        label="Notas de apertura (opcional)"
                        placeholder="Turno mañana"
                        enterkeyhint="done"
                        @keydown.enter="onImeSafeEnter($event, openCashSession)"
                    />

                    <AppButton
                        variant="accent"
                        size="lg"
                        block
                        :disabled="submitting"
                        @click="openCashSession"
                    >
                        {{ submitting ? 'Abriendo caja…' : 'Abrir caja y comenzar a vender' }}
                    </AppButton>
                </div>
            </section>

            <!--
                Sin tasa BCV válida (C5, C9) el POS no cotiza: se muestra el aviso en lugar del
                ticket y del cobro, para no ofrecer totales que el servidor nunca aceptará.
            -->
            <section
                v-else-if="rateMissing && (activeView === 'sell' || activeView === 'checkout')"
                data-testid="pos-not-quotable"
                class="mx-auto max-w-lg rounded-[24px] border border-line bg-surface p-6"
            >
                <h2 class="font-display text-2xl font-bold text-ink">Venta sin cotizar</h2>
                <AppNotice tone="error" class="mt-3">
                    {{ notQuotableMessage }}
                </AppNotice>
            </section>

            <!-- 2. VENTA: CATÁLOGO + PANEL DE TICKET (m-vender.html + d-pos.html) -->
            <section
                v-else-if="activeView === 'sell'"
                data-testid="pos-sell-layout"
                class="grid grid-cols-1 gap-5 md:grid-cols-12"
            >
                <!-- Columna catálogo (Container Query para adaptar columnas al ancho real disponible, A4) -->
                <div
                    data-testid="pos-catalog-column"
                    class="@container/catalog min-w-0 space-y-4 md:col-span-7 xl:col-span-8"
                >
                    <!-- Buscador + Escáner EAN-13 -->
                    <div class="flex items-stretch gap-2.5">
                        <div class="relative flex-1">
                            <input
                                v-model="searchQuery"
                                type="search"
                                aria-label="Buscar producto o código PLU"
                                placeholder="Buscar corte, producto o PLU…"
                                autocomplete="off"
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                class="h-[52px] w-full rounded-[14px] border-2 border-line bg-surface pl-11 pr-4 text-base text-ink placeholder:text-ink-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/25"
                            />
                            <span class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-ink-muted">
                                <AppIcon name="search" class="h-5 w-5" />
                            </span>
                        </div>

                        <AppButton
                            variant="outline"
                            size="md"
                            aria-label="Leer etiqueta de balanza EAN-13"
                            @click="openBarcodeScannerSheet"
                        >
                            <AppIcon name="scan-barcode" class="h-5 w-5" />
                            <span class="hidden sm:inline">Etiqueta</span>
                        </AppButton>
                    </div>

                    <!-- Filtros de categoría (ProductCategory reales) + Lista de precios (BR-04) -->
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap gap-2" role="group" aria-label="Categorías">
                            <button
                                v-for="cat in [
                                    { value: 'all', label: 'Todos' },
                                    { value: 'natural_meat', label: 'Carnes naturales' },
                                    { value: 'charcuteria', label: 'Charcutería' },
                                    { value: 'other', label: 'Otros' },
                                ]"
                                :key="cat.value"
                                type="button"
                                class="min-h-12 rounded-full border px-4 text-sm font-semibold transition"
                                :class="
                                    categoryFilter === cat.value
                                        ? 'border-brand bg-brand text-white'
                                        : 'border-line bg-surface text-ink hover:border-brand/50'
                                "
                                @click="categoryFilter = cat.value as CategoryFilter"
                            >
                                {{ cat.label }}
                            </button>
                        </div>

                        <div class="w-44">
                            <SegmentedControl
                                v-model="priceList"
                                aria-label="Lista de precios"
                                :options="[
                                    { value: 'detail', label: 'Detal' },
                                    { value: 'wholesale', label: 'Mayor' },
                                ]"
                            />
                        </div>
                    </div>

                    <!-- Grilla de productos (columnas guiadas por @container/catalog) -->
                    <div
                        v-if="filteredProducts.length > 0"
                        data-testid="pos-product-grid"
                        class="grid grid-cols-2 gap-3 @[500px]/catalog:grid-cols-3 @[740px]/catalog:grid-cols-4"
                    >
                        <ProductTile
                            v-for="(product, index) in filteredProducts"
                            :key="product.id"
                            :class="index >= 8 ? '[content-visibility:auto] [contain-intrinsic-size:auto_148px]' : undefined"
                            :name="product.name"
                            :price-usd="catalogPriceByProduct.get(product.id) ?? formatCatalogPrice(product, priceList)"
                            :unit="product.unit"
                            :stock="product.stock"
                            :is-exempt="product.is_tax_exempt"
                            :tax-rate="product.tax_rate"
                            :plu-code="product.plu_code"
                            :image-url="product.image_url"
                            :in-cart-quantity="cartQuantityForProduct(product.id)"
                            :selected="cartQuantityByProduct.has(product.id)"
                            @select="openProductSheet(product)"
                        />
                    </div>

                    <div
                        v-else
                        class="rounded-[20px] border border-line bg-surface p-8 text-center text-sm text-ink-muted"
                    >
                        No hay productos activos que coincidan con tu búsqueda.
                    </div>
                </div>

                <!-- Columna Ticket / Carrito (visible junto al catálogo desde tablet 768px, A4) -->
                <aside class="min-w-0 md:col-span-5 xl:col-span-4">
                    <div class="receipt-paper sticky top-4 my-2 flex flex-col px-4 py-5 sm:px-5 sm:py-6">
                        <!-- Cliente (BR-23) -->
                        <div class="flex items-center justify-between gap-2 border-b border-dashed border-line pb-3">
                            <div class="min-w-0">
                                <p class="text-[11px] font-semibold tracking-wider text-ink-muted uppercase">
                                    Cliente (obligatorio)
                                </p>
                                <p
                                    class="truncate text-sm font-bold"
                                    :class="selectedCustomer ? 'text-ink' : 'text-warning'"
                                >
                                    {{ selectedCustomer ? selectedCustomer.name : 'Sin cliente seleccionado' }}
                                </p>
                                <p v-if="selectedCustomer" class="text-xs text-ink-muted tabular-nums">
                                    {{ selectedCustomer.document_id }}
                                </p>
                            </div>
                            <AppButton variant="neutral" size="md" @click="customerSheetOpen = true">
                                {{ selectedCustomer ? 'Cambiar' : 'Seleccionar' }}
                            </AppButton>
                        </div>

                        <!-- Líneas del carrito -->
                        <div class="my-3 max-h-[340px] flex-1 overflow-y-auto">
                            <div v-if="provisionalSale.lines.length === 0" class="py-10 text-center text-sm text-ink-muted">
                                Toca un producto para pesar o agregar al ticket.
                            </div>

                            <ul v-else class="divide-y divide-dashed divide-line-soft">
                                <li
                                    v-for="(line, idx) in provisionalSale.lines"
                                    :key="cart[idx]?.key ?? idx"
                                    class="flex items-center justify-between gap-2 py-2"
                                >
                                    <button
                                        type="button"
                                        data-testid="edit-cart-line"
                                        :aria-label="`Editar cantidad de ${line.productName}`"
                                        class="flex min-h-12 min-w-0 flex-1 cursor-pointer flex-col justify-center rounded-[10px] px-1.5 text-left transition-colors hover:bg-canvas focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                        @click="openCartLineForEdit(cart[idx])"
                                    >
                                        <div class="flex items-center gap-1.5">
                                            <p class="truncate text-sm font-semibold text-ink">{{ line.productName }}</p>
                                            <TaxBadge :is-exempt="line.isTaxExempt" :tax-rate="line.taxRate" compact />
                                        </div>
                                        <p class="text-xs text-ink-muted tabular-nums">
                                            {{ line.unit === 'piece' ? `${Number(line.quantity)} und` : `${formatKg(line.quantity)} kg` }}
                                            · $ {{ formatMoney(line.unitPriceUsd) }}
                                        </p>
                                    </button>
                                    <div class="flex shrink-0 items-center gap-1.5 text-right tabular-nums">
                                        <div>
                                            <p class="text-sm font-bold text-ink">Bs {{ formatMoney(line.lineSubtotalVes) }}</p>
                                            <p class="text-xs text-ink-muted">$ {{ formatMoney(line.lineSubtotalUsd) }}</p>
                                        </div>
                                        <button
                                            type="button"
                                            aria-label="Quitar artículo"
                                            class="inline-flex h-12 w-12 items-center justify-center rounded-[12px] text-ink-muted hover:bg-brand-soft hover:text-brand"
                                            @click="removeCartLine(cart[idx].key)"
                                        >
                                            <AppIcon name="trash" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </li>
                            </ul>
                        </div>

                        <!-- Totales fiscales + CTA Cobrar -->
                        <div class="border-t border-dashed border-line pt-3">
                            <dl class="space-y-1 text-xs tabular-nums">
                                <div class="flex justify-between text-ink-muted">
                                    <dt>Exento (E)</dt>
                                    <dd class="font-semibold text-ink">Bs {{ formatMoney(provisionalSale.exemptSubtotalVes) }}</dd>
                                </div>
                                <div v-if="Number(provisionalSale.taxableSubtotalVes) > 0" class="flex justify-between text-ink-muted">
                                    <dt>Base imponible + IVA</dt>
                                    <dd class="font-semibold text-ink">
                                        Bs {{ formatMoney(provisionalSale.taxableSubtotalVes) }} + Bs {{ formatMoney(provisionalSale.taxTotalVes) }}
                                    </dd>
                                </div>
                            </dl>

                            <div class="mt-3 flex items-end justify-between border-t border-dashed border-line pt-3 tabular-nums">
                                <span class="text-sm font-bold text-ink">Total</span>
                                <div class="flex min-w-0 flex-col text-right">
                                    <strong class="font-display text-[22px] font-bold text-brand-strong">
                                        Bs {{ formatMoney(provisionalSale.totalVes) }}
                                    </strong>
                                    <span class="text-[13px] text-ink-muted">
                                        Ref. $ {{ formatMoney(provisionalSale.totalUsd) }} · tasa {{ formatMoney(provisionalSale.exchangeRate) }}
                                    </span>
                                </div>
                            </div>

                            <p class="mt-2.5 text-center text-[11px] text-ink-muted">
                                El ticket no es comprobante fiscal
                            </p>

                            <div class="mt-3 flex gap-2">
                                <AppButton
                                    v-if="cart.length > 0"
                                    variant="neutral"
                                    size="lg"
                                    @click="clearCart"
                                >
                                    Vaciar
                                </AppButton>
                                <AppButton
                                    variant="accent"
                                    size="lg"
                                    block
                                    :disabled="cart.length === 0"
                                    @click="goToCheckout"
                                >
                                    Cobrar
                                </AppButton>
                            </div>
                        </div>
                    </div>
                </aside>
            </section>

            <!-- 3. COBRO MIXTO + VUELTO + TALONARIO MANUAL OPCIONAL (m-cobro.html) -->
            <section
                v-else-if="activeView === 'checkout'"
                class="mx-auto max-w-3xl space-y-4 pb-8 lg:pb-32"
            >
                <!-- Cabecera de total -->
                <div class="rounded-[24px] bg-brand p-5 text-white">
                    <div class="flex items-center justify-between gap-3">
                        <button
                            type="button"
                            class="inline-flex min-h-12 items-center gap-1.5 rounded-[12px] bg-white/15 px-4 text-sm font-semibold text-white hover:bg-white/25"
                            @click="activeView = 'sell'"
                        >
                            Volver al ticket
                        </button>
                        <span class="text-xs font-semibold text-white/85 tabular-nums">
                            {{ cart.length }} línea(s) · {{ priceList === 'wholesale' ? 'Mayor' : 'Detal' }}
                        </span>
                    </div>

                    <div class="mt-4 flex flex-wrap items-end justify-between gap-3 tabular-nums">
                        <div>
                            <p class="text-xs font-semibold tracking-wider text-white/80 uppercase">Total a cobrar</p>
                            <p class="font-display text-4xl font-extrabold leading-none">
                                Bs {{ formatMoney(provisionalSale.totalVes) }}
                            </p>
                            <p class="mt-1 text-sm text-white/90">
                                Ref. $ {{ formatMoney(provisionalSale.totalUsd) }} · tasa {{ formatMoney(provisionalSale.exchangeRate) }}
                            </p>
                        </div>
                        <div class="text-right text-xs text-white/85">
                            <p>Exento: Bs {{ formatMoney(provisionalSale.exemptSubtotalVes) }}</p>
                            <p v-if="Number(provisionalSale.taxTotalVes) > 0">
                                Base: Bs {{ formatMoney(provisionalSale.taxableSubtotalVes) }} · IVA: Bs {{ formatMoney(provisionalSale.taxTotalVes) }}
                            </p>
                            <p
                                v-if="snapshot.settings.igtf_enabled && Number(provisionalSale.igtfAmountVes) > 0"
                                class="mt-1 inline-block rounded-full bg-accent px-2.5 py-0.5 font-bold text-on-accent"
                            >
                                IGTF ({{ formatMoney(provisionalSale.igtfRate) }}%): Bs {{ formatMoney(provisionalSale.igtfAmountVes) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Cliente obligatorio antes de cerrar la compra (BR-23) -->
                <div
                    data-testid="checkout-customer-card"
                    class="rounded-[24px] border bg-surface p-5"
                    :class="selectedCustomer ? 'border-line' : 'border-warning bg-warning-soft/40'"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-xs font-bold tracking-wider text-ink-muted uppercase">
                                Cliente (obligatorio)
                            </p>
                            <template v-if="selectedCustomer">
                                <p class="mt-0.5 truncate text-base font-bold text-ink">
                                    {{ selectedCustomer.name }}
                                </p>
                                <p class="text-xs text-ink-muted tabular-nums">
                                    {{ selectedCustomer.document_id }}
                                </p>
                            </template>
                            <p v-else class="mt-0.5 text-sm font-semibold text-warning">
                                Debe seleccionar o registrar un cliente antes de confirmar la venta.
                            </p>
                        </div>
                        <AppButton
                            :variant="selectedCustomer ? 'neutral' : 'primary'"
                            size="md"
                            data-testid="checkout-select-customer"
                            @click="customerSheetOpen = true"
                        >
                            {{ selectedCustomer ? 'Cambiar' : 'Seleccionar o registrar cliente' }}
                        </AppButton>
                    </div>

                    <!-- Condición Contado / Crédito (BR-29: solo con conexión, permiso y cliente autorizado) -->
                    <div v-if="canUseCreditForCurrentSale" class="mt-4 border-t border-line-soft pt-4">
                        <p class="mb-2 text-xs font-bold tracking-wider text-ink-muted uppercase">
                            Condición de pago
                        </p>
                        <SegmentedControl
                            v-model="paymentCondition"
                            data-testid="payment-condition-toggle"
                            aria-label="Condición de pago"
                            :options="[
                                { value: 'cash', label: 'Contado' },
                                { value: 'credit', label: 'Crédito' },
                            ]"
                        />

                        <div
                            v-if="paymentCondition === 'credit'"
                            data-testid="credit-summary-card"
                            class="mt-3 space-y-2 rounded-[16px] bg-canvas p-3.5 text-xs tabular-nums"
                        >
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <div>
                                    <p class="text-ink-muted">Saldo actual</p>
                                    <p class="font-bold text-ink">{{ formatMoney(creditBalanceUsd, 'USD') }}</p>
                                    <p v-if="creditUsdToBs(creditBalanceUsd)" class="text-[11px] text-ink-muted">
                                        {{ creditUsdToBs(creditBalanceUsd) }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-ink-muted">Límite</p>
                                    <p class="font-bold text-ink">
                                        {{ creditLimitUsd !== null ? formatMoney(creditLimitUsd, 'USD') : 'Sin límite' }}
                                    </p>
                                    <p v-if="creditLimitUsd !== null && creditUsdToBs(creditLimitUsd)" class="text-[11px] text-ink-muted">
                                        {{ creditUsdToBs(creditLimitUsd) }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-ink-muted">Disponible</p>
                                    <p class="font-bold text-ink">
                                        {{ creditAvailableUsd !== null ? formatMoney(creditAvailableUsd, 'USD') : 'Sin límite' }}
                                    </p>
                                    <p v-if="creditAvailableUsd !== null && creditUsdToBs(creditAvailableUsd)" class="text-[11px] text-ink-muted">
                                        {{ creditUsdToBs(creditAvailableUsd) }}
                                    </p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line-soft pt-2">
                                <span class="font-semibold text-ink-muted">Financiado en esta venta:</span>
                                <div class="text-right">
                                    <span class="font-display text-base font-bold text-brand-strong">
                                        {{ formatMoney(provisionalSale.creditAmountUsd, 'USD') }}
                                    </span>
                                    <p v-if="creditUsdToBs(provisionalSale.creditAmountUsd)" class="text-[11px] text-ink-muted">
                                        {{ creditUsdToBs(provisionalSale.creditAmountUsd) }}
                                    </p>
                                </div>
                            </div>

                            <div v-if="creditOverdueCount > 0" class="pt-1">
                                <StatusBadge tone="warning">
                                    Saldo vencido: {{ formatMoney(creditOverdueUsd, 'USD') }}
                                    <template v-if="creditUsdToBs(creditOverdueUsd)">
                                        ({{ creditUsdToBs(creditOverdueUsd) }})
                                    </template>
                                </StatusBadge>
                            </div>

                            <AppNotice v-if="exceedsCreditLimit" tone="error" class="mt-2">
                                Esta venta supera el límite de crédito del cliente. Requiere autorización.
                            </AppNotice>

                            <AppNotice v-if="creditInitialPaymentCoversTotal" tone="warning" class="mt-2">
                                El pago inicial ya cubre el total de la venta; cambia la condición a Contado.
                            </AppNotice>
                        </div>
                    </div>

                    <div
                        v-else-if="creditBlockedOffline"
                        class="mt-4 border-t border-line-soft pt-4"
                    >
                        <AppNotice tone="warning" data-testid="credit-offline-notice">
                            Crédito no disponible sin conexión. Conéctate para vender a crédito; mientras tanto solo puedes cobrar de contado.
                        </AppNotice>
                    </div>
                </div>

                <!-- Métodos de pago configurados (cuadrícula de 3) -->
                <div class="rounded-[24px] border border-line bg-surface p-5">
                    <h2 class="text-sm font-bold tracking-wider text-ink-muted uppercase">
                        Métodos de pago
                    </h2>

                    <div class="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                        <PaymentMethodTile
                            v-for="method in snapshot.payment_methods"
                            :key="method.id"
                            :name="method.name"
                            :currency="method.currency"
                            :icon="method.icon"
                            :active="selectedMethodId === method.id"
                            :requires-reference="method.requires_reference"
                            :applies-igtf="snapshot.settings.igtf_enabled && method.applies_igtf"
                            @select="selectPaymentMethod(method)"
                        />
                    </div>

                    <!-- Captura de monto del método seleccionado -->
                    <div v-if="selectedMethod" class="mt-4 rounded-[18px] bg-canvas p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm font-bold text-ink">
                                {{ selectedMethod.name }} ({{ selectedMethod.currency }})
                            </p>
                            <button
                                type="button"
                                class="inline-flex min-h-12 items-center rounded-[10px] px-2 text-xs font-bold text-brand underline"
                                @click="fillRemainingForSelectedMethod"
                            >
                                Completar restante (
                                {{
                                    selectedMethod.currency === 'USD'
                                        ? `$ ${formatMoney(provisionalSale.remainingUsd)}`
                                        : `Bs ${formatMoney(provisionalSale.remainingVes)}`
                                }})
                            </button>
                        </div>

                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <AppInput
                                id="payment-amount"
                                v-model="paymentAmountInput"
                                :label="`Monto en ${selectedMethod.currency}`"
                                placeholder="0,00"
                                numeric
                                inputmode="decimal"
                                :enterkeyhint="selectedMethod.requires_reference ? 'next' : 'done'"
                                @keydown.enter="onImeSafeEnter($event, addDraftPayment)"
                            />
                            <AppInput
                                v-if="selectedMethod.requires_reference"
                                id="payment-reference"
                                v-model="paymentReferenceInput"
                                label="Referencia / últimos dígitos"
                                placeholder="Ej. 0412"
                                enterkeyhint="done"
                                @keydown.enter="onImeSafeEnter($event, addDraftPayment)"
                            />
                        </div>

                        <div class="mt-3">
                            <AppButton variant="primary" size="md" block @click="addDraftPayment">
                                Agregar pago
                            </AppButton>
                        </div>
                    </div>
                </div>

                <!-- Lista de pagos + barra Cubierto -->
                <div class="rounded-[24px] border border-line bg-surface p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-ink">Pagos registrados</h3>
                        <StatusBadge :tone="provisionalSale.isCovered ? 'success' : 'warning'">
                            {{ provisionalSale.isCovered ? 'Cubierto' : `Falta Bs ${formatMoney(provisionalSale.remainingVes)}` }}
                        </StatusBadge>
                    </div>

                    <ProgressBar
                        class="mt-3"
                        :segments="[{ percent: coveredPercent, tone: provisionalSale.isCovered ? 'success' : 'accent' }]"
                        :label="`Cubierto ${coveredPercent}%`"
                    />

                    <ul v-if="provisionalSale.payments.length > 0" class="mt-3 divide-y divide-line-soft">
                        <li
                            v-for="(p, idx) in provisionalSale.payments"
                            :key="draftPayments[idx]?.id ?? idx"
                            class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm tabular-nums"
                        >
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-semibold text-ink">
                                    {{ paymentMethodById.get(p.paymentMethodId)?.name }}
                                </p>
                                <p v-if="p.reference" class="truncate text-xs text-ink-muted">Ref. {{ p.reference }}</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-3 text-right">
                                <div>
                                    <p class="font-bold text-ink">
                                        {{ p.currency === 'USD' ? `$ ${formatMoney(p.amount)}` : `Bs ${formatMoney(p.amount)}` }}
                                    </p>
                                    <p class="text-xs text-ink-muted">
                                        {{ p.currency === 'USD' ? `Bs ${formatMoney(p.equivalentVes)}` : `$ ${formatMoney(p.equivalentUsd)}` }}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    aria-label="Quitar pago"
                                    class="inline-flex h-12 w-12 items-center justify-center rounded-[12px] text-ink-muted hover:bg-brand-soft hover:text-brand"
                                    @click="removeDraftPayment(draftPayments[idx].id)"
                                >
                                    <AppIcon name="x" class="h-4 w-4" />
                                </button>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-sm text-ink-muted">
                        Agrega uno o más métodos de pago para cubrir la venta.
                    </p>

                    <!-- Vuelto en otra moneda (BR-19, DEC-05) -->
                    <div
                        v-if="Number(provisionalSale.changeEquivalentVes) > 0"
                        class="mt-4 rounded-[18px] bg-accent-soft p-4 text-on-accent-soft"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p class="text-xs font-bold tracking-wider uppercase">Vuelto a entregar</p>
                                <p class="mt-0.5 font-display text-2xl font-extrabold text-on-accent tabular-nums">
                                    {{
                                        changeCurrency === 'USD'
                                            ? `$ ${formatMoney(provisionalSale.changeAmount)}`
                                            : `Bs ${formatMoney(provisionalSale.changeAmount)}`
                                    }}
                                </p>
                                <p class="text-xs tabular-nums">
                                    Equivalente:
                                    {{
                                        changeCurrency === 'USD'
                                            ? `Bs ${formatMoney(provisionalSale.changeEquivalentVes)}`
                                            : `$ ${formatMoney(provisionalSale.changeEquivalentUsd)}`
                                    }}
                                </p>
                            </div>

                            <div class="w-40">
                                <SegmentedControl
                                    v-model="changeCurrency"
                                    tone="translucent"
                                    aria-label="Moneda del vuelto"
                                    :options="[
                                        { value: 'VES', label: 'Bs' },
                                        { value: 'USD', label: 'USD' },
                                    ]"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Talonario manual opcional (BR-25, DEC-07) -->
                <div
                    ref="manualInvoiceCardRef"
                    class="scroll-mb-32 rounded-[24px] border border-line bg-surface p-5"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-bold text-ink">
                                Talonario manual
                                <span v-if="!snapshot.settings.require_manual_invoice" class="font-normal text-ink-muted">
                                    (opcional)
                                </span>
                            </h3>
                            <p class="text-xs text-ink-muted">
                                Registra el n.º de factura y n.º de control si emites documento de talonario ahora.
                            </p>
                        </div>
                        <button
                            v-if="!snapshot.settings.require_manual_invoice"
                            type="button"
                            class="inline-flex min-h-12 shrink-0 items-center rounded-[10px] px-2 text-xs font-bold text-brand underline"
                            @click="toggleManualInvoiceFields"
                        >
                            {{ showManualInvoiceFields ? 'Ocultar' : 'Cargar ahora' }}
                        </button>
                    </div>

                    <div v-if="showManualInvoiceFields" class="mt-4 space-y-3">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <AppInput
                                id="manual-invoice-number"
                                v-model="invoiceNumberInput"
                                label="N.º de factura"
                                placeholder="Ej. 0001245"
                            />
                            <AppInput
                                id="manual-control-number"
                                v-model="controlNumberInput"
                                label="N.º de control"
                                placeholder="Ej. 00-001245"
                            />
                        </div>

                        <AppNotice v-if="isAfterManualBookletDeadline" tone="warning">
                            Desde el 19/04/2027 el facturero manual caducó: este registro se marcará como formato de contingencia.
                        </AppNotice>

                        <AppNotice v-if="isInvoiceNumberDuplicate" tone="warning">
                            Atención: el número de factura o control ya fue registrado anteriormente. Verifica el talonario.
                        </AppNotice>
                    </div>
                </div>

                <!-- Barra fija inferior de confirmación -->
                <StickyActionBar>
                    <template v-if="paymentError" #notice>
                        <AppNotice tone="error">{{ paymentError }}</AppNotice>
                    </template>
                    <AppButton
                        :variant="exceedsCreditLimit ? 'primary' : 'accent'"
                        size="lg"
                        block
                        data-testid="confirm-sale-submit"
                        :disabled="!canSubmitCheckout"
                        @click="handleConfirmCheckoutClick"
                    >
                        {{
                            submitting
                                ? 'Confirmando…'
                                : !selectedCustomer
                                    ? 'Selecciona o registra un cliente para confirmar'
                                    : paymentCondition === 'credit' && exceedsCreditLimit
                                        ? (canOverrideCredit ? 'Autorizar y confirmar venta' : 'Pedir autorización')
                                        : paymentCondition === 'credit'
                                            ? 'Confirmar venta a crédito'
                                            : isOnline
                                                ? 'Confirmar venta'
                                                : 'Guardar venta sin conexión'
                        }}
                    </AppButton>
                </StickyActionBar>
            </section>

            <!-- 4. RECIBO POST-VENTA (BR-22) -->
            <section v-else-if="activeView === 'receipt' && currentReceipt" class="mx-auto max-w-lg space-y-4">
                <SaleReceipt :sale="currentReceipt" :company="snapshot.company" />

                <div class="flex flex-wrap gap-3">
                    <AppButton variant="accent" size="lg" block @click="activeView = 'sell'">
                        Nueva venta
                    </AppButton>

                    <AppButton
                        v-if="currentReceipt.id && !currentReceipt.fiscal_document && isOnline"
                        variant="outline"
                        size="md"
                        block
                        @click="attachInvoiceOpen = true"
                    >
                        Cargar n.º de talonario
                    </AppButton>
                </div>

                <div
                    v-if="currentReceipt.fiscal_document"
                    class="rounded-[18px] border border-line bg-surface p-4 text-xs text-ink-muted"
                >
                    <p class="font-bold text-ink">Registro de talonario asociado</p>
                    <p class="mt-1 tabular-nums">
                        N.º documento: {{ currentReceipt.fiscal_document.invoice_number }} · Control:
                        {{ currentReceipt.fiscal_document.control_number }}
                    </p>
                    <AppNotice v-if="currentReceipt.fiscal_document.is_contingency" tone="warning" class="mt-2">
                        Registrado como formato de contingencia (posterior al 18/04/2027).
                    </AppNotice>
                    <AppNotice v-if="currentReceipt.fiscal_document.is_duplicate_number" tone="warning" class="mt-2">
                        Este número de talonario fue marcado como repetido.
                    </AppNotice>
                </div>
            </section>

            <!-- 5. HISTORIAL DEL TURNO + COLA OFFLINE (BR-26) -->
            <section v-else-if="activeView === 'history'" class="mx-auto max-w-3xl space-y-4">
                <div class="flex items-center justify-between">
                    <h2 class="font-display text-2xl font-bold text-ink">Historial del turno</h2>
                    <AppButton
                        v-if="isOnline && pendingQueue.length > 0"
                        variant="accent"
                        size="md"
                        @click="runSync"
                    >
                        Sincronizar ({{ pendingQueue.length }})
                    </AppButton>
                </div>

                <!-- Cola pendiente sin conexión -->
                <div v-if="pendingQueue.length > 0" class="rounded-[24px] border border-warning/40 bg-warning-soft/50 p-4">
                    <h3 class="text-sm font-bold text-warning">
                        Pendientes de sincronizar ({{ pendingQueue.length }})
                    </h3>
                    <ul class="mt-2 divide-y divide-line-soft">
                        <li
                            v-for="item in pendingQueue"
                            :key="item.client_uuid"
                            class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-bold text-ink">{{ item.receipt_preview.code }}</p>
                                <p class="break-words text-xs text-ink-muted">
                                    {{ formatTime(item.created_at) }}
                                    <span v-if="item.last_error" class="text-brand"> · {{ item.last_error }}</span>
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-bold text-ink tabular-nums">
                                    Bs {{ formatMoney(item.receipt_preview.total_ves) }}
                                </span>
                                <AppButton
                                    variant="neutral"
                                    size="md"
                                    @click="
                                        currentReceipt = item.receipt_preview;
                                        activeView = 'receipt';
                                    "
                                >
                                    Ver
                                </AppButton>
                                <AppButton
                                    v-if="item.status === 'error' && isOnline"
                                    variant="neutral"
                                    size="md"
                                    data-testid="retry-offline-sale"
                                    @click="runSync()"
                                >
                                    Reintentar
                                </AppButton>
                                <AppButton
                                    v-if="item.status === 'error'"
                                    variant="danger"
                                    size="md"
                                    data-testid="discard-offline-sale"
                                    @click="discardPendingError(item.client_uuid)"
                                >
                                    Descartar
                                </AppButton>
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Ventas confirmadas en servidor -->
                <div class="rounded-[24px] border border-line bg-surface p-4 sm:p-5">
                    <ul v-if="sessionSales.length > 0" class="divide-y divide-line-soft">
                        <li
                            v-for="sale in sessionSales"
                            :key="sale.client_uuid"
                            class="flex flex-wrap items-center justify-between gap-3 py-3"
                        >
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-bold text-ink tabular-nums">{{ sale.code }}</p>
                                    <StatusBadge v-if="sale.has_sync_discrepancy" tone="warning">
                                        Diferencia registrada
                                    </StatusBadge>
                                    <StatusBadge v-if="sale.needs_inventory_adjustment" tone="warning">
                                        Ajuste pendiente
                                    </StatusBadge>
                                    <StatusBadge v-if="sale.status === 'voided'" tone="danger">
                                        Anulada
                                    </StatusBadge>
                                </div>
                                <p class="text-xs text-ink-muted">
                                    {{ formatTime(sale.sold_at) }} · {{ sale.customer?.name ?? 'Consumidor final' }}
                                </p>
                            </div>

                            <div class="flex items-center gap-3">
                                <div class="text-right tabular-nums">
                                    <p class="text-sm font-bold text-ink">Bs {{ formatMoney(sale.total_ves) }}</p>
                                    <p class="text-xs text-ink-muted">$ {{ formatMoney(sale.total_usd) }}</p>
                                </div>
                                <AppButton
                                    variant="neutral"
                                    size="md"
                                    @click="
                                        currentReceipt = sale;
                                        activeView = 'receipt';
                                    "
                                >
                                    Ver recibo
                                </AppButton>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="py-8 text-center text-sm text-ink-muted">
                        Todavía no hay ventas confirmadas en esta sesión de caja.
                    </p>
                </div>
            </section>

            <!-- 6. CIERRE DE CAJA (BR-21 + bloqueo BR-26) -->
            <section v-else-if="activeView === 'cash'" class="mx-auto max-w-3xl space-y-4">
                <h2 class="font-display text-2xl font-bold text-ink">Cierre de caja</h2>

                <!-- Bloqueo obligatorio por BR-26 -->
                <AppNotice v-if="pendingQueue.length > 0" tone="warning" data-testid="offline-close-blocker">
                    Hay {{ pendingQueue.length }} ventas sin sincronizar. Conéctate para cerrar la caja.
                </AppNotice>

                <AppNotice v-else-if="!isOnline" tone="warning">
                    Necesita conexión para consultar el cuadre y cerrar la caja.
                </AppNotice>

                <div class="rounded-[24px] border border-line bg-surface p-5">
                    <div
                        v-if="loadingCashSummary"
                        data-testid="cash-summary-skeleton"
                        class="space-y-4"
                        role="status"
                        aria-live="polite"
                    >
                        <span class="sr-only">Calculando montos esperados por método de pago…</span>
                        <div class="h-[132px] animate-pulse rounded-[18px] bg-canvas" />
                        <div class="h-[132px] animate-pulse rounded-[18px] bg-canvas" />
                    </div>

                    <div v-else class="space-y-4">
                        <div
                            v-for="row in cashExpectedRows"
                            :key="row.payment_method_id"
                            class="rounded-[18px] border border-line-soft bg-canvas/50 p-4"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="font-bold text-ink">{{ row.name }} ({{ row.currency }})</p>
                                    <p class="text-xs text-ink-muted tabular-nums">
                                        Fondo {{ formatMoney(row.opening_amount) }} + Ingresos {{ formatMoney(row.payments_in) }}
                                        − Vueltos {{ formatMoney(row.change_out) }}
                                    </p>
                                </div>
                                <div class="text-right tabular-nums">
                                    <p class="text-[11px] font-semibold tracking-wider text-ink-muted uppercase">Esperado</p>
                                    <p class="font-display text-lg font-bold text-ink">
                                        {{ row.currency === 'USD' ? `$ ${formatMoney(row.expected_amount)}` : `Bs ${formatMoney(row.expected_amount)}` }}
                                    </p>
                                </div>
                            </div>

                            <div class="mt-3 grid grid-cols-1 items-end gap-3 sm:grid-cols-2">
                                <AppInput
                                    :id="`counted-${row.payment_method_id}`"
                                    :model-value="countedAmounts[row.payment_method_id] ?? ''"
                                    :label="`Contado (${row.currency})`"
                                    placeholder="0,00"
                                    numeric
                                    inputmode="decimal"
                                    enterkeyhint="next"
                                    @update:model-value="(val) => (countedAmounts[row.payment_method_id] = val)"
                                />

                                <div class="flex items-center justify-between rounded-[12px] bg-surface px-3.5 py-2.5 text-sm tabular-nums">
                                    <span class="text-ink-muted">Diferencia</span>
                                    <StatusBadge
                                        :tone="differenceForMethod(row) === '0.00' ? 'success' : 'warning'"
                                    >
                                        {{ formatMoney(differenceForMethod(row)) }}
                                    </StatusBadge>
                                </div>
                            </div>
                        </div>

                        <AppInput
                            id="closing-notes"
                            v-model="closingNotes"
                            label="Observaciones de cierre (opcional)"
                            placeholder="Ej. Sin novedades"
                            enterkeyhint="done"
                        />

                        <AppNotice v-if="cashCloseError" tone="error">
                            {{ cashCloseError }}
                        </AppNotice>

                        <AppButton
                            variant="accent"
                            size="lg"
                            block
                            data-testid="close-cash-submit"
                            :disabled="pendingQueue.length > 0 || !isOnline || submitting"
                            @click="closeCashSession"
                        >
                            {{ submitting ? 'Cerrando caja…' : 'Cerrar caja' }}
                        </AppButton>
                    </div>
                </div>
            </section>
        </main>

        <!-- Navegación inferior en móvil (< 768px) -->
        <div v-if="snapshot.cash_session && activeView !== 'checkout'" class="md:hidden">
            <BottomNav
                :items="bottomNavItems"
                :active-key="activeView === 'receipt' ? 'history' : activeView"
                @select="
                    (key) => {
                        if (key === 'checkout') goToCheckout();
                        else activeView = key as ActiveView;
                    }
                "
            />
        </div>

        <!-- Hoja inferior de pesaje / piezas / etiqueta EAN-13 (m-vender.html) -->
        <BottomSheet
            v-model:open="weighSheetOpen"
            :title="activeProduct ? activeProduct.name : 'Leer etiqueta de balanza'"
            :subtitle="
                activeProduct
                    ? `${formatCatalogPrice(activeProduct, priceList)} / ${activeProduct.unit === 'piece' ? 'und' : 'kg'}`
                    : `EAN-13 con prefijo ${snapshot.settings.scale_ean13_prefix}`
            "
        >
            <div class="space-y-4">
                <div
                    v-if="activeProduct?.image_url"
                    class="overflow-hidden rounded-[16px] bg-canvas"
                >
                    <img
                        :src="activeProduct.image_url"
                        :alt="activeProduct.name"
                        class="h-32 w-full object-cover"
                    />
                </div>

                <SegmentedControl
                    v-if="!activeProduct || activeProduct.unit === 'kg'"
                    v-model="weighMode"
                    aria-label="Modo de captura de peso"
                    :options="[
                        { value: 'manual', label: 'Digitar peso', disabled: !activeProduct },
                        { value: 'barcode', label: 'Leer etiqueta' },
                    ]"
                />

                <!-- Modo etiqueta EAN-13 -->
                <div v-if="weighMode === 'barcode'" class="space-y-3">
                    <AppInput
                        id="scale-barcode-input"
                        v-model="barcodeInput"
                        label="Código EAN-13 (13 dígitos)"
                        :placeholder="`${snapshot.settings.scale_ean13_prefix}0010501250X`"
                        inputmode="numeric"
                        @keyup.enter="applyScaleBarcode"
                    />
                    <AppNotice v-if="barcodeError" tone="error">
                        {{ barcodeError }}
                    </AppNotice>
                    <AppButton variant="primary" size="lg" block @click="applyScaleBarcode">
                        Leer código de balanza
                    </AppButton>
                </div>

                <!-- Modo teclado numérico -->
                <div v-else-if="activeProduct" class="space-y-4">
                    <WeightDisplay
                        :value="keypadInput"
                        :unit="activeProduct.unit === 'piece' ? 'und' : 'kg'"
                        :subtotal-usd="weighPreview.usd ?? undefined"
                        :subtotal-bs="weighPreview.bs ?? undefined"
                    />

                    <NumericKeypad
                        :allow-decimal="activeProduct.unit === 'kg'"
                        @press="handleKeypadPress"
                        @backspace="handleKeypadBackspace"
                    />
                </div>
            </div>

            <template v-if="weighMode === 'manual' && activeProduct" #footer>
                <AppButton
                    variant="accent"
                    size="lg"
                    block
                    :disabled="!weighPreview.valid"
                    @click="addActiveProductToCart"
                >
                    {{ editingCartKey ? 'Actualizar en ticket' : 'Agregar al ticket' }}
                    <span v-if="weighPreview.usd"> · {{ weighPreview.usd }}</span>
                </AppButton>
            </template>
        </BottomSheet>

        <!-- Hoja inferior de selección y alta rápida de cliente (BR-23) -->
        <BottomSheet
            v-model:open="customerSheetOpen"
            title="Cliente"
            subtitle="Consumidor final con cédula o contribuyente con RIF"
        >
            <div class="space-y-4">
                <AppInput
                    id="customer-search"
                    v-model="customerSearch"
                    label="Buscar cliente registrado"
                    placeholder="Nombre, cédula o RIF…"
                    autocomplete="off"
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                />

                <div class="h-40 overflow-y-auto rounded-[16px] border border-line-soft bg-surface">
                    <ul v-if="filteredCustomers.length > 0" class="divide-y divide-line-soft">
                        <li v-for="c in filteredCustomers" :key="c.id">
                            <button
                                type="button"
                                class="flex min-h-12 w-full items-center justify-between gap-2 px-3.5 py-2.5 text-left text-sm hover:bg-canvas"
                                @click="selectCustomerFromList(c)"
                            >
                                <span class="truncate font-semibold text-ink">{{ c.name }}</span>
                                <span class="shrink-0 text-xs text-ink-muted tabular-nums">{{ c.document_id }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="flex h-full items-center justify-center px-4 text-center text-xs text-ink-muted">
                        Sin clientes coincidentes. Puedes registrar uno nuevo abajo.
                    </p>
                </div>

                <div class="border-t border-line-soft pt-4">
                    <p class="mb-2 text-xs font-bold tracking-wider text-ink-muted uppercase">Registrar cliente nuevo</p>

                    <SegmentedControl
                        v-model="newCustomerForm.type"
                        aria-label="Tipo de cliente"
                        :options="[
                            { value: 'final_consumer', label: 'Consumidor final' },
                            { value: 'taxpayer', label: 'Contribuyente' },
                        ]"
                    />

                    <div class="mt-3 space-y-3">
                        <AppInput
                            id="new-customer-doc"
                            v-model="newCustomerForm.document_id"
                            :label="newCustomerForm.type === 'taxpayer' ? 'RIF' : 'Cédula'"
                            :placeholder="newCustomerForm.type === 'taxpayer' ? 'J-12345678-9' : 'V-12345678'"
                            autocorrect="off"
                            autocapitalize="characters"
                            spellcheck="false"
                        />
                        <AppInput
                            id="new-customer-name"
                            v-model="newCustomerForm.name"
                            :label="newCustomerForm.type === 'taxpayer' ? 'Razón social' : 'Nombre y apellido'"
                            placeholder="Ej. Inversiones Demo, C.A."
                        />
                        <AppInput
                            id="new-customer-address"
                            v-model="newCustomerForm.address"
                            label="Dirección (opcional)"
                            placeholder="Ciudad / sector"
                        />
                    </div>

                    <AppNotice v-if="customerError" tone="error" class="mt-3">
                        {{ customerError }}
                    </AppNotice>

                    <div class="mt-3">
                        <AppButton
                            variant="primary"
                            size="md"
                            block
                            :disabled="creatingCustomer"
                            @click="submitQuickCustomer"
                        >
                            {{ creatingCustomer ? 'Guardando…' : 'Guardar y seleccionar' }}
                        </AppButton>
                    </div>
                </div>
            </div>
        </BottomSheet>

        <!-- Hoja inferior de carga diferida de talonario manual (BR-25, DEC-07 A) -->
        <BottomSheet
            v-model:open="attachInvoiceOpen"
            title="Cargar n.º de talonario"
            subtitle="Asocia el n.º de factura y control a esta venta confirmada"
        >
            <div class="space-y-3">
                <AppInput
                    id="attach-invoice-num"
                    v-model="attachInvoiceNumber"
                    label="N.º de factura"
                    placeholder="0001245"
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                />
                <AppInput
                    id="attach-control-num"
                    v-model="attachControlNumber"
                    label="N.º de control"
                    placeholder="00-001245"
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                />
                <AppNotice v-if="attachInvoiceError" tone="error">
                    {{ attachInvoiceError }}
                </AppNotice>
            </div>
            <template #footer>
                <AppButton variant="accent" size="lg" block @click="attachDeferredInvoice">
                    Guardar registro de talonario
                </AppButton>
            </template>
        </BottomSheet>

        <!-- Hoja inferior de autorización de exceso de límite de crédito (BR-32, DEC-01 A) -->
        <BottomSheet
            v-model:open="overrideSheetOpen"
            title="Autorizar exceso de límite"
            subtitle="Esta venta supera el límite de crédito configurado para el cliente"
        >
            <div data-testid="credit-override-sheet" class="space-y-3">
                <div class="rounded-[14px] bg-brand-soft p-3 text-xs text-brand tabular-nums">
                    <p class="font-bold">Resumen del exceso</p>
                    <p class="mt-1">
                        Saldo actual: {{ formatMoney(creditBalanceUsd, 'USD') }} ·
                        Esta venta: {{ formatMoney(provisionalSale.creditAmountUsd, 'USD') }} ·
                        Límite: {{ creditLimitUsd !== null ? formatMoney(creditLimitUsd, 'USD') : 'Sin límite' }}
                    </p>
                </div>

                <template v-if="!canOverrideCredit">
                    <AppInput
                        id="credit-override-email"
                        v-model="overrideEmail"
                        label="Correo del supervisor autorizado"
                        placeholder="supervisor@empresa.com"
                        type="email"
                        autocomplete="username"
                        autocorrect="off"
                        autocapitalize="none"
                        spellcheck="false"
                    />
                    <AppInput
                        id="credit-override-password"
                        v-model="overridePassword"
                        label="Contraseña del supervisor"
                        placeholder="••••••••"
                        type="password"
                        autocomplete="current-password"
                    />
                </template>
                <AppNotice v-else tone="info">
                    Tu usuario cuenta con permiso para autorizar excesos de límite de crédito.
                </AppNotice>

                <AppInput
                    id="credit-override-reason"
                    v-model="overrideReason"
                    label="Motivo de autorización (opcional)"
                    placeholder="Ej. Pedido aprobado por gerencia"
                />

                <AppNotice v-if="overrideError" tone="error">
                    {{ overrideError }}
                </AppNotice>
            </div>

            <template #footer>
                <AppButton
                    variant="accent"
                    size="lg"
                    block
                    data-testid="credit-override-submit"
                    :disabled="submitting"
                    @click="submitCreditWithOverride"
                >
                    {{ submitting ? 'Autorizando…' : 'Autorizar y confirmar venta' }}
                </AppButton>
            </template>
        </BottomSheet>
    </div>
</template>
