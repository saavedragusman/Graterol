import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ReceiptShow from '@/pages/purchasing/ReceiptShow.vue';

const post = vi.fn();
let pageErrors: Record<string, string> = {};

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args) },
    usePage: () => ({ props: { errors: pageErrors } }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}));

const purchase = {
    id: 7,
    supplier: { name: 'Proveedor de prueba' },
    supplier_invoice_number: 'F-0001',
    lines: [
        { id: 11, product: { name: 'Canal de res' }, invoiced_weight_kg: '100.000', invoiced_pieces: 2 },
    ],
};

function mountScreen() {
    const errors: unknown[] = [];
    const wrapper = mount(ReceiptShow, {
        props: { purchase },
        global: {
            config: {
                errorHandler: (error) => {
                    errors.push(error);
                },
            },
        },
    });

    return { wrapper, errors };
}

describe('ReceiptShow [BR-06]', () => {
    beforeEach(() => {
        post.mockClear();
        pageErrors = {};
    });

    it('[BR-06] no confirma mientras falte el peso de una línea', () => {
        const { wrapper } = mountScreen();

        expect(wrapper.get('button').attributes('disabled')).toBeDefined();
    });

    it('[BR-06] escribir el peso no rompe la pantalla y habilita la confirmación', async () => {
        const { wrapper, errors } = mountScreen();

        await wrapper.get('input[inputmode="decimal"]').setValue('98.450');

        expect(errors).toEqual([]);
        expect(wrapper.text()).toContain('Canal de res');
        expect(wrapper.get('button').attributes('disabled')).toBeUndefined();
    });

    it('[BR-06] envía el peso como texto, sin pasar por float', async () => {
        const { wrapper } = mountScreen();

        await wrapper.get('input[inputmode="decimal"]').setValue('98.450');
        await wrapper.get('form').trigger('submit');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/purchasing/receipts/7/confirm');
        expect(post.mock.calls[0][1]).toEqual({
            lines: [{ id: 11, received_weight_kg: '98.450', received_pieces: 2, expires_on: null }],
        });
    });

    it('usa input numérico de texto sin type=number para piezas y contenedor amplio en tablet', () => {
        const { wrapper } = mountScreen();
        const piecesInput = wrapper.get('input[inputmode="numeric"]');

        expect(piecesInput.attributes('type')).toBe('text');
        expect(piecesInput.attributes('pattern')).toBe('[0-9]*');
        expect(wrapper.get('main').classes()).toEqual(expect.arrayContaining(['md:max-w-3xl', 'lg:max-w-4xl']));
    });
});

describe('ReceiptShow: coma decimal', () => {
    it('normaliza "98,450" a "98.450" antes de enviar', async () => {
        post.mockClear();
        const { wrapper } = mountScreen();

        await wrapper.get('input[inputmode="decimal"]').setValue('98,450');
        await wrapper.get('form').trigger('submit');

        expect(post.mock.calls[0][1]).toEqual({
            lines: [{ id: 11, received_weight_kg: '98.450', received_pieces: 2, expires_on: null }],
        });
    });
});

describe('ReceiptShow: Vence [DEC-12]', () => {
    it('envía la fecha de vencimiento escrita como Y-m-d', async () => {
        post.mockClear();
        const { wrapper } = mountScreen();

        await wrapper.get('input[inputmode="decimal"]').setValue('98.450');
        await wrapper.get('input[type="date"]').setValue('2026-12-15');
        await wrapper.get('form').trigger('submit');

        expect(post.mock.calls[0][1]).toEqual({
            lines: [{ id: 11, received_weight_kg: '98.450', received_pieces: 2, expires_on: '2026-12-15' }],
        });
    });
});

describe('ReceiptShow: errores de servidor y UX de piso', () => {
    beforeEach(() => {
        post.mockClear();
        pageErrors = {};
    });

    it('muestra errores por campo y error general en la barra inferior', () => {
        pageErrors = {
            'lines.0.received_weight_kg': 'El peso debe ser mayor a cero.',
            'lines.0.received_pieces': 'Las piezas deben ser un entero.',
            'lines.0.expires_on': 'La fecha no es válida.',
            lines: 'La compra ya fue recibida.',
        };

        const { wrapper } = mountScreen();

        expect(wrapper.text()).toContain('El peso debe ser mayor a cero.');
        expect(wrapper.text()).toContain('Las piezas deben ser un entero.');
        expect(wrapper.text()).toContain('La fecha no es válida.');
        expect(wrapper.text()).toContain('La compra ya fue recibida.');
        expect(wrapper.get('header').classes()).toContain('bg-brand-strong');
    });

    it('envía al hacer submit del formulario y muestra "Confirmando…" mientras envía', async () => {
        const { wrapper } = mountScreen();

        await wrapper.get('input[inputmode="decimal"]').setValue('98.450');
        await wrapper.get('form').trigger('submit');

        expect(post).toHaveBeenCalledTimes(1);
        expect(wrapper.get('button').text()).toBe('Confirmando…');
    });
});
