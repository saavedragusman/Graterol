import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { offlineDb } from '@/lib/offlineDb';
import type { PosBootstrapSnapshot } from '@/lib/posTypes';
import { generateScaleBarcode } from '@/lib/scaleBarcode';
import PosWorkspace from '@/pages/sales/PosWorkspace.vue';

function makeSnapshot(): PosBootstrapSnapshot {
    return {
        snapshot_at: '2026-11-30T18:00:00Z',
        company: {
            name: 'Distribuidora Demo, C.A.',
            rif: 'J-31001116-8',
            fiscal_address: 'Av. Principal Local 1',
            logo_url: null,
        },
        settings: {
            igtf_enabled: false,
            igtf_rate: '3.00',
            scale_ean13_prefix: '20',
            require_manual_invoice: false,
            allow_sale_without_stock: false,
            default_currency: 'USD',
        },
        exchange_rate: {
            rate: '200.00',
            effective_at: '2026-11-30T12:00:00Z',
            date: '2026-11-30',
        },
        products: [
            {
                id: 1,
                name: 'Filete de pollo',
                plu_code: '00105',
                unit: 'kg',
                category: 'natural_meat',
                tax_rate: '0.00',
                is_tax_exempt: true,
                stock: '15.000',
                prices: {
                    detail: { amount: '5.0000', currency: 'USD' },
                    wholesale: { amount: '4.5000', currency: 'USD' },
                },
            },
            {
                id: 2,
                name: 'Bandeja de huevos',
                plu_code: '00200',
                unit: 'piece',
                category: 'other',
                tax_rate: '0.00',
                is_tax_exempt: true,
                stock: '20.000',
                prices: {
                    detail: { amount: '4.0000', currency: 'USD' },
                    wholesale: null,
                },
            },
        ],
        payment_methods: [
            {
                id: 1,
                code: 'cash_ves',
                name: 'Efectivo Bs',
                currency: 'VES',
                is_cash: true,
                requires_reference: false,
                applies_igtf: false,
                icon: 'banknotes',
            },
            {
                id: 5,
                code: 'cash_usd',
                name: 'Efectivo USD',
                currency: 'USD',
                is_cash: true,
                requires_reference: false,
                applies_igtf: true,
                icon: 'currency-dollar',
            },
        ],
        customers: [],
        cash_session: {
            id: 7,
            status: 'open',
            opened_at: '2026-11-30T12:00:00Z',
            expected: [
                {
                    payment_method_id: 1,
                    code: 'cash_ves',
                    name: 'Efectivo Bs',
                    currency: 'VES',
                    is_cash: true,
                    opening_amount: '0.00',
                    payments_in: '0.00',
                    change_out: '0.00',
                    expected_amount: '0.00',
                },
            ],
        },
        session_sales: [],
        used_invoice_numbers: ['000123'],
    };
}

describe('PosWorkspace (BR-18, BR-19, BR-22, BR-25, BR-26)', () => {
    beforeEach(async () => {
        await offlineDb.clearAll();
        vi.restoreAllMocks();
    });

    it('permite escanear etiqueta EAN-13, vender sin conexión, encolar la venta y bloquear el cierre de caja [BR-18][BR-22][BR-26]', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: false, configurable: true });

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        // Muestra banner sin conexión.
        expect(wrapper.text()).toContain('Sin conexión');

        // Abre escáner EAN-13 y escanea 1.250 kg de Filete de pollo (PLU 00105).
        await wrapper.find('button[aria-label="Leer etiqueta de balanza EAN-13"]').trigger('click');
        const barcode = generateScaleBarcode('20', '00105', '1.250');
        await wrapper.find('#scale-barcode-input').setValue(barcode);
        await wrapper.findAll('button').find((b) => b.text().includes('Leer código de balanza'))!.trigger('click');

        // Agrega al ticket.
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');

        // Va a Cobrar (1.250 kg * $5 * 200 Bs = Bs 1.250,00).
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');

        // Paga $10 USD (= Bs 2.000,00) -> vuelto Bs 750,00.
        await wrapper.findAll('button').find((b) => b.text().includes('Efectivo USD'))!.trigger('click');
        await wrapper.find('#payment-amount').setValue('10,00');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar pago'))!.trigger('click');

        // Sin cliente registrado/seleccionado NO permite confirmar la compra (BR-23).
        expect((wrapper.find('[data-testid="confirm-sale-submit"]').element as HTMLButtonElement).disabled).toBe(true);

        // Registra cliente offline desde el cobro (sin opción "sin registro").
        await wrapper.find('[data-testid="checkout-select-customer"]').trigger('click');
        expect(wrapper.text()).not.toContain('sin registro');
        await wrapper.find('#new-customer-doc').setValue('V-21367322');
        await wrapper.find('#new-customer-name').setValue('Carlos Pérez');
        await wrapper.findAll('button').find((b) => b.text().includes('Guardar y seleccionar'))!.trigger('click');
        await flushPromises();

        // Ahora sí permite confirmar venta offline.
        const confirmBtn = wrapper.find('[data-testid="confirm-sale-submit"]');
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(false);
        await confirmBtn.trigger('click');
        await flushPromises();

        // Recibo visual nunca contiene la palabra «factura» (BR-22) y queda 1 venta en cola.
        expect(wrapper.find('[data-testid="pos-receipt"]').text()).toContain('RECIBO DE VENTA');
        expect(wrapper.find('[data-testid="pos-receipt"]').text()).not.toMatch(/factura/i);
        expect((await offlineDb.listQueue()).length).toBe(1);

        // Va a Cierre de caja: debe estar bloqueado por venta pendiente sin sincronizar (BR-26).
        await wrapper.findAll('button').find((b) => b.text().includes('Cierre de caja'))!.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="offline-close-blocker"]').text()).toContain('Hay 1 ventas sin sincronizar');
        expect((wrapper.find('[data-testid="close-cash-submit"]').element as HTMLButtonElement).disabled).toBe(true);
    });

    it('al recargar sin conexión restaura el snapshot más reciente de IndexedDB en lugar de sobrescribirlo con un shell viejo [BR-26]', async () => {
        const fresh = makeSnapshot();
        fresh.snapshot_at = '2026-11-30T19:00:00Z';
        await offlineDb.saveSnapshot(fresh);

        const stale = makeSnapshot();
        stale.snapshot_at = '2026-11-30T12:00:00Z';
        stale.cash_session = null;

        Object.defineProperty(window.navigator, 'onLine', { value: false, configurable: true });

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: stale,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        // Debe conservar la caja abierta del snapshot de IndexedDB, no mostrar "Abrir caja".
        expect(wrapper.text()).toContain('Caja abierta');
        expect(wrapper.text()).toContain('Filete de pollo');
        expect((await offlineDb.loadSnapshot())?.cash_session?.id).toBe(7);
    });

    it('monta correctamente cuando Inertia entrega bootstrap como Proxy reactivo de Vue', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const reactiveBootstrap = reactive(makeSnapshot());
        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: reactiveBootstrap,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        expect(wrapper.text()).toContain('Distribuidora Demo, C.A.');
        expect(wrapper.text()).toContain('Filete de pollo');
    });

    it('permite digitar peso y confirmar usando el teclado físico de la PC en la hoja de pesaje [BR-18]', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        // Abre Filete de pollo.
        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');

        // Digita 1,5 en el teclado físico y presiona Enter.
        window.dispatchEvent(new KeyboardEvent('keydown', { key: '1' }));
        window.dispatchEvent(new KeyboardEvent('keydown', { key: '.' }));
        window.dispatchEvent(new KeyboardEvent('keydown', { key: '5' }));
        await flushPromises();

        expect(wrapper.text()).toContain('1,5');

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await flushPromises();

        expect(wrapper.text()).toContain('1,50 kg');
        wrapper.unmount();
    });

    it('al cerrar caja con esperado negativo prellena 0,00 en Contado y envía montos válidos >= 0 [BR-21]', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const snap = makeSnapshot();
        snap.cash_session!.expected = [
            {
                payment_method_id: 1,
                code: 'cash_ves',
                name: 'Efectivo Bs',
                currency: 'VES',
                is_cash: true,
                opening_amount: '1500.00',
                payments_in: '0.00',
                change_out: '4300.92',
                expected_amount: '-2800.92',
            },
        ];

        const fetchMock = vi.fn(async (url: string) => {
            if (url.includes('/summary')) {
                return new Response(JSON.stringify({ expected: snap.cash_session!.expected }), { status: 200 });
            }
            if (url.includes('/close')) {
                return new Response(JSON.stringify({ id: 7, status: 'closed' }), { status: 200 });
            }
            return new Response(JSON.stringify({ ...snap, cash_session: null }), { status: 200 });
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snap,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().includes('Cierre de caja'))!.trigger('click');
        await flushPromises();

        const countedInput = wrapper.find('#counted-1').element as HTMLInputElement;
        expect(countedInput.value).toBe('0,00');

        await wrapper.find('[data-testid="close-cash-submit"]').trigger('click');
        await flushPromises();

        const closeCall = fetchMock.mock.calls.find(([url]) => String(url).includes('/close'));
        expect(closeCall).toBeDefined();
        const sentBody = JSON.parse(String((closeCall![1] as RequestInit).body));
        expect(sentBody.counted_amounts['1']).toBe('0.00');
        expect(wrapper.text()).toContain('Cierre de caja registrado');

        wrapper.unmount();
    });

    it('muestra símbolo Bs en tarjeta y hoja de pesaje para productos con precio en VES', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const snap = makeSnapshot();
        snap.products[0].prices.detail = { amount: '850.0000', currency: 'VES' };

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snap,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        const tile = wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!;
        expect(tile.text()).toContain('Bs 850,00');
        expect(tile.text()).not.toContain('$ 850,00');

        await tile.trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('Bs 850,00 / kg');
        expect(wrapper.text()).not.toContain('$ 850,00 / kg');

        wrapper.unmount();
    });

    it('muestra el botón para volver al Dashboard también para usuarios cajero (no admin)', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        const dashboardLink = wrapper.find('[data-testid="pos-dashboard-link"]');
        expect(dashboardLink.exists()).toBe(true);
        expect(dashboardLink.attributes('href')).toBe('/admin');
        expect(dashboardLink.text()).toContain('Dashboard');

        wrapper.unmount();
    });

    it('muestra el botón Instalar POS incluso si beforeinstallprompt se capturó antes de montar [BR-26]', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const promptMock = vi.fn(async () => {});
        const fakeEvent = Object.assign(new Event('beforeinstallprompt'), {
            prompt: promptMock,
            userChoice: Promise.resolve({ outcome: 'accepted' as const }),
        });
        window.__deferredPwaInstallPrompt = fakeEvent;

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        const installBtn = wrapper.findAll('button').find((b) => b.text().includes('Instalar POS'));
        expect(installBtn).toBeDefined();

        await installBtn!.trigger('click');
        await flushPromises();

        expect(promptMock).toHaveBeenCalledOnce();
        expect(window.__deferredPwaInstallPrompt).toBeNull();

        wrapper.unmount();
    });

    it('muestra paymentError dentro de StickyActionBar al fallar el cobro', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string) => {
                if (url.includes('/customers')) {
                    return new Response(
                        JSON.stringify({
                            customer: {
                                id: 55,
                                type: 'final_consumer',
                                document_id: 'V-20111222',
                                name: 'Cliente Error',
                                phone: null,
                                address: null,
                                credit_enabled: false,
                                credit_limit_usd: null,
                                credit_term_days: 7,
                                credit_balance_usd: '0.00',
                                credit_available_usd: null,
                                credit_has_overdue: false,
                            },
                        }),
                        { status: 201 },
                    );
                }
                return new Response(JSON.stringify({ message: 'Stock insuficiente en servidor' }), { status: 422 });
            }),
        );

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        // Agrega 1 kg al ticket y pasa a Cobrar.
        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        window.dispatchEvent(new KeyboardEvent('keydown', { key: '1' }));
        await flushPromises();
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');

        // Agrega pago que cubre el total ($5 = Bs 1.000).
        await wrapper.findAll('button').find((b) => b.text().includes('Efectivo USD'))!.trigger('click');
        await wrapper.find('#payment-amount').setValue('5,00');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar pago'))!.trigger('click');

        // Selecciona cliente obligatorio y confirma venta (devuelve 422).
        await wrapper.find('[data-testid="checkout-select-customer"]').trigger('click');
        await wrapper.find('#new-customer-doc').setValue('V-20111222');
        await wrapper.find('#new-customer-name').setValue('Cliente Error');
        await wrapper.findAll('button').find((b) => b.text().includes('Guardar y seleccionar'))!.trigger('click');
        await flushPromises();

        await wrapper.find('[data-testid="confirm-sale-submit"]').trigger('click');
        await flushPromises();

        const alerts = wrapper.findAll('[role="alert"]');
        expect(alerts.some((el) => el.text().includes('Stock insuficiente en servidor'))).toBe(true);

        wrapper.unmount();
    });

    it('actualiza session_sales, numeración usada e IndexedDB al asociar factura diferida [BR-25]', async () => {
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });

        const snap = makeSnapshot();
        snap.session_sales = [
            {
                id: 99,
                code: 'V-000099',
                client_uuid: 'uuid-deferred-99',
                status: 'confirmed',
                sold_at: '2026-11-30T15:00:00Z',
                exchange_rate: '200.00',
                customer: {
                    id: 1,
                    type: 'final_consumer',
                    document_id: 'V-20333444',
                    name: 'Cliente Diferido',
                    phone: null,
                    address: null,
                },
                payment_condition: 'cash',
                credit_due_at: null,
                credit_paid_usd: null,
                credit_balance_usd: null,
                credit_status: null,
                exempt_subtotal_ves: '1000.00',
                taxable_subtotal_ves: '0.00',
                tax_total_ves: '0.00',
                igtf_base_ves: '0.00',
                igtf_amount_ves: '0.00',
                total_ves: '1000.00',
                total_usd: '5.00',
                change_amount: '0.00',
                change_currency: 'VES',
                lines: [],
                payments: [],
                fiscal_document: null,
            },
        ] as unknown as PosBootstrap['session_sales'];

        vi.stubGlobal(
            'fetch',
            vi.fn(async () =>
                new Response(
                    JSON.stringify({
                        fiscal_document: {
                            invoice_number: '000555',
                            control_number: '00-000555',
                            is_contingency: false,
                            is_duplicate_number: false,
                        },
                    }),
                    { status: 201 },
                ),
            ),
        );

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snap,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        // Abre Historial del turno → Ver recibo → Cargar n.º de talonario.
        await wrapper.findAll('button').find((b) => b.text().includes('Historial del turno'))!.trigger('click');
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().includes('Ver recibo'))!.trigger('click');
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().includes('Cargar n.º de talonario'))!.trigger('click');
        await flushPromises();

        await wrapper.find('#attach-invoice-num').setValue('000555');
        await wrapper.find('#attach-control-num').setValue('00-000555');
        await wrapper.findAll('button').find((b) => b.text().includes('Guardar registro de talonario'))!.trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('000555');

        const persisted = await offlineDb.loadSnapshot();
        expect(persisted?.used_invoice_numbers).toContain('000555');
        expect(persisted?.used_control_numbers).toContain('00-000555');
        expect(persisted?.session_sales?.[0]?.fiscal_document?.invoice_number).toBe('000555');

        wrapper.unmount();
    });

    it('permite tocar una línea del carrito para editar su peso, mantiene blancos táctiles >= 48px y atributos de teclado', async () => {
        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'pos.close-own'] } },
            },
        });
        await flushPromises();

        const searchInput = wrapper.get('input[type="search"]');
        expect(searchInput.attributes('autocorrect')).toBe('off');
        expect(searchInput.attributes('autocapitalize')).toBe('none');
        expect(searchInput.attributes('spellcheck')).toBe('false');

        // Agrega 1 kg de Filete de pollo
        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        await flushPromises();
        await wrapper.get('[data-key="1"]').trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await flushPromises();

        expect(wrapper.findAll('[data-testid="edit-cart-line"]')).toHaveLength(1);
        expect(wrapper.get('button[aria-label="Quitar artículo"]').classes()).toEqual(
            expect.arrayContaining(['h-12', 'w-12']),
        );

        // Toca la línea del carrito para cambiar 1 kg -> 2 kg sin duplicar la línea
        await wrapper.get('[data-testid="edit-cart-line"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-key="backspace"]').trigger('click');
        await wrapper.get('[data-key="2"]').trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Actualizar en ticket'))!.trigger('click');
        await flushPromises();

        expect(wrapper.findAll('[data-testid="edit-cart-line"]')).toHaveLength(1);
        expect(wrapper.get('[data-testid="edit-cart-line"]').text()).toContain('2,00 kg');

        wrapper.unmount();
    });

    it('no fuerza modo offline ni bloquea Fiao ante HTTP 419/500 al sincronizar ventas pendientes [C5]', async () => {
        const snap = makeSnapshot();
        const uuid = '44444444-4444-4444-8444-444444444444';
        await offlineDb.enqueueItem({
            client_uuid: uuid,
            type: 'sale',
            status: 'pending',
            attempts: 0,
            last_error: null,
            created_at: '2026-12-15T12:00:00Z',
            payload: {
                client_uuid: uuid,
                cash_session_id: 7,
                customer_id: 1,
                price_list: 'detail',
                lines: [{ product_id: 1, quantity: '1.000' }],
                payments: [{ payment_method_id: 1, amount: '1000.00' }],
                change_currency: 'VES',
                change_payment_method_id: 1,
                invoice_number: null,
                control_number: null,
                sold_at: '2026-12-15T12:00:00Z',
                provisional: { exchange_rate: '200.00', total_ves: '1000.00', total_usd: '5.00' },
            },
            receipt_preview: {
                code: 'LOCAL-444444',
                client_uuid: uuid,
                status: 'pending_offline',
                total_ves: '1000.00',
                total_usd: '5.00',
            } as unknown as PosBootstrapSnapshot['session_sales'][number],
        });

        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                new Response(JSON.stringify({ message: 'CSRF token mismatch.' }), { status: 419 }),
            ),
        );

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snap,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'sales.credit-sell'] } },
            },
        });
        await flushPromises();

        // Sigue en línea (no cae en falso offline) y avisa que la sesión expiró.
        expect(wrapper.find('[data-testid="pos-dashboard-link"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('sesión expiró (419)');
        expect(wrapper.text()).not.toContain('Sin conexión ·');
        // La venta sigue segura en IndexedDB (BR-26).
        expect((await offlineDb.listQueue()).length).toBe(1);

        // Ante HTTP 500 tampoco fuerza estado offline.
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                new Response(JSON.stringify({ message: 'Error interno en el servidor.' }), { status: 500 }),
            ),
        );
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Sincronizar')!.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="pos-dashboard-link"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Error interno en el servidor.');

        wrapper.unmount();
    });

    it('limpia customerSearchTimer al desmontar para no disparar fetch huérfanos [C5]', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().trim() === 'Seleccionar')!.trigger('click');
        await flushPromises();
        await wrapper.get('#customer-search').setValue('Juan');

        // Desmonta antes de que venza el debounce de 250 ms.
        wrapper.unmount();
        vi.advanceTimersByTime(500);
        await flushPromises();

        expect(fetchMock.mock.calls.some(([url]) => String(url).includes('/pos/customers/search'))).toBe(false);
        vi.useRealTimers();
    });

    it('aplica content-visibility: auto solo en tarjetas fuera del pliegue inicial (index >= 8) [C6]', async () => {
        const base = makeSnapshot();
        const extraProducts = Array.from({ length: 10 }, (_, idx) => ({
            ...base.products[0],
            id: 100 + idx,
            name: `Corte ${idx + 1}`,
            plu_code: `001${String(idx).padStart(2, '0')}`,
        }));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: { ...base, products: extraProducts },
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        const tiles = wrapper.findAll('button').filter((b) => b.text().includes('Corte '));
        expect(tiles).toHaveLength(10);
        expect(tiles[0].classes()).not.toContain('[content-visibility:auto]');
        expect(tiles[7].classes()).not.toContain('[content-visibility:auto]');
        expect(tiles[8].classes()).toEqual(
            expect.arrayContaining(['[content-visibility:auto]', '[contain-intrinsic-size:auto_148px]']),
        );
        expect(tiles[9].classes()).toEqual(
            expect.arrayContaining(['[content-visibility:auto]', '[contain-intrinsic-size:auto_148px]']),
        );

        wrapper.unmount();
    });

    it('habilita numeric, enterkeyhint y Enter IME-safe en captura de pago [C3]', async () => {
        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        await wrapper.get('[data-key="1"]').trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');
        await flushPromises();

        const amountInput = wrapper.get('#payment-amount');
        expect(amountInput.classes()).toEqual(expect.arrayContaining(['tabular-nums', 'text-[18px]', 'text-right']));
        expect(amountInput.attributes('enterkeyhint')).toBe('done');

        await amountInput.setValue('1000,00');

        // Enter durante composición IME no debe agregar pago prematuramente.
        await amountInput.trigger('keydown', { key: 'Enter', isComposing: true });
        await flushPromises();
        expect(wrapper.findAll('button[aria-label="Quitar pago"]')).toHaveLength(0);

        // Enter fuera de composición sí registra el pago.
        await amountInput.trigger('keydown', { key: 'Enter', isComposing: false });
        await flushPromises();
        expect(wrapper.findAll('button[aria-label="Quitar pago"]')).toHaveLength(1);

        wrapper.unmount();
    });

    it('activa layout dividido en tablet desde 768px y usa Container Queries en la grilla de productos [A4]', async () => {
        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makeSnapshot(),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        expect(wrapper.get('[data-testid="pos-sell-layout"]').classes()).toContain('md:grid-cols-12');
        expect(wrapper.get('[data-testid="pos-catalog-column"]').classes()).toEqual(
            expect.arrayContaining(['@container/catalog', 'md:col-span-7', 'xl:col-span-8']),
        );
        expect(wrapper.get('[data-testid="pos-product-grid"]').classes()).toEqual(
            expect.arrayContaining(['grid-cols-2', '@[500px]/catalog:grid-cols-3', '@[740px]/catalog:grid-cols-4']),
        );
        expect(wrapper.get('aside').classes()).toEqual(expect.arrayContaining(['md:col-span-5', 'xl:col-span-4']));

        wrapper.unmount();
    });
});
