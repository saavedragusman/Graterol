import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { evaluateExchangeRateFreshness, expectedBcvBusinessDateCaracas } from '@/lib/exchangeRateFreshness';
import type { PosBootstrapSnapshot } from '@/lib/posTypes';
import PosWorkspace from '@/pages/sales/PosWorkspace.vue';

function makePosSnapshot(overrides: Partial<PosBootstrapSnapshot> = {}): PosBootstrapSnapshot {
    return {
        snapshot_at: '2026-12-07T14:00:00Z',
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
            rate: '931.25',
            effective_at: '2026-12-01T23:57:00Z',
            date: '2026-12-01',
        },
        products: [],
        payment_methods: [],
        customers: [],
        permissions: {
            can_sell_credit: false,
            can_override_credit: false,
            can_manage_rates: true,
        },
        cash_session: null,
        session_sales: [],
        used_invoice_numbers: [],
        used_control_numbers: [],
        ...overrides,
    };
}

describe('exchangeRateFreshness (BR-02 / C13)', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('uses today on weekdays and Friday on Saturday/Sunday in Caracas time', () => {
        // Lunes 07/12/2026 10:00 Caracas (14:00 UTC)
        expect(expectedBcvBusinessDateCaracas(new Date('2026-12-07T14:00:00Z'))).toEqual({
            expectedDate: '2026-12-07',
            isWeekend: false,
        });

        // Sábado 05/12/2026 11:00 Caracas (15:00 UTC) -> viernes 04/12
        expect(expectedBcvBusinessDateCaracas(new Date('2026-12-05T15:00:00Z'))).toEqual({
            expectedDate: '2026-12-04',
            isWeekend: true,
        });

        // Domingo 06/12/2026 18:00 Caracas (22:00 UTC) -> viernes 04/12
        expect(expectedBcvBusinessDateCaracas(new Date('2026-12-06T22:00:00Z'))).toEqual({
            expectedDate: '2026-12-04',
            isWeekend: true,
        });

        // Domingo 01/03/2026 10:00 Caracas -> viernes 27/02/2026 (cambio de mes)
        expect(expectedBcvBusinessDateCaracas(new Date('2026-03-01T14:00:00Z'))).toEqual({
            expectedDate: '2026-02-27',
            isWeekend: true,
        });
    });

    it('marks Friday rate as current on weekend and stale on Monday', () => {
        const fridayRate = {
            rate: '931.25',
            effective_at: '2026-12-04T21:00:00Z',
            date: '2026-12-04',
        };

        expect(evaluateExchangeRateFreshness(fridayRate, new Date('2026-12-05T15:00:00Z')).status).toBe('current');
        expect(evaluateExchangeRateFreshness(fridayRate, new Date('2026-12-06T20:00:00Z')).status).toBe('current');
        expect(evaluateExchangeRateFreshness(fridayRate, new Date('2026-12-07T14:00:00Z')).status).toBe('stale');

        const thursdayRate = {
            rate: '920.00',
            effective_at: '2026-12-03T21:00:00Z',
            date: '2026-12-03',
        };
        expect(evaluateExchangeRateFreshness(thursdayRate, new Date('2026-12-05T15:00:00Z')).status).toBe('stale');
        expect(evaluateExchangeRateFreshness(null, new Date('2026-12-07T14:00:00Z')).status).toBe('missing');
    });

    it('shows stale rate banner with manual link online for users who can manage rates', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-07T14:00:00Z'));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makePosSnapshot({
                    permissions: { can_sell_credit: false, can_override_credit: false, can_manage_rates: true },
                }),
            },
        });
        await flushPromises();

        const banner = wrapper.find('[data-testid="pos-stale-rate-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.text()).toContain('Tasa BCV del 01/12: 931,25');
        expect(banner.text()).toContain('No hay tasa BCV para hoy. Regístrala manualmente.');

        const link = wrapper.find('[data-testid="pos-register-rate-link"]');
        expect(link.exists()).toBe(true);
        expect(link.attributes('href')).toBe('/admin/exchange-rates');

        wrapper.unmount();
    });

    it('shows stale rate banner without manual link for cashiers without rates.manage', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-07T14:00:00Z'));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makePosSnapshot({
                    permissions: { can_sell_credit: false, can_override_credit: false, can_manage_rates: false },
                }),
            },
        });
        await flushPromises();

        const banner = wrapper.find('[data-testid="pos-stale-rate-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.text()).toContain('No hay tasa BCV para hoy. Avisa a administración para actualizarla.');
        expect(wrapper.find('[data-testid="pos-register-rate-link"]').exists()).toBe(false);

        wrapper.unmount();
    });

    it('hides stale rate banner on Saturday when Friday rate is loaded', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-05T15:00:00Z'));

        const wrapper = mount(PosWorkspace, {
            props: {
                bootstrap: makePosSnapshot({
                    exchange_rate: {
                        rate: '931.25',
                        effective_at: '2026-12-04T21:00:00Z',
                        date: '2026-12-04',
                    },
                }),
            },
        });
        await flushPromises();

        expect(wrapper.find('[data-testid="pos-stale-rate-banner"]').exists()).toBe(false);

        wrapper.unmount();
    });
});
