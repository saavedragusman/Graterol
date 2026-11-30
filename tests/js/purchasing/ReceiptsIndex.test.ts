import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ReceiptsIndex from '@/pages/purchasing/ReceiptsIndex.vue';

let pageFlash: { status?: string | null } = {};

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { flash: pageFlash } }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots, attrs }) => () => h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
}));

describe('ReceiptsIndex', () => {
    beforeEach(() => {
        pageFlash = {};
    });

    it('usa encabezado floor, pluralización natural y overflow-hidden en la lista', () => {
        const wrapper = mount(ReceiptsIndex, {
            props: {
                purchases: [
                    { id: 1, supplier: { name: 'Proveedor Uno' }, supplier_invoice_number: 'F-01', lines_count: 1 },
                    { id: 2, supplier: { name: 'Proveedor Dos' }, supplier_invoice_number: 'F-02', lines_count: 3 },
                ],
            },
        });

        expect(wrapper.get('header').classes()).toContain('bg-brand-strong');
        expect(wrapper.get('ul').classes()).toContain('overflow-hidden');
        expect(wrapper.text()).toContain('Factura F-01 · 1 línea');
        expect(wrapper.text()).toContain('Factura F-02 · 3 líneas');
        expect(wrapper.text()).not.toContain('línea(s)');
    });

    it('muestra el aviso flash.status tras confirmar recepción', () => {
        pageFlash = { status: 'Recepción confirmada.' };

        const wrapper = mount(ReceiptsIndex, { props: { purchases: [] } });

        expect(wrapper.get('[role="status"]').text()).toBe('Recepción confirmada.');
    });
});
