import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { offlineDb } from '@/lib/offlineDb';
import { calculateProvisionalSale } from '@/lib/posCalculator';
import type { ClientCalculatedSale, ClientSaleLineInput, PosBootstrapSnapshot, PosSaleDto } from '@/lib/posTypes';
import PosWorkspace from '@/pages/sales/PosWorkspace.vue';
import SaleReceipt from '@/pages/sales/SaleReceipt.vue';

function makeCreditSnapshot(overrides?: Partial<PosBootstrapSnapshot>): PosBootstrapSnapshot {
    return {
        snapshot_at: '2026-12-04T12:00:00Z',
        company: {
            name: 'Distribuidora Demo, C.A.',
            rif: 'J-31001116-8',
            fiscal_address: 'Av. Principal',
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
            effective_at: '2026-12-04T12:00:00Z',
            date: '2026-12-04',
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
                stock: '50.000',
                prices: {
                    detail: { amount: '10.0000', currency: 'USD' },
                    wholesale: null,
                },
            },
        ],
        payment_methods: [
            {
                id: 1,
                code: 'cash_usd',
                name: 'Efectivo USD',
                currency: 'USD',
                is_cash: true,
                requires_reference: false,
                applies_igtf: true,
                icon: 'currency-dollar',
            },
        ],
        customers: [
            {
                id: 10,
                type: 'taxpayer',
                document_id: 'J-30111222-3',
                name: 'Cliente Con Límite',
                phone: null,
                address: null,
                credit_authorized: true,
                credit_limit_usd: '25.00',
                credit_term_days: 15,
                credit_balance_usd: '10.00',
                overdue_amount_usd: '0.00',
                overdue_count: 0,
            },
            {
                id: 11,
                type: 'taxpayer',
                document_id: 'J-30999888-1',
                name: 'Cliente Sin Límite',
                phone: null,
                address: null,
                credit_authorized: true,
                credit_limit_usd: null,
                credit_term_days: 15,
                credit_balance_usd: '100.00',
                overdue_amount_usd: '0.00',
                overdue_count: 0,
            },
        ],
        permissions: {
            can_sell_credit: true,
            can_override_credit: false,
        },
        cash_session: {
            id: 7,
            status: 'open',
            opened_at: '2026-12-04T12:00:00Z',
            expected: [],
        },
        session_sales: [],
        used_invoice_numbers: [],
        ...overrides,
    };
}

const rateGuardLines: ClientSaleLineInput[] = [
    {
        productId: 1,
        productName: 'Filete de pollo',
        unit: 'kg',
        quantity: '2.000',
        unitPrice: '10.0000',
        priceCurrency: 'USD',
        taxRate: '0.00',
        isTaxExempt: true,
    },
];

describe('posCalculator sin tasa BCV ficticia (C5, C9)', () => {
    it('no cotiza y no inventa 100,00 Bs/USD cuando la tasa falta, es cero o es inválida', () => {
        for (const rate of ['', '0', '0.00', 'abc']) {
            const result = calculateProvisionalSale({
                exchangeRate: rate,
                lines: rateGuardLines,
                payments: [],
                igtfEnabled: false,
                igtfRate: '3.00',
            });

            expect(result.status).toBe('not_quotable');
            expect(result.hasRate).toBe(false);
            // Ningún total se calcula con una tasa inventada.
            expect(result).not.toHaveProperty('totalVes');
            expect(result).not.toHaveProperty('totalUsd');
            expect(JSON.stringify(result)).not.toContain('100.00');
        }
    });

    it('no cotiza una línea con cantidad no positiva, igual que el servidor', () => {
        const result = calculateProvisionalSale({
            exchangeRate: '200.00',
            lines: [{ ...rateGuardLines[0], quantity: '0.000' }],
            payments: [],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(result.status).toBe('not_quotable');
        expect(result.reason).toBe('invalid_line_quantity');
        expect(result).not.toHaveProperty('totalVes');
    });

    it('no cotiza un pago con monto no positivo, igual que el servidor', () => {
        const result = calculateProvisionalSale({
            exchangeRate: '200.00',
            lines: rateGuardLines,
            payments: [{ paymentMethodId: 1, currency: 'USD', amount: '0.00', appliesIgtf: false }],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(result.status).toBe('not_quotable');
        expect(result.reason).toBe('invalid_payment_amount');
        expect(result).not.toHaveProperty('totalVes');
    });

    it('mantiene los totales exactos con una tasa válida', () => {
        const result = calculateProvisionalSale({
            exchangeRate: '200.00',
            lines: rateGuardLines,
            payments: [],
            igtfEnabled: false,
            igtfRate: '3.00',
        });

        expect(result.status).toBe('quoted');

        const quote = result as ClientCalculatedSale;
        expect(quote.exchangeRate).toBe('200.00');
        expect(quote.lines[0].lineSubtotalVes).toBe('4000.00');
        expect(quote.lines[0].lineSubtotalUsd).toBe('20.00');
        expect(quote.exemptSubtotalVes).toBe('4000.00');
        expect(quote.totalVes).toBe('4000.00');
        expect(quote.totalUsd).toBe('20.00');
        expect(quote.isCovered).toBe(false);
    });
});

describe('PosWorkspace sin tasa BCV válida (C5, C9)', () => {
    beforeEach(async () => {
        await offlineDb.clearAll();
        vi.restoreAllMocks();
    });

    it('muestra un aviso en español y no cotiza la venta cuando falta la tasa', async () => {
        const snapshot = makeCreditSnapshot({ exchange_rate: null });
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => snapshot }));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snapshot,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        const notice = wrapper.find('[data-testid="pos-not-quotable"]');
        expect(notice.exists()).toBe(true);
        expect(notice.text()).toContain('tasa BCV');
        expect(notice.text()).toContain('no se puede cotizar');
        expect(notice.text()).not.toMatch(/BR-|DEC-|C\d/);

        // No se muestra ningún total calculado con una tasa inventada.
        expect(wrapper.text()).not.toContain('Ref. $');
        expect(wrapper.text()).not.toContain('Total a cobrar');
    });
});

describe('PosWorkspace con un pago en cero en el cobro (C5, R4-002)', () => {
    beforeEach(async () => {
        await offlineDb.clearAll();
        vi.restoreAllMocks();
    });

    it('mantiene el cobro visible y avisa, y solo la tasa faltante reemplaza la sección', async () => {
        const snapshot = makeCreditSnapshot();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => snapshot }));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snapshot,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        // 2 kg y un pago en cero, como el que deja un campo limpiado o un borrador restaurado.
        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === '2')!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');
        await flushPromises();

        const vm = wrapper.vm as unknown as {
            draftPayments: Array<{ id: string; paymentMethodId: number; amount: string; reference: string }>;
        };
        vm.draftPayments.push({ id: 'pago-cero', paymentMethodId: 1, amount: '0.00', reference: '' });
        await flushPromises();

        // El cobro sigue montado y editable, con el aviso en español y sin identificadores internos.
        expect(wrapper.find('[data-testid="pos-not-quotable"]').exists()).toBe(false);
        expect(wrapper.find('#payment-amount').exists()).toBe(true);
        const notice = wrapper.find('[data-testid="pos-quote-notice"]');
        expect(notice.text()).toContain('El monto de cada pago debe ser mayor a cero.');
        expect(notice.text()).not.toMatch(/BR-|DEC-|C\d/);

        // Sin tasa BCV no hay cotización posible: la sección completa se reemplaza.
        const withoutRate = mount(PosWorkspace, {
            props: {
                bootstrap: makeCreditSnapshot({ exchange_rate: null }),
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell'] } },
            },
        });
        await flushPromises();

        const takeover = withoutRate.find('[data-testid="pos-not-quotable"]');
        expect(takeover.exists()).toBe(true);
        expect(takeover.text()).toContain('no se puede cotizar');
    });
});

describe('PosWorkspace ventas a crédito online [BR-29][BR-32][BR-22]', () => {
    beforeEach(async () => {
        await offlineDb.clearAll();
        vi.restoreAllMocks();
        Object.defineProperty(window.navigator, 'onLine', { value: true, configurable: true });
    });

    it('muestra Crédito solo con conexión, solicita autorización al superar límite y oculta Crédito sin conexión', async () => {
        const snapshot = makeCreditSnapshot();
        const fetchMock = vi.fn().mockImplementation(async (url: string) => {
            if (url.includes('/receivables')) {
                return {
                    ok: true,
                    json: async () => ({
                        customer_id: 10,
                        credit_authorized: true,
                        credit_limit_usd: '25.00',
                        credit_term_days: 15,
                        credit_balance_usd: '10.00',
                        credit_available_usd: '15.00',
                        overdue_amount_usd: '0.00',
                        overdue_count: 0,
                    }),
                };
            }

            return { ok: true, json: async () => snapshot };
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snapshot,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'sales.credit-sell'] } },
            },
        });
        await flushPromises();

        // Agregar 2 kg × $10 = $20.00 (saldo $10 + $20 = $30 > límite $25).
        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === '2')!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');

        // Seleccionar cliente con límite.
        await wrapper.find('[data-testid="checkout-select-customer"]').trigger('click');
        await flushPromises();
        await wrapper.findAll('button').find((b) => b.text().includes('Cliente Con Límite'))!.trigger('click');
        await flushPromises();

        // Aparece selector Contado / Crédito y activamos Crédito.
        const toggle = wrapper.find('[data-testid="payment-condition-toggle"]');
        expect(toggle.exists()).toBe(true);
        await toggle.findAll('button').find((b) => b.text().trim() === 'Crédito')!.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="credit-summary-card"]').text()).toContain('supera el límite');
        expect(wrapper.find('[data-testid="credit-summary-card"]').text()).toContain('Bs 2.000,00');
        const confirmBtn = wrapper.find('[data-testid="confirm-sale-submit"]');
        expect(confirmBtn.text()).toContain('Pedir autorización');

        // Al pulsar "Pedir autorización", se abre el modal de supervisor.
        await confirmBtn.trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="credit-override-sheet"]').exists()).toBe(true);

        // Si cae la conexión, Crédito desaparece automáticamente (BR-29) y muestra aviso explícito.
        window.dispatchEvent(new Event('offline'));
        await flushPromises();
        expect(wrapper.find('[data-testid="payment-condition-toggle"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="credit-offline-notice"]').text()).toContain('Crédito no disponible sin conexión');
        expect(wrapper.text()).toContain('cambió a Contado');
    });

    it('permite vender a crédito sin modal cuando el cliente tiene límite opcional (null)', async () => {
        const snapshot = makeCreditSnapshot();
        const fetchMock = vi.fn().mockImplementation(async (url: string) => {
            if (url.includes('/receivables')) {
                return {
                    ok: true,
                    json: async () => ({
                        customer_id: 11,
                        credit_authorized: true,
                        credit_limit_usd: null,
                        credit_term_days: 15,
                        credit_balance_usd: '100.00',
                        credit_available_usd: null,
                        overdue_amount_usd: '0.00',
                        overdue_count: 0,
                    }),
                };
            }

            return { ok: true, json: async () => snapshot };
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: snapshot,
                auth: { user: { id: 2, name: 'Ana Cajera', permissions: ['pos.sell', 'sales.credit-sell'] } },
            },
        });
        await flushPromises();

        await wrapper.findAll('button').find((b) => b.text().includes('Filete de pollo'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === '2')!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().includes('Agregar al ticket'))!.trigger('click');
        await wrapper.findAll('button').find((b) => b.text().trim() === 'Cobrar')!.trigger('click');

        await wrapper.find('[data-testid="checkout-select-customer"]').trigger('click');
        await flushPromises();
        await wrapper.findAll('button').find((b) => b.text().includes('Cliente Sin Límite'))!.trigger('click');
        await flushPromises();

        const toggle = wrapper.find('[data-testid="payment-condition-toggle"]');
        await toggle.findAll('button').find((b) => b.text().trim() === 'Crédito')!.trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="credit-summary-card"]').text()).toContain('Sin límite');
        expect(wrapper.find('[data-testid="confirm-sale-submit"]').text()).toContain('Confirmar venta a crédito');
    });

    it('muestra condición CRÉDITO y saldo financiado en SaleReceipt sin usar la palabra factura [BR-22]', () => {
        const sale: PosSaleDto = {
            code: 'V-0100',
            client_uuid: '00000000-0000-4000-8000-000000000100',
            status: 'confirmed',
            price_list: 'detail',
            payment_condition: 'credit',
            credit_amount_usd: '30.00',
            credit_due_at: '2026-12-19',
            exchange_rate: '200.00',
            exchange_rate_date: '2026-12-04',
            exempt_subtotal_ves: '6000.00',
            exempt_subtotal_usd: '30.00',
            taxable_subtotal_ves: '0.00',
            taxable_subtotal_usd: '0.00',
            tax_total_ves: '0.00',
            tax_total_usd: '0.00',
            tax_breakdown: [],
            igtf_rate: '0.00',
            igtf_base_ves: '0.00',
            igtf_amount_ves: '0.00',
            igtf_amount_usd: '0.00',
            total_ves: '6000.00',
            total_usd: '30.00',
            paid_total_ves: '0.00',
            change_amount: '0.00',
            change_currency: null,
            change_equivalent_ves: '0.00',
            change_equivalent_usd: '0.00',
            created_offline: false,
            has_sync_discrepancy: false,
            needs_inventory_adjustment: false,
            sold_at: '2026-12-04T15:00:00Z',
            cashier_name: 'Ana Cajera',
            customer: {
                id: 10,
                type: 'taxpayer',
                document_id: 'J-30111222-3',
                name: 'Cliente Demo',
                address: null,
            },
            fiscal_document: null,
            lines: [
                {
                    product_id: 1,
                    name: 'Filete de pollo',
                    unit: 'kg',
                    quantity: '3.000',
                    unit_price_usd: '10.0000',
                    unit_price_ves: '2000.0000',
                    tax_rate: '0.00',
                    is_tax_exempt: true,
                    line_subtotal_ves: '6000.00',
                    line_subtotal_usd: '30.00',
                },
            ],
            payments: [],
        };

        const wrapper = mount(SaleReceipt, {
            props: {
                sale,
                company: makeCreditSnapshot().company,
            },
        });

        const text = wrapper.text();
        expect(text).toContain('CRÉDITO');
        expect(text).toContain('Saldo financiado a crédito');
        expect(text).toContain('19/12/2026');
        expect(text.toLowerCase()).not.toContain('factura');
    });
});
