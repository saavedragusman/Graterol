import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AppButton from '@/components/AppButton.vue';
import AppHeader from '@/components/AppHeader.vue';
import AppIcon from '@/components/AppIcon.vue';
import AppInput from '@/components/AppInput.vue';
import AppNotice from '@/components/AppNotice.vue';
import DeviationIndicator from '@/components/DeviationIndicator.vue';
import HeaderStat from '@/components/HeaderStat.vue';
import ListRow from '@/components/ListRow.vue';
import MoneyAmount from '@/components/MoneyAmount.vue';
import ProgressBar from '@/components/ProgressBar.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import StickyActionBar from '@/components/StickyActionBar.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots, attrs }) => () => h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
    usePage: () => ({ props: { errors: {} } }),
}));

describe('DeviationIndicator [BR-11]', () => {
    it('dentro del umbral es success y sin ícono de alerta', () => {
        const wrapper = mount(DeviationIndicator, { props: { deviation: '-0.25', threshold: '2' } });

        expect(wrapper.attributes('data-tone')).toBe('success');
        expect(wrapper.find('svg').exists()).toBe(false);
        expect(wrapper.text()).toBe('−0,25 pts');
    });

    it('por encima del umbral es warning con ícono de alerta y texto accesible', () => {
        const wrapper = mount(DeviationIndicator, { props: { deviation: '-2.9', threshold: '2' } });

        expect(wrapper.attributes('data-tone')).toBe('warning');
        expect(wrapper.attributes('role')).toBe('status');
        expect(wrapper.attributes('aria-live')).toBe('polite');
        expect(wrapper.classes()).toContain('text-[14px]');
        expect(wrapper.find('svg').exists()).toBe(true);
        expect(wrapper.find('.sr-only').text()).toContain('(fuera de umbral)');
    });

    it('el umbral viene por prop', () => {
        const wrapper = mount(DeviationIndicator, { props: { deviation: '-2.9', threshold: '5' } });

        expect(wrapper.attributes('data-tone')).toBe('success');
        expect(wrapper.find('.sr-only').exists()).toBe(false);
    });
});

describe('ProgressBar', () => {
    it('expone los valores en aria-label', () => {
        const wrapper = mount(ProgressBar, {
            props: { segments: [{ percent: 92, tone: 'brand' }], label: 'Registrado 18,450 de 20,000 kg' },
        });

        expect(wrapper.attributes('aria-label')).toBe('Registrado 18,450 de 20,000 kg');
    });

    it('filtra segmentos con percent <= 0 para evitar huecos fantasma', () => {
        const wrapper = mount(ProgressBar, {
            props: {
                segments: [
                    { percent: 0, tone: 'brand' },
                    { percent: -5, tone: 'accent' },
                    { percent: 3, tone: 'neutral' },
                ],
                label: 'Progreso inicial',
            },
        });

        const bars = wrapper.findAll('[role="img"] > div');
        expect(bars).toHaveLength(1);
        expect(bars[0].classes()).toContain('bg-chart-neutral');
    });

    it('soporta los tonos semánticos extendidos', () => {
        const wrapper = mount(ProgressBar, {
            props: {
                segments: [
                    { percent: 20, tone: 'brand' },
                    { percent: 20, tone: 'brand-strong' },
                    { percent: 20, tone: 'accent' },
                    { percent: 20, tone: 'success' },
                    { percent: 20, tone: 'neutral' },
                ],
                label: 'Distribución',
            },
        });

        const bars = wrapper.findAll('[role="img"] > div');
        expect(bars.map((bar) => bar.classes())).toEqual([
            expect.arrayContaining(['bg-brand']),
            expect.arrayContaining(['bg-brand-strong']),
            expect.arrayContaining(['bg-accent']),
            expect.arrayContaining(['bg-success']),
            expect.arrayContaining(['bg-chart-neutral']),
        ]);
    });
});

describe('AppButton', () => {
    it('deshabilitado no emite click', async () => {
        const wrapper = mount(AppButton, { props: { disabled: true }, slots: { default: 'Cerrar orden' } });

        await wrapper.trigger('click');

        expect(wrapper.attributes('disabled')).toBeDefined();
        expect(wrapper.emitted('click')).toBeUndefined();
    });

    it('soporta tamaño xl para tablet y clases de interacción táctil', () => {
        const wrapper = mount(AppButton, {
            props: { variant: 'accent', size: 'xl' },
            slots: { default: 'Cobrar' },
        });

        expect(wrapper.classes()).toEqual(
            expect.arrayContaining(['h-16', 'rounded-[18px]', 'px-6', 'text-[18px]', 'font-bold', 'cursor-pointer', 'transition-colors', 'active:brightness-90']),
        );
    });

    it('alinea peso y borde de 1.5 px en variantes primary y outline con la guía visual', () => {
        const primary = mount(AppButton, { props: { variant: 'primary' }, slots: { default: 'Confirmar' } });
        const outline = mount(AppButton, { props: { variant: 'outline' }, slots: { default: 'Pesar' } });

        expect(primary.classes()).toEqual(
            expect.arrayContaining(['border-[1.5px]', 'rounded-[14px]', 'font-semibold', 'bg-brand', 'text-surface']),
        );
        expect(outline.classes()).toEqual(
            expect.arrayContaining(['border-[1.5px]', 'rounded-[14px]', 'font-semibold', 'border-brand', 'bg-surface', 'text-brand']),
        );
    });

    it('soporta prop block, variante danger con tokens semánticos y altura de 64 px en tablet para size lg', () => {
        const cta = mount(AppButton, {
            props: { variant: 'accent', size: 'lg', block: true },
            slots: { default: 'Cobrar' },
        });
        expect(cta.classes()).toEqual(expect.arrayContaining(['w-full', 'h-14', 'md:h-16']));
        expect(cta.attributes('block')).toBeUndefined();

        const danger = mount(AppButton, {
            props: { variant: 'danger', size: 'md' },
            slots: { default: 'Descartar' },
        });
        expect(danger.classes()).toEqual(
            expect.arrayContaining(['border-brand', 'bg-brand-soft', 'text-brand', 'font-semibold']),
        );
    });
});

describe('AppHeader y HeaderStat', () => {
    it('usa tokens bg-surface, font-display, backLabel configurable y columnas flexibles', () => {
        const wrapper = mount(AppHeader, {
            props: {
                variant: 'floor',
                title: 'Despiece',
                backHref: '/butchery/orders',
                backLabel: 'Volver a órdenes',
                columns: 2,
            },
            slots: {
                default: () => h(HeaderStat, { label: 'Entrada', value: '20,000 kg' }),
            },
        });

        const backLink = wrapper.get('a');
        expect(backLink.attributes('aria-label')).toBe('Volver a órdenes');
        expect(backLink.classes()).toContain('bg-surface/15');
        expect(backLink.classes()).not.toContain('bg-white/15');

        expect(wrapper.get('h1').classes()).toContain('font-display');
        expect(wrapper.find('.grid').classes()).toContain('grid-cols-2');

        const stat = wrapper.findComponent(HeaderStat);
        expect(stat.classes()).toContain('bg-surface/10');
        expect(stat.classes()).not.toContain('bg-white/10');
        expect(backLink.classes()).toEqual(expect.arrayContaining(['h-12', 'w-12']));
    });

    it('adapta 3 métricas de cabecera a grid-cols-2 en móvil y sm:grid-cols-3 desde 640px', () => {
        const wrapper = mount(AppHeader, {
            props: { title: 'Recepción', columns: 3 },
            slots: {
                default: () => [
                    h(HeaderStat, { label: 'Facturado', value: '120,000 kg' }),
                    h(HeaderStat, { label: 'Recibido', value: '118,500 kg' }),
                    h(HeaderStat, { label: 'Merma', value: '1,500 kg' }),
                ],
            },
        });

        expect(wrapper.find('.grid').classes()).toEqual(expect.arrayContaining(['grid-cols-2', 'sm:grid-cols-3']));
    });
});

describe('AppInput', () => {
    it('muestra warning, error y aria-describedby combinados con foco visible y tipografía diferenciada', () => {
        const wrapper = mount(AppInput, {
            props: {
                label: 'Peso real',
                numeric: true,
                error: 'Peso inválido',
                warning: 'Desviación alta',
            },
        });

        expect(wrapper.get('label').classes()).toContain('text-ink');

        const input = wrapper.get('input');
        expect(input.classes()).toEqual(
            expect.arrayContaining(['text-[18px]', 'font-bold', 'tabular-nums', 'text-right', 'focus:ring-2', 'focus:ring-brand/25', 'placeholder:text-ink-muted', 'disabled:bg-canvas']),
        );

        const describedBy = input.attributes('aria-describedby') ?? '';
        const errorEl = wrapper.get('[role="alert"]');
        expect(errorEl.classes()).toContain('font-semibold');
        expect(describedBy).toContain(errorEl.attributes('id'));

        const warningEl = wrapper.get('p.text-warning');
        expect(warningEl.text()).toBe('Desviación alta');
        expect(describedBy).toContain(warningEl.attributes('id'));
    });

    it('usa texto de 16 px cuando no es numérico', () => {
        const wrapper = mount(AppInput, { props: { label: 'Fecha', type: 'date' } });

        const input = wrapper.get('input');
        expect(input.classes()).toContain('text-[16px]');
        expect(input.classes()).not.toContain('text-[18px]');
    });
});

describe('AppNotice y AppIcon', () => {
    it('asigna rol, aria-live e ícono adecuados para info y success', () => {
        const infoNotice = mount(AppNotice, { props: { tone: 'info' }, slots: { default: 'Dato informativo' } });
        expect(infoNotice.attributes('role')).toBe('status');
        expect(infoNotice.attributes('aria-live')).toBe('polite');
        expect(infoNotice.classes()).toEqual(expect.arrayContaining(['bg-info-soft', 'text-info']));
        expect(infoNotice.findComponent(AppIcon).props('name')).toBe('info');

        const successNotice = mount(AppNotice, { props: { tone: 'success' }, slots: { default: 'Guardado' } });
        expect(successNotice.attributes('role')).toBe('status');
        expect(successNotice.attributes('aria-live')).toBe('polite');
        expect(successNotice.findComponent(AppIcon).props('name')).toBe('check');

        const errorNotice = mount(AppNotice, { props: { tone: 'error' }, slots: { default: 'Fallo' } });
        expect(errorNotice.attributes('role')).toBe('alert');
        expect(errorNotice.findComponent(AppIcon).props('name')).toBe('alert-triangle');
    });
});

describe('MoneyAmount', () => {
    it('muestra la divisa arriba en font-display y Bs debajo con la tasa sin repetir Bs', () => {
        const wrapper = mount(MoneyAmount, { props: { usd: '$ 25,51', bs: 'Bs 2.181,11', rate: '85,50' } });

        expect(wrapper.find('[data-line="usd"]').text()).toBe('$ 25,51');
        expect(wrapper.find('[data-line="usd"]').classes()).toContain('font-display');
        expect(wrapper.find('[data-line="bs"]').text()).toBe('Bs 2.181,11 · tasa 85,50');
        expect(wrapper.find('[data-line="bs"]').classes()).toContain('text-ink-muted');
    });

    it('sin Bs (sin tasa) muestra solo la línea de la divisa', () => {
        const wrapper = mount(MoneyAmount, { props: { usd: '$ 9,50', bs: null } });

        expect(wrapper.find('[data-line="usd"]').text()).toBe('$ 9,50');
        expect(wrapper.find('[data-line="bs"]').exists()).toBe(false);
    });

    it('sin divisa (monto en Bs sin tasa) muestra solo el Bs', () => {
        const wrapper = mount(MoneyAmount, { props: { usd: null, bs: 'Bs 125,00' } });

        expect(wrapper.find('[data-line="usd"]').exists()).toBe(false);
        expect(wrapper.find('[data-line="bs"]').text()).toBe('Bs 125,00');
    });

    it('soporta tamaño xl, tono brand y muestra guion largo cuando ambos son null', () => {
        const hero = mount(MoneyAmount, { props: { usd: '$ 120,00', bs: null, size: 'xl', tone: 'brand' } });
        expect(hero.find('[data-line="usd"]').classes()).toEqual(
            expect.arrayContaining(['font-display', 'text-[40px]', 'font-extrabold', 'text-brand-strong']),
        );

        const empty = mount(MoneyAmount, { props: { usd: null, bs: null } });
        expect(empty.find('[data-line="empty"]').text()).toBe('—');
        expect(empty.find('[data-line="empty"]').classes()).toContain('text-ink-muted');
    });
});

describe('StatusBadge', () => {
    it('soporta tono danger y leading-tight', () => {
        const wrapper = mount(StatusBadge, { props: { tone: 'danger' }, slots: { default: 'Bloqueado' } });

        expect(wrapper.classes()).toEqual(expect.arrayContaining(['bg-brand-soft', 'text-brand', 'leading-tight']));
    });
});

describe('ListRow', () => {
    it('aplica feedback táctil en enlaces y tabular-nums en subtítulo y slot derecho', () => {
        const wrapper = mount(ListRow, {
            props: { title: 'DSP-0001', subtitle: '20,000 kg', href: '/butchery/orders/1' },
            slots: { default: () => h('span', '$ 25,00') },
        });

        expect(wrapper.classes()).toEqual(expect.arrayContaining(['transition-colors', 'hover:bg-canvas/70', 'active:bg-canvas']));
        expect(wrapper.text()).toContain('20,000 kg');
        expect(wrapper.findAll('.tabular-nums')).toHaveLength(2);
    });
});

describe('StickyActionBar', () => {
    it('usa z-20 y padding inferior con safe-area', () => {
        const wrapper = mount(StickyActionBar, { slots: { default: () => h('button', 'Confirmar') } });

        expect(wrapper.classes()).toContain('z-20');
        expect(wrapper.classes()).toContain('pb-[calc(1.25rem+env(safe-area-inset-bottom))]');
    });

    it('se desfija cuando visualViewport se reduce por teclado virtual y limpia listeners al desmontar [C3]', async () => {
        const listeners = new Map<string, Set<EventListener>>();
        const fakeVv = {
            height: 800,
            addEventListener: vi.fn((type: string, cb: EventListener, opts?: { signal?: AbortSignal }) => {
                const set = listeners.get(type) ?? new Set<EventListener>();
                set.add(cb);
                listeners.set(type, set);
                opts?.signal?.addEventListener('abort', () => set.delete(cb));
            }),
            removeEventListener: vi.fn(),
        };
        const originalInnerHeight = window.innerHeight;
        Object.defineProperty(window, 'innerHeight', { value: 800, configurable: true });
        Object.defineProperty(window, 'visualViewport', { value: fakeVv, configurable: true });

        try {
            const wrapper = mount(StickyActionBar, { slots: { default: () => h('button', 'Confirmar') } });
            expect(wrapper.attributes('data-keyboard-unpinned')).toBe('false');
            expect(wrapper.classes()).toContain('fixed');

            fakeVv.height = 460;
            for (const cb of listeners.get('resize') ?? []) {
                cb(new Event('resize'));
            }
            await wrapper.vm.$nextTick();

            expect(wrapper.attributes('data-keyboard-unpinned')).toBe('true');
            expect(wrapper.classes()).toContain('static');
            expect(wrapper.classes()).not.toContain('fixed');

            wrapper.unmount();
            expect(listeners.get('resize')?.size ?? 0).toBe(0);
        } finally {
            Object.defineProperty(window, 'innerHeight', { value: originalInnerHeight, configurable: true });
            Object.defineProperty(window, 'visualViewport', { value: undefined, configurable: true });
        }
    });
});
