import { reactive } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { clonePlain, createOfflineDb } from '@/lib/offlineDb';
import { calculateProvisionalSale } from '@/lib/posCalculator';
import type { PendingOfflineSalePayload, PosSaleDto } from '@/lib/posTypes';
import { generateScaleBarcode, parseScaleBarcode } from '@/lib/scaleBarcode';
import {
    createSyncManager,
    defaultSyncTransport,
    generateClientUuid,
    isNetworkOrTimeoutError,
    MAX_SYNC_BATCH_SIZE,
    SYNC_LOCK_NAME,
    SyncHttpError,
} from '@/lib/syncQueue';

describe('posCalculator (paridad con SaleCalculator PHP, BR-01 / BR-19 / BR-20 / BR-24)', () => {
    it('calcula totales línea por línea en Bs, exento e IVA por alícuota sin float', () => {
        const result = calculateProvisionalSale({
            exchangeRate: '233.56',
            lines: [
                {
                    productId: 1,
                    productName: 'Filete de pollo',
                    unit: 'kg',
                    quantity: '1.500',
                    unitPrice: '4.2000',
                    priceCurrency: 'USD',
                    taxRate: '0.00',
                    isTaxExempt: true,
                },
                {
                    productId: 2,
                    productName: 'Muslo de pollo',
                    unit: 'kg',
                    quantity: '0.750',
                    unitPrice: '3.1000',
                    priceCurrency: 'USD',
                    taxRate: '0.00',
                    isTaxExempt: true,
                },
                {
                    productId: 3,
                    productName: 'Jamón de pierna',
                    unit: 'kg',
                    quantity: '0.500',
                    unitPrice: '8.5000',
                    priceCurrency: 'USD',
                    taxRate: '16.00',
                    isTaxExempt: false,
                },
            ],
            payments: [
                { paymentMethodId: 1, currency: 'VES', amount: '3165.91', appliesIgtf: false },
            ],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(result.exemptSubtotalVes).toBe('2014.46');
        expect(result.taxableSubtotalVes).toBe('992.63');
        expect(result.taxTotalVes).toBe('158.82');
        expect(result.totalVes).toBe('3165.91');
        expect(result.isCovered).toBe(true);
        expect(result.changeAmount).toBe('0.00');
    });

    it('calcula IGTF solo sobre porción cubierta por divisa sin gravar el vuelto (BR-20)', () => {
        const result = calculateProvisionalSale({
            exchangeRate: '200.00',
            lines: [
                {
                    productId: 1,
                    productName: 'Pechuga',
                    unit: 'kg',
                    quantity: '1.000',
                    unitPrice: '10.0000',
                    priceCurrency: 'USD',
                    taxRate: '0.00',
                    isTaxExempt: true,
                },
            ],
            payments: [
                { paymentMethodId: 1, currency: 'VES', amount: '1000.00', appliesIgtf: false },
                { paymentMethodId: 5, currency: 'USD', amount: '10.00', appliesIgtf: true },
            ],
            igtfEnabled: true,
            igtfRate: '3.00',
            changeCurrency: 'VES',
        });

        expect(result.igtfBaseVes).toBe('1000.00');
        expect(result.igtfAmountVes).toBe('30.00');
        expect(result.totalVes).toBe('2030.00');
        expect(result.changeAmount).toBe('970.00');
        expect(result.changeCurrency).toBe('VES');
    });

    it('redondea remainingUsd hacia arriba (ceil) en cobro mixto Bs + USD para cubrir el saldo exacto en Bs [BR-19][BR-24]', () => {
        const lines = [
            {
                productId: 1,
                productName: 'Pollo entero',
                unit: 'kg' as const,
                quantity: '10.100',
                unitPrice: '5.0000',
                priceCurrency: 'USD' as const,
                taxRate: '0.00',
                isTaxExempt: true,
            },
        ];

        // Total: $50,50 = Bs 46.409,50 a tasa 919,00. Pagos parciales Bs 2.500 + Bs 2.560 = Bs 5.060,00.
        // Restante: Bs 41.349,50 ($44,994015...). Debe sugerir $45,00 (ceil), nunca $44,99.
        const partial = calculateProvisionalSale({
            exchangeRate: '919.00',
            lines,
            payments: [
                { paymentMethodId: 1, currency: 'VES', amount: '2500.00', appliesIgtf: false },
                { paymentMethodId: 2, currency: 'VES', amount: '2560.00', appliesIgtf: false },
            ],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(partial.totalVes).toBe('46409.50');
        expect(partial.remainingVes).toBe('41349.50');
        expect(partial.remainingUsd).toBe('45.00');
        expect(partial.isCovered).toBe(false);

        // Si manualmente se cargan $44,99 (Bs 41.345,81), faltan Bs 3,69 ($0,0040...): debe sugerir $0,01, nunca $0,00.
        const subCentShortfall = calculateProvisionalSale({
            exchangeRate: '919.00',
            lines,
            payments: [
                { paymentMethodId: 1, currency: 'VES', amount: '2500.00', appliesIgtf: false },
                { paymentMethodId: 2, currency: 'VES', amount: '2560.00', appliesIgtf: false },
                { paymentMethodId: 6, currency: 'USD', amount: '44.99', appliesIgtf: false },
            ],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(subCentShortfall.remainingVes).toBe('3.69');
        expect(subCentShortfall.remainingUsd).toBe('0.01');
        expect(subCentShortfall.isCovered).toBe(false);

        // Al completar con los $45,00 sugeridos, la venta queda cubierta con vuelto de Bs 5,50.
        const covered = calculateProvisionalSale({
            exchangeRate: '919.00',
            lines,
            payments: [
                { paymentMethodId: 1, currency: 'VES', amount: '2500.00', appliesIgtf: false },
                { paymentMethodId: 2, currency: 'VES', amount: '2560.00', appliesIgtf: false },
                { paymentMethodId: 6, currency: 'USD', amount: '45.00', appliesIgtf: false },
            ],
            igtfEnabled: false,
            igtfRate: '3.00',
            changeCurrency: 'VES',
        });

        expect(covered.isCovered).toBe(true);
        expect(covered.remainingVes).toBe('0.00');
        expect(covered.remainingUsd).toBe('0.00');
        expect(covered.changeAmount).toBe('5.50');
    });
});

describe('scaleBarcode (BR-18)', () => {
    it('decodifica etiquetas EAN-13 con prefijo configurable y rechaza dígito verificador inválido', () => {
        const code = generateScaleBarcode('22', '00105', '1.425');
        const parsed = parseScaleBarcode(code, '22');

        expect(parsed.prefix).toBe('22');
        expect(parsed.pluCode).toBe('00105');
        expect(parsed.weightKg).toBe('1.425');

        expect(() => parseScaleBarcode(code, '20')).toThrow();
        const invalid = `${code.slice(0, 12)}${(Number(code[12]) + 1) % 10}`;
        expect(() => parseScaleBarcode(invalid, '22')).toThrow();
    });
});

describe('syncQueue + offlineDb (BR-26)', () => {
    it('encola ventas offline con client_uuid único, detecta factura repetida local y sincroniza idempotentemente', async () => {
        const db = createOfflineDb(true);
        const uuid = generateClientUuid();

        const manager = createSyncManager(db, async (sales) =>
            sales.map((s) => ({
                client_uuid: s.client_uuid,
                status: 'synced',
                sale_id: 42,
                sale_code: 'V-0042',
                has_sync_discrepancy: true,
            })),
        );

        const payload: PendingOfflineSalePayload = {
            client_uuid: uuid,
            cash_session_id: 1,
            customer_id: null,
            price_list: 'detail',
            lines: [{ product_id: 1, quantity: '1.000' }],
            payments: [{ payment_method_id: 1, amount: '800.00' }],
            change_currency: 'VES',
            change_payment_method_id: 1,
            invoice_number: '000777',
            control_number: '00-000777',
            sold_at: '2026-11-30T18:00:00Z',
            provisional: { exchange_rate: '200.00', total_ves: '800.00', total_usd: '4.00' },
        };

        const preview = {
            code: 'LOCAL-1',
            client_uuid: uuid,
            status: 'pending_offline',
        } as unknown as PosSaleDto;

        await manager.enqueueSale(payload, preview);
        expect((await manager.getPending()).length).toBe(1);
        expect(await manager.hasInvoiceNumberInQueue('000777')).toBe(true);

        const summary = await manager.syncAll();
        expect(summary.synced).toBe(1);
        expect(summary.discrepancies).toBe(1);
        expect((await manager.getPending()).length).toBe(0);
    });

    it('trocea lotes grandes, aisla un ítem rechazado con 422 y permite descartarlo sin trabar el cierre [BR-26]', async () => {
        const db = createOfflineDb(true);
        const batchSizes: number[] = [];
        const totalItems = MAX_SYNC_BATCH_SIZE + 2;
        let badUuid = '';

        const manager = createSyncManager(db, async (sales) => {
            batchSizes.push(sales.length);

            if (sales.some((s) => s.client_uuid === badUuid)) {
                throw new SyncHttpError(422, 'Documento de cliente inválido.');
            }

            return sales.map((s) => ({
                client_uuid: s.client_uuid,
                status: 'synced',
                sale_id: 100,
                sale_code: 'V-0100',
            }));
        });

        for (let i = 0; i < totalItems; i++) {
            const uuid = generateClientUuid();
            if (i === totalItems - 1) {
                badUuid = uuid;
            }
            const payload: PendingOfflineSalePayload = {
                client_uuid: uuid,
                cash_session_id: 1,
                customer_id: null,
                price_list: 'detail',
                lines: [{ product_id: 1, quantity: '1.000' }],
                payments: [{ payment_method_id: 1, amount: '800.00' }],
                change_currency: 'VES',
                change_payment_method_id: 1,
                invoice_number: null,
                control_number: null,
                sold_at: '2026-11-30T18:00:00Z',
                provisional: { exchange_rate: '200.00', total_ves: '800.00', total_usd: '4.00' },
            };
            await manager.enqueueSale(payload, {
                code: `LOCAL-${i}`,
                client_uuid: uuid,
                status: 'pending_offline',
            } as unknown as PosSaleDto);
        }

        const summary = await manager.syncAll();

        expect(batchSizes[0]).toBe(MAX_SYNC_BATCH_SIZE);
        expect(summary.synced).toBe(totalItems - 1);
        expect(summary.failed).toBe(1);

        const remaining = await manager.getPending();
        expect(remaining).toHaveLength(1);
        expect(remaining[0].client_uuid).toBe(badUuid);
        expect(remaining[0].status).toBe('error');
        expect(remaining[0].last_error).toBe('Documento de cliente inválido.');

        // Permite descartar únicamente ítems en estado error.
        expect(await manager.discardFailedItem(badUuid)).toBe(true);
        expect(await manager.getPending()).toHaveLength(0);
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('adjunta AbortSignal de timeout en defaultSyncTransport y distingue red/timeout de HTTP 4xx/5xx [C5]', async () => {
        const timeoutErr = new DOMException('Timed out', 'TimeoutError');
        const fetchMock = vi.fn().mockRejectedValueOnce(timeoutErr);
        vi.stubGlobal('fetch', fetchMock);

        await expect(defaultSyncTransport([])).rejects.toThrow('Timed out');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const init = fetchMock.mock.calls[0][1] as RequestInit;
        expect(init.signal).toBeInstanceOf(AbortSignal);

        expect(isNetworkOrTimeoutError(timeoutErr)).toBe(true);
        expect(isNetworkOrTimeoutError(new TypeError('Failed to fetch'))).toBe(true);
        expect(isNetworkOrTimeoutError(new SyncHttpError(419, 'CSRF token mismatch.'))).toBe(false);
        expect(isNetworkOrTimeoutError(new SyncHttpError(500, 'Server Error'))).toBe(false);
    });

    it('agrupa escrituras por lote en applyQueueBatch y coordina concurrencia con navigator.locks [BR-26][C5]', async () => {
        const db = createOfflineDb(true);
        const batchSpy = vi.spyOn(db, 'applyQueueBatch');
        const removeSpy = vi.spyOn(db, 'removeQueueItem');
        const updateSpy = vi.spyOn(db, 'updateQueueItem');

        const uuids = [generateClientUuid(), generateClientUuid()];
        for (const uuid of uuids) {
            await db.enqueueItem({
                client_uuid: uuid,
                type: 'sale',
                status: 'pending',
                attempts: 0,
                last_error: null,
                created_at: '2026-12-15T12:00:00Z',
                payload: {
                    client_uuid: uuid,
                    cash_session_id: 1,
                    customer_id: null,
                    price_list: 'detail',
                    lines: [{ product_id: 1, quantity: '1.000' }],
                    payments: [{ payment_method_id: 1, amount: '800.00' }],
                    change_currency: 'VES',
                    change_payment_method_id: 1,
                    invoice_number: null,
                    control_number: null,
                    sold_at: '2026-12-15T12:00:00Z',
                    provisional: { exchange_rate: '200.00', total_ves: '800.00', total_usd: '4.00' },
                },
                receipt_preview: { code: 'LOCAL', client_uuid: uuid, status: 'pending_offline' } as unknown as PosSaleDto,
            });
        }

        // Simula bloqueo exclusivo entre dos instancias (pestañas) compartiendo el mismo storage.
        let lockChain = Promise.resolve();
        const lockRequest = vi.fn(async (_name: string, _opts: unknown, cb: () => Promise<unknown>) => {
            const prev = lockChain;
            let release!: () => void;
            lockChain = new Promise<void>((r) => {
                release = r;
            });
            await prev;
            try {
                return await cb();
            } finally {
                release();
            }
        });
        Object.defineProperty(window.navigator, 'locks', {
            value: { request: lockRequest },
            configurable: true,
        });

        const sentUuids: string[] = [];
        const transport = vi.fn(async (sales: PendingOfflineSalePayload[]) => {
            sentUuids.push(...sales.map((s) => s.client_uuid));
            return sales.map((s) => ({ client_uuid: s.client_uuid, status: 'synced' as const }));
        });

        const tabA = createSyncManager(db, transport);
        const tabB = createSyncManager(db, transport);

        const [resA, resB] = await Promise.all([tabA.syncAll(), tabB.syncAll()]);

        expect(lockRequest).toHaveBeenCalledWith(SYNC_LOCK_NAME, { mode: 'exclusive' }, expect.any(Function));
        expect(sentUuids).toHaveLength(2);
        expect(resA.synced + resB.synced).toBe(2);
        expect(batchSpy).toHaveBeenCalledTimes(1);
        expect(removeSpy).not.toHaveBeenCalled();
        expect(updateSpy).not.toHaveBeenCalled();
    });

    it('invalida y reabre la conexión IndexedDB cuando ocurre onversionchange o onclose [C5]', async () => {
        let openCalls = 0;
        const createdDbs: Array<{
            onversionchange: (() => void) | null;
            onclose: (() => void) | null;
            close: ReturnType<typeof vi.fn>;
            objectStoreNames: { contains: () => boolean };
            transaction: () => {
                objectStore: () => { getAll: () => { onsuccess: (() => void) | null; onerror: (() => void) | null; result: unknown[] } };
            };
        }> = [];

        const fakeIndexedDb = {
            open: vi.fn(() => {
                openCalls += 1;
                const req: {
                    result?: (typeof createdDbs)[number];
                    onsuccess: (() => void) | null;
                    onerror: (() => void) | null;
                    onupgradeneeded: (() => void) | null;
                    onblocked: (() => void) | null;
                } = {
                    onsuccess: null,
                    onerror: null,
                    onupgradeneeded: null,
                    onblocked: null,
                };
                const dbObj = {
                    onversionchange: null as (() => void) | null,
                    onclose: null as (() => void) | null,
                    close: vi.fn(),
                    objectStoreNames: { contains: () => true },
                    transaction: () => ({
                        objectStore: () => ({
                            getAll: () => {
                                const getReq = {
                                    onsuccess: null as (() => void) | null,
                                    onerror: null as (() => void) | null,
                                    result: [] as unknown[],
                                };
                                queueMicrotask(() => getReq.onsuccess?.());
                                return getReq;
                            },
                        }),
                    }),
                };
                createdDbs.push(dbObj);
                req.result = dbObj;
                queueMicrotask(() => req.onsuccess?.());
                return req;
            }),
        };

        vi.stubGlobal('indexedDB', fakeIndexedDb);

        const driver = createOfflineDb(false);
        await driver.listQueue();
        expect(openCalls).toBe(1);

        // onversionchange debe cerrar y limpiar caché de promesa para reabrir en la siguiente operación.
        createdDbs[0].onversionchange?.();
        expect(createdDbs[0].close).toHaveBeenCalledTimes(1);

        await driver.listQueue();
        expect(openCalls).toBe(2);

        // onclose también invalida la conexión cacheada.
        createdDbs[1].onclose?.();
        await driver.listQueue();
        expect(openCalls).toBe(3);
    });

    it('clonePlain clona objetos reactivos anidados con structuredClone(toRaw) sin DataCloneError [C6]', () => {
        const reactiveState = reactive({
            nested: { items: [{ id: 1, qty: '2.500' }] },
            tags: ['a', 'b'],
        });

        const cloned = clonePlain(reactiveState);
        expect(cloned).toEqual({ nested: { items: [{ id: 1, qty: '2.500' }] }, tags: ['a', 'b'] });
        expect(cloned).not.toBe(reactiveState);
        expect(cloned.nested.items[0]).not.toBe(reactiveState.nested.items[0]);
    });
});
