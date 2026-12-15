import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import OrdersIndex from '@/pages/butchery/OrdersIndex.vue';

const post = vi.fn();
let pageErrors: Record<string, string> = {};
let pageFlash: { status?: string | null } = {};

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args) },
    usePage: () => ({ props: { errors: pageErrors, flash: pageFlash } }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots, attrs }) => () => h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
}));

describe('OrdersIndex', () => {
    beforeEach(() => {
        post.mockClear();
        pageErrors = {};
        pageFlash = {};
    });

    it('muestra carnicero y peso en órdenes abiertas, font-display y overflow-hidden', () => {
        const wrapper = mount(OrdersIndex, {
            props: {
                openOrders: [
                    {
                        id: 5,
                        code: 'DSP-0005',
                        batch: { id: 1, code: 'L-0001', product: { name: 'Pollo entero' } },
                        butcher: { name: 'Carlos' },
                        input_weight_kg: '20.000',
                    },
                ],
                availableBatches: [],
            },
        });

        expect(wrapper.findAll('h2').every((heading) => heading.classes().includes('font-display'))).toBe(true);
        expect(wrapper.get('ul').classes()).toContain('overflow-hidden');
        expect(wrapper.text()).toContain('20,00 kg');
        expect(wrapper.text()).toContain('Carlos');
    });

    it('envía apertura de orden por submit y muestra errores de input_weight_kg', async () => {
        pageErrors = { input_weight_kg: 'Supera el saldo disponible del lote.' };

        const wrapper = mount(OrdersIndex, {
            props: {
                openOrders: [],
                availableBatches: [
                    { id: 9, code: 'L-0009', product_name: 'Res en canal', available_weight_kg: '50.000' },
                ],
            },
        });

        await wrapper.get('input[inputmode="decimal"]').setValue('60,000');
        await wrapper.get('form').trigger('submit');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][1]).toEqual({ batch_id: 9, input_weight_kg: '60.000' });
        expect(wrapper.get('button[type="submit"]').text()).toBe('Abriendo…');
        expect(wrapper.text()).toContain('Supera el saldo disponible del lote.');
    });

    it('muestra el aviso flash.status de confirmación cuando llega del servidor', () => {
        pageFlash = { status: 'Orden de despiece cerrada.' };

        const wrapper = mount(OrdersIndex, {
            props: { openOrders: [], availableBatches: [] },
        });

        expect(wrapper.get('[role="status"]').text()).toBe('Orden de despiece cerrada.');
    });

    it('muestra compra, factura, proveedor, recepción y vencimiento en lotes disponibles', () => {
        const wrapper = mount(OrdersIndex, {
            props: {
                openOrders: [],
                availableBatches: [
                    {
                        id: 10,
                        code: 'L-0009',
                        product_name: 'Pollo entero',
                        available_weight_kg: '950.000',
                        purchase_id: 6,
                        purchase_invoice_number: 'F-0042',
                        supplier_name: 'Avícola de prueba',
                        received_at: '2026-11-27T12:00:00Z',
                        expires_at: '2026-11-28',
                    },
                    {
                        id: 11,
                        code: 'L-0002',
                        product_name: 'Pollo entero',
                        available_weight_kg: '50.000',
                        purchase_id: 3,
                        purchase_invoice_number: null,
                        supplier_name: 'Proveedor sin factura',
                        received_at: '2026-11-17T12:00:00Z',
                        expires_at: null,
                    },
                ],
            },
        });

        const text = wrapper.text();
        expect(text).toContain('Compra #6 · Fact. F-0042 · Avícola de prueba · Recibido 27/11');
        expect(text).toContain('Vence 28/11');
        expect(text).toContain('Compra #3 · Proveedor sin factura · Recibido 17/11');
    });
});
