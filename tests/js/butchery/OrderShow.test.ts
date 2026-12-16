import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import OrderShow from '@/pages/butchery/OrderShow.vue';

const patch = vi.fn();
const post = vi.fn();
let pageErrors: Record<string, string> = {};

vi.mock('@inertiajs/vue3', () => ({
    router: {
        patch: (...args: unknown[]) => patch(...args),
        post: (...args: unknown[]) => post(...args),
    },
    usePage: () => ({ props: { errors: pageErrors } }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}));

const order = {
    id: 5,
    code: 'DSP-0005',
    status: 'open',
    input_weight_kg: '20.000',
    expected_shrinkage_percent: '1.00',
    batch: { code: 'L-0001', total_cost: '125.0000', product: { name: 'Pollo entero' } },
    butcher: { name: 'Carlos' },
    lines: [
        {
            id: 1,
            cut_product: { name: 'Filete' },
            expected_yield_percent: '99.00',
            expected_weight_kg: '19.800',
            actual_weight_kg: null,
            deviation_percent: null,
            allocated_cost: null,
        },
    ],
};

function mountScreen(inputCost: { usd: string | null; bs: string | null; rate: string | null }) {
    return mount(OrderShow, {
        props: { order, inputCost, deviationThresholdPercent: '2.00' },
    });
}

describe('OrderShow: costo de la entrada [DEC-07]', () => {
    it('muestra el costo de la entrada en $ y Bs, y el $ en la frase del cierre', () => {
        const wrapper = mountScreen({ usd: '$ 25,51', bs: 'Bs 2.181,11', rate: 'Bs 85,50' });

        expect(wrapper.text()).toContain('Costo lote');
        expect(wrapper.find('[data-line="usd"]').text()).toBe('$ 25,51');
        expect(wrapper.find('[data-line="bs"]').text()).toContain('Bs 2.181,11');
        expect(wrapper.text()).toContain('Al cerrar, el costo de $ 25,51 se reparte');
    });

    it('sin tasa solo muestra la moneda original', () => {
        const wrapper = mountScreen({ usd: null, bs: 'Bs 25,51', rate: null });

        expect(wrapper.find('[data-line="usd"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Al cerrar, el costo de Bs 25,51 se reparte');
    });

    it('muestra el % esperado en es-VE', () => {
        const wrapper = mountScreen({ usd: '$ 25,51', bs: null, rate: null });

        expect(wrapper.text()).toContain('99,00 %');
        expect(wrapper.text()).not.toContain('99.00 %');
    });
});

describe('OrderShow: layout, jerarquía CTA y formularios', () => {
    it('mantiene un único CTA accent en pantalla y botones de fila en primary', () => {
        pageErrors = {};
        const wrapper = mountScreen({ usd: '$ 25,51', bs: 'Bs 2.181,11', rate: 'Bs 85,50' });

        const accentButtons = wrapper.findAll('button.bg-accent');
        expect(accentButtons).toHaveLength(1);
        expect(accentButtons[0].text()).toBe('Cerrar orden');

        const rowButton = wrapper.get('form button[type="submit"]');
        expect(rowButton.classes()).toContain('bg-brand');
    });

    it('aplica font-display, overflow-hidden y padding inferior según estado', () => {
        pageErrors = { close: 'Faltan cortes por pesar.' };
        const openWithError = mountScreen({ usd: '$ 25,51', bs: 'Bs 2.181,11', rate: 'Bs 85,50' });

        expect(openWithError.get('h2').classes()).toContain('font-display');
        expect(openWithError.get('main').classes()).toContain('pb-52');
        expect(openWithError.find('section.overflow-hidden').exists()).toBe(true);

        pageErrors = {};
        const closedWrapper = mount(OrderShow, {
            props: {
                order: { ...order, status: 'closed' },
                inputCost: { usd: '$ 25,51', bs: null, rate: null },
                deviationThresholdPercent: '2.00',
            },
        });
        expect(closedWrapper.get('main').classes()).toContain('pb-6');
    });

    it('registra peso vía submit del formulario y muestra "Guardando…"', async () => {
        patch.mockClear();
        pageErrors = {};
        const wrapper = mountScreen({ usd: '$ 25,51', bs: null, rate: null });

        await wrapper.get('input[inputmode="decimal"]').setValue('19,800');
        await wrapper.get('form').trigger('submit');

        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch.mock.calls[0][1]).toEqual({ actual_weight_kg: '19.800' });
        expect(wrapper.get('form button[type="submit"]').text()).toBe('Guardando…');
    });

    it('permite editar el peso de una línea ya registrada mientras la orden sigue abierta', async () => {
        patch.mockClear();
        pageErrors = {};
        const wrapper = mount(OrderShow, {
            props: {
                order: {
                    id: 5,
                    code: 'D-00005',
                    status: 'open',
                    input_weight_kg: '50.000',
                    expected_shrinkage_percent: '5.50',
                    batch: { code: 'L-0013', total_cost: '100.00', product: { name: 'Res de canal' } },
                    butcher: { name: 'Carlos' },
                    lines: [
                        {
                            id: 10,
                            cut_product: { name: 'Pollo de res' },
                            expected_yield_percent: '1.50',
                            expected_weight_kg: '0.750',
                            actual_weight_kg: '49.000',
                            deviation_percent: null,
                            allocated_cost: null,
                        },
                    ],
                },
                inputCost: { usd: '$ 100,00', bs: null, rate: null },
                deviationThresholdPercent: '2.00',
            },
        });

        expect(wrapper.find('form').exists()).toBe(false);
        await wrapper.get('[data-testid="edit-line-weight"]').trigger('click');

        const input = wrapper.get('input[inputmode="decimal"]');
        expect((input.element as HTMLInputElement).value).toBe('49,00');

        await input.setValue('0,75');
        await wrapper.get('form').trigger('submit');

        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch.mock.calls[0][0]).toBe('/butchery/orders/5/lines/10');
        expect(patch.mock.calls[0][1]).toEqual({ actual_weight_kg: '0.75' });
    });

    it('edita correctamente pesos >= 1.000 kg sin contaminar el valor con separador de miles', async () => {
        patch.mockClear();
        pageErrors = {};
        const wrapper = mount(OrderShow, {
            props: {
                order: {
                    ...order,
                    input_weight_kg: '2000.000',
                    lines: [
                        {
                            id: 11,
                            cut_product: { name: 'Pecho' },
                            expected_yield_percent: '60.00',
                            expected_weight_kg: '1200.000',
                            actual_weight_kg: '1250.500',
                            deviation_percent: '2.53',
                            allocated_cost: null,
                        },
                    ],
                },
                inputCost: { usd: '$ 4.000,00', bs: null, rate: null },
                deviationThresholdPercent: '2.00',
            },
        });

        await wrapper.get('[data-testid="edit-line-weight"]').trigger('click');

        const input = wrapper.get('input[inputmode="decimal"]');
        expect((input.element as HTMLInputElement).value).toBe('1250,50');

        await wrapper.get('form').trigger('submit');

        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch.mock.calls[0][1]).toEqual({ actual_weight_kg: '1250.50' });
    });

    it('muestra el aviso y motivo correcto cuando la orden fue anulada', () => {
        pageErrors = {};
        const wrapper = mount(OrderShow, {
            props: {
                order: {
                    ...order,
                    status: 'voided',
                    void_reason: 'Lote equivocado al abrir',
                },
                inputCost: { usd: '$ 25,51', bs: null, rate: null },
                deviationThresholdPercent: '2.00',
            },
        });

        expect(wrapper.text()).toContain('Orden anulada.');
        expect(wrapper.text()).toContain('Lote equivocado al abrir');
        expect(wrapper.text()).not.toContain('Orden cerrada.');
    });

    it('muestra alerta preventiva de merma cuando la merma acumulada supera la esperada [BR-11]', () => {
        pageErrors = {};
        const wrapper = mount(OrderShow, {
            props: {
                order: {
                    ...order,
                    lines: [
                        {
                            ...order.lines[0],
                            actual_weight_kg: '18.500',
                            deviation_percent: '-6.50',
                        },
                    ],
                },
                inputCost: { usd: '$ 25,51', bs: null, rate: null },
                deviationThresholdPercent: '2.00',
            },
        });

        const alert = wrapper.get('[data-testid="shrinkage-deviation-alert"]');
        expect(alert.text()).toContain('Merma acumulada');
        expect(alert.text()).toContain('1,50 kg');
        expect(alert.text()).toContain('0,20 kg');
    });
});
