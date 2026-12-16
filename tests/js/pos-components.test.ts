import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AppIcon, { type IconName } from '@/components/AppIcon.vue';
import BottomNav, { type BottomNavItem } from '@/components/BottomNav.vue';
import BottomSheet from '@/components/BottomSheet.vue';
import NumericKeypad from '@/components/NumericKeypad.vue';
import PaymentMethodTile from '@/components/PaymentMethodTile.vue';
import ProductTile from '@/components/ProductTile.vue';
import SegmentedControl from '@/components/SegmentedControl.vue';
import SyncStatus from '@/components/SyncStatus.vue';
import TaxBadge from '@/components/TaxBadge.vue';
import WeightDisplay from '@/components/WeightDisplay.vue';
import { formatMoney, formatShortDate } from '@/lib/format';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots, attrs }) => () => h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
}));

afterEach(() => {
    vi.useRealTimers();
});

describe('formatMoney y formatShortDate [es-VE / America/Caracas]', () => {
    it('formatea montos en USD, VES y sin moneda en formato es-VE con 2 decimales', () => {
        expect(formatMoney('1284.5', 'USD')).toBe('$ 1.284,50');
        expect(formatMoney('4246.12', 'VES')).toBe('Bs 4.246,12');
        expect(formatMoney('18.18')).toBe('18,18');
        expect(formatMoney('-5.25', 'USD')).toBe('−$ 5,25');
        expect(formatMoney('-0.001', 'VES')).toBe('Bs 0,00');
    });

    it('formatea fechas cortas dd/mm respetando America/Caracas y fechas YYYY-MM-DD sin desfase', () => {
        expect(formatShortDate('2026-11-20T03:30:00Z')).toBe('19/11');
        expect(formatShortDate('2026-11-30')).toBe('30/11');
        expect(formatShortDate('2026-04-18')).toBe('18/04');
    });
});

describe('WeightDisplay [BR-18]', () => {
    it('muestra peso grande en font-display tabular con unidad y subrayado brand', () => {
        const wrapper = mount(WeightDisplay, {
            props: {
                value: '1,250',
                unit: 'kg',
                subtotalUsd: '$ 6,88',
                subtotalBs: 'Bs 1.606,89',
            },
        });

        expect(wrapper.classes()).toEqual(expect.arrayContaining(['border-b-2', 'border-brand', 'tabular-nums']));

        const valueEl = wrapper.get('[data-weight-value]');
        expect(valueEl.text()).toBe('1,250');
        expect(valueEl.classes()).toEqual(expect.arrayContaining(['font-display', 'font-extrabold', 'text-[44px]', 'sm:text-[48px]', 'tabular-nums']));

        const unitEl = wrapper.get('[data-weight-unit]');
        expect(unitEl.text()).toBe('kg');
        expect(unitEl.classes()).toContain('text-[22px]');

        expect(wrapper.get('[data-subtotal-usd]').text()).toBe('$ 6,88');
        expect(wrapper.get('[data-subtotal-bs]').text()).toBe('Bs 1.606,89');
    });

    it('muestra 0 tenue cuando el valor está vacío y soporta unidad und', () => {
        const wrapper = mount(WeightDisplay, { props: { value: '', unit: 'und' } });

        const valueEl = wrapper.get('[data-weight-value]');
        expect(valueEl.text()).toBe('0');
        expect(valueEl.attributes('data-empty')).toBe('true');
        expect(wrapper.get('[data-weight-unit]').text()).toBe('und');
    });
});

describe('NumericKeypad [BR-18]', () => {
    it('renderiza grilla 3x4 con teclas >= 52px y emite dígitos, coma y borrado', async () => {
        const wrapper = mount(NumericKeypad);
        const buttons = wrapper.findAll('button');

        expect(buttons).toHaveLength(12);
        for (const btn of buttons) {
            expect(btn.classes()).toEqual(expect.arrayContaining(['min-h-[52px]', 'active:scale-[0.98]']));
        }

        await wrapper.get('[data-key="7"]').trigger('click');
        await wrapper.get('[data-key=","]').trigger('click');
        await wrapper.get('[data-key="5"]').trigger('click');
        await wrapper.get('[data-key="backspace"]').trigger('click');

        expect(wrapper.emitted('press')).toEqual([['7'], [','], ['5']]);
        expect(wrapper.emitted('backspace')).toHaveLength(1);
        expect(wrapper.get('[data-key="backspace"]').attributes('aria-label')).toBe('Borrar');
    });

    it('deshabilita la coma decimal para productos por pieza entera', async () => {
        const wrapper = mount(NumericKeypad, { props: { allowDecimal: false } });
        const commaBtn = wrapper.get('[data-key=","]');

        expect(commaBtn.attributes('disabled')).toBeDefined();
        await commaBtn.trigger('click');
        expect(wrapper.emitted('press')).toBeUndefined();
    });
});

describe('BottomSheet', () => {
    it('no renderiza contenido cuando open=false y abre <dialog> nativo con showModal cuando open=true [C1]', async () => {
        const showModalSpy = vi.fn(function (this: HTMLDialogElement) {
            this.setAttribute('open', '');
        });
        const closeSpy = vi.fn(function (this: HTMLDialogElement) {
            this.removeAttribute('open');
            this.dispatchEvent(new Event('close'));
        });
        const originalShowModal = HTMLDialogElement.prototype.showModal;
        const originalClose = HTMLDialogElement.prototype.close;
        HTMLDialogElement.prototype.showModal = showModalSpy;
        HTMLDialogElement.prototype.close = closeSpy;

        try {
            const closed = mount(BottomSheet, { props: { open: false, title: 'Pesar producto' } });
            await closed.vm.$nextTick();
            expect(closed.get('dialog').attributes('open')).toBeUndefined();
            expect(closed.find('[data-sheet-handle]').exists()).toBe(false);
            expect(showModalSpy).not.toHaveBeenCalled();

            const open = mount(BottomSheet, {
                props: { open: true, title: 'Pechuga de pollo', subtitle: '$ 5,50 por kg' },
                slots: { default: '<p>Contenido</p>' },
            });
            await open.vm.$nextTick();

            const dialog = open.get('dialog');
            expect(showModalSpy).toHaveBeenCalledTimes(1);
            expect(dialog.attributes('closedby')).toBe('any');
            expect(dialog.attributes('role')).toBeUndefined();
            expect(dialog.attributes('aria-modal')).toBeUndefined();
            expect(dialog.classes()).toEqual(expect.arrayContaining(['bottom-sheet-dialog', 'rounded-t-[28px]', 'bg-surface']));
            expect(open.get('[data-sheet-handle]').classes()).toEqual(expect.arrayContaining(['w-10', 'h-[5px]']));
            expect(open.text()).toContain('Pechuga de pollo');
            expect(open.text()).toContain('$ 5,50 por kg');

            closed.unmount();
            open.unmount();
        } finally {
            HTMLDialogElement.prototype.showModal = originalShowModal;
            HTMLDialogElement.prototype.close = originalClose;
        }
    });

    it('acota la hoja en escritorio/tablet con el tope del breakpoint md y lo amplía con maxWidth="lg" [S2]', async () => {
        const normal = mount(BottomSheet, { props: { open: true, title: 'Notificaciones' } });
        await normal.vm.$nextTick();

        const normalDialog = normal.get('dialog');
        expect(normalDialog.classes()).toEqual(expect.arrayContaining(['w-full', 'max-w-none', 'md:max-w-lg']));

        const wide = mount(BottomSheet, { props: { open: true, title: 'Detalle de venta', maxWidth: 'lg' } });
        await wide.vm.$nextTick();

        expect(wide.get('dialog').classes()).toEqual(expect.arrayContaining(['max-w-none', 'md:max-w-2xl']));

        normal.unmount();
        wide.unmount();
    });

    it('cierra al hacer clic en el backdrop (fallback Safari), disparar cancel/Escape o pulsar cerrar [C1]', async () => {
        const wrapper = mount(BottomSheet, { props: { open: true, title: 'Detalle' } });
        await wrapper.vm.$nextTick();

        const dialog = wrapper.get('dialog');
        // Clic en el backdrop fuera del rectángulo del diálogo.
        await dialog.trigger('click', { clientX: 5, clientY: 5 });
        expect(wrapper.emitted('update:open')).toEqual([[false]]);
        expect(wrapper.emitted('close')).toHaveLength(1);

        // Evento nativo cancel (Escape / gesto atrás móvil).
        await dialog.trigger('cancel');
        expect(wrapper.emitted('close')).toHaveLength(2);

        // Botón táctil de cierre (48x48px).
        await wrapper.get('[data-sheet-close]').trigger('click');
        expect(wrapper.emitted('close')).toHaveLength(3);

        wrapper.unmount();
    });

    it('no cierra cuando dismissible=false y marca closedby="none" [C1]', async () => {
        const wrapper = mount(BottomSheet, { props: { open: true, title: 'Obligatorio', dismissible: false } });
        await wrapper.vm.$nextTick();

        const dialog = wrapper.get('dialog');
        expect(dialog.attributes('closedby')).toBe('none');
        expect(wrapper.find('[data-sheet-close]').exists()).toBe(false);

        await dialog.trigger('click', { clientX: 5, clientY: 5 });
        const cancelEvent = new Event('cancel', { cancelable: true });
        dialog.element.dispatchEvent(cancelEvent);
        expect(cancelEvent.defaultPrevented).toBe(true);
        expect(wrapper.emitted('close')).toBeUndefined();

        wrapper.unmount();
    });
});

describe('SegmentedControl', () => {
    const options = [
        { value: 'manual', label: 'Digitar peso' },
        { value: 'barcode', label: 'Leer etiqueta' },
    ];

    it('marca el segmento activo con bg-surface shadow-sm y actualiza v-model', async () => {
        const wrapper = mount(SegmentedControl, {
            props: { modelValue: 'manual', options, ariaLabel: 'Modo de captura' },
        });

        expect(wrapper.attributes('role')).toBe('radiogroup');
        expect(wrapper.classes()).toEqual(expect.arrayContaining(['bg-canvas', 'rounded-[14px]', 'p-1']));

        const radios = wrapper.findAll('[role="radio"]');
        expect(radios).toHaveLength(2);
        expect(radios[0].attributes('aria-checked')).toBe('true');
        expect(radios[0].classes()).toEqual(expect.arrayContaining(['bg-surface', 'shadow-sm', 'text-ink', 'font-semibold', 'min-h-[40px]']));
        expect(radios[1].attributes('aria-checked')).toBe('false');

        await radios[1].trigger('click');
        expect(wrapper.emitted('update:modelValue')).toEqual([['barcode']]);
    });

    it('navega entre opciones con flechas de teclado', async () => {
        const wrapper = mount(SegmentedControl, {
            props: { modelValue: 'manual', options },
        });

        await wrapper.findAll('[role="radio"]')[0].trigger('keydown', { key: 'ArrowRight' });
        expect(wrapper.emitted('update:modelValue')).toEqual([['barcode']]);
    });
});

describe('TaxBadge [BR-05 / BR-24]', () => {
    it('muestra (E) exento en success-soft/success cuando está exento', () => {
        const wrapper = mount(TaxBadge, { props: { isExempt: true, taxRate: '0.00' } });

        expect(wrapper.text()).toBe('(E) exento');
        expect(wrapper.attributes('data-tax-state')).toBe('exempt');
        expect(wrapper.classes()).toEqual(expect.arrayContaining(['bg-success-soft', 'text-success']));
    });

    it('soporta modo compacto y alícuotas configurables en info-soft/info', () => {
        const compact = mount(TaxBadge, { props: { isExempt: true, compact: true } });
        expect(compact.text()).toBe('(E)');

        const iva16 = mount(TaxBadge, { props: { isExempt: false, taxRate: '16.00' } });
        expect(iva16.text()).toBe('IVA 16 %');
        expect(iva16.attributes('data-tax-state')).toBe('taxed');
        expect(iva16.classes()).toEqual(expect.arrayContaining(['bg-info-soft', 'text-info']));

        const iva8 = mount(TaxBadge, { props: { isExempt: false, taxRate: 8.5 } });
        expect(iva8.text()).toBe('IVA 8,5 %');
    });
});

describe('ProductTile [BR-04 / BR-05 / BR-18]', () => {
    it('muestra nombre, precio en font-display brand-strong, stock y TaxBadge', async () => {
        const wrapper = mount(ProductTile, {
            props: {
                name: 'Pechuga de pollo',
                priceUsd: '5.50',
                unit: 'kg',
                stock: '18.200',
                isExempt: true,
                pluCode: '00102',
            },
        });

        expect(wrapper.text()).toContain('Pechuga de pollo');
        expect(wrapper.text()).toContain('$ 5,50');
        expect(wrapper.text()).toContain('/kg');
        expect(wrapper.text()).toContain('18,20 kg');
        expect(wrapper.text()).toContain('PLU 00102');
        expect(wrapper.findComponent(TaxBadge).exists()).toBe(true);
        expect(wrapper.classes()).toContain('bg-surface');
        expect(wrapper.html()).toContain('text-brand-strong');

        await wrapper.trigger('click');
        expect(wrapper.emitted('select')).toHaveLength(1);
    });

    it('muestra anillo ring-2 ring-brand y píldora discreta cuando está en carrito o seleccionado', () => {
        const wrapper = mount(ProductTile, {
            props: {
                name: 'Jamón de pierna',
                priceUsd: '12.00',
                unit: 'kg',
                stock: '5.200',
                isExempt: false,
                taxRate: 16,
                inCartQuantity: 0.3,
            },
        });

        expect(wrapper.classes()).toEqual(expect.arrayContaining(['ring-2', 'ring-brand']));
        expect(wrapper.attributes('aria-pressed')).toBe('true');
        expect(wrapper.get('[data-cart-badge]').text()).toBe('0,30 kg');
    });

    it('renderiza imagen de referencia cuando recibe imageUrl', () => {
        const wrapper = mount(ProductTile, {
            props: {
                name: 'Filete de pollo',
                priceUsd: '5.20',
                imageUrl: '/storage/products/filete-pollo.jpg',
                inCartQuantity: 1.5,
            },
        });

        const img = wrapper.find('img');
        expect(img.exists()).toBe(true);
        expect(img.attributes('src')).toBe('/storage/products/filete-pollo.jpg');
        expect(img.attributes('alt')).toBe('Filete de pollo');
        expect(wrapper.get('[data-cart-badge]').text()).toBe('1,50 kg');
    });

    it('formatea unidades enteras para productos por pieza y marca sin stock', () => {
        const wrapper = mount(ProductTile, {
            props: {
                name: 'Paquete de queso',
                priceUsd: '4.25',
                unit: 'piece',
                stock: '0',
                isExempt: false,
                taxRate: 16,
                inCartQuantity: 2,
            },
        });

        expect(wrapper.text()).toContain('/und');
        expect(wrapper.get('[data-stock-label]').text()).toBe('Sin stock');
        expect(wrapper.get('[data-stock-label]').classes()).toContain('text-warning');
        expect(wrapper.get('[data-cart-badge]').text()).toBe('2 und');
    });
});

describe('PaymentMethodTile [BR-19 / BR-20]', () => {
    it('muestra ícono, nombre, moneda y badges de referencia e IGTF con alto >= 76px', async () => {
        const wrapper = mount(PaymentMethodTile, {
            props: {
                name: 'Zelle',
                currency: 'USD',
                icon: 'bolt',
                requiresReference: true,
                appliesIgtf: true,
            },
        });

        expect(wrapper.classes()).toContain('min-h-[76px]');
        expect(wrapper.findComponent(AppIcon).props('name')).toBe('bolt');
        expect(wrapper.text()).toContain('Zelle');
        expect(wrapper.get('[data-currency-badge]').text()).toBe('USD');
        expect(wrapper.get('[data-ref-badge]').text()).toBe('Ref.');
        expect(wrapper.get('[data-igtf-badge]').text()).toBe('IGTF');

        await wrapper.trigger('click');
        expect(wrapper.emitted('select')).toHaveLength(1);
    });

    it('aplica anillo brand y fondo brand-soft/40 cuando está activo y omite IGTF si no aplica', () => {
        const wrapper = mount(PaymentMethodTile, {
            props: {
                name: 'Efectivo Bs',
                currency: 'VES',
                icon: 'banknotes',
                active: true,
                requiresReference: false,
                appliesIgtf: false,
            },
        });

        expect(wrapper.attributes('aria-pressed')).toBe('true');
        expect(wrapper.classes()).toEqual(expect.arrayContaining(['ring-2', 'ring-brand', 'text-brand', 'bg-brand-soft/40']));
        expect(wrapper.find('[data-ref-badge]').exists()).toBe(false);
        expect(wrapper.find('[data-igtf-badge]').exists()).toBe(false);
    });
});

describe('BottomNav', () => {
    const items: BottomNavItem[] = [
        { key: 'catalog', label: 'Catálogo', icon: 'home' },
        { key: 'ticket', label: 'Ticket', icon: 'receipt', badge: 3 },
        { key: 'sell', label: 'Vender', icon: 'shopping-cart', elevated: true },
        { key: 'cash', label: 'Caja', icon: 'wallet' },
        { key: 'office', label: 'Oficina', icon: 'bar-chart', href: '/admin' },
    ];

    it('renderiza 5 destinos con botón central elevado 60px en accent y emite select', async () => {
        const wrapper = mount(BottomNav, { props: { items, activeKey: 'catalog' } });

        expect(wrapper.findAll('[data-nav-key]')).toHaveLength(5);
        expect(wrapper.get('[data-nav-key="catalog"]').attributes('aria-current')).toBe('page');
        expect(wrapper.get('[data-nav-key="catalog"]').classes()).toContain('text-brand');

        const elevatedPill = wrapper.get('[data-elevated-pill]');
        expect(elevatedPill.classes()).toEqual(
            expect.arrayContaining(['h-[60px]', 'w-[60px]', 'bg-accent', 'text-on-accent', 'rounded-[20px]']),
        );

        expect(wrapper.get('[data-nav-badge]').text()).toBe('3');
        expect(wrapper.get('[data-nav-key="office"]').element.tagName).toBe('A');

        await wrapper.get('[data-nav-key="cash"]').trigger('click');
        expect(wrapper.emitted('select')).toEqual([['cash']]);
    });
});

describe('SyncStatus [BR-26]', () => {
    it('muestra banner warning-soft sin conexión con conteo y aria-live polite', () => {
        const wrapper = mount(SyncStatus, {
            props: { variant: 'banner', status: 'offline', pendingCount: 3 },
        });

        expect(wrapper.attributes('aria-live')).toBe('polite');
        const content = wrapper.get('[data-sync-banner-content]');
        expect(content.classes()).toEqual(expect.arrayContaining(['fixed', 'inset-x-0', 'top-0', 'z-40', 'bg-warning-soft', 'text-warning']));
        expect(content.text()).toBe('Sin conexión · 3 ventas en cola');
    });

    it('usa singular para 1 venta en offline y syncing', () => {
        const offline = mount(SyncStatus, { props: { variant: 'banner', status: 'offline', pendingCount: 1 } });
        expect(offline.get('[data-sync-banner-content]').text()).toBe('Sin conexión · 1 venta en cola');

        const syncing = mount(SyncStatus, { props: { variant: 'banner', status: 'syncing', pendingCount: 2 } });
        expect(syncing.get('[data-sync-banner-content]').classes()).toEqual(expect.arrayContaining(['bg-info-soft', 'text-info']));
        expect(syncing.get('[data-sync-banner-content]').text()).toBe('Sincronizando 2 ventas…');
    });

    it('muestra «Todo sincronizado» en success-soft y desaparece tras 3 segundos', async () => {
        vi.useFakeTimers();

        const wrapper = mount(SyncStatus, {
            props: { variant: 'banner', status: 'synced', pendingCount: 0 },
        });

        const content = wrapper.get('[data-sync-banner-content]');
        expect(content.classes()).toEqual(expect.arrayContaining(['bg-success-soft', 'text-success']));
        expect(content.text()).toBe('Todo sincronizado');

        vi.advanceTimersByTime(3000);
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-sync-banner-content]').exists()).toBe(false);
        expect(wrapper.attributes('aria-live')).toBe('polite');
    });

    it('renderiza variante chip con punto success en línea y warning sin conexión', () => {
        const online = mount(SyncStatus, { props: { variant: 'chip', status: 'online', pendingCount: 0, onDark: true } });
        expect(online.attributes('aria-live')).toBe('polite');
        expect(online.get('[data-sync-dot]').classes()).toContain('bg-success');
        expect(online.text()).toBe('En línea');

        const offline = mount(SyncStatus, { props: { variant: 'chip', status: 'offline', pendingCount: 2 } });
        expect(offline.get('[data-sync-dot]').classes()).toContain('bg-warning');
        expect(offline.text()).toBe('Sin conexión · 2');
    });
});

describe('AppIcon (extensiones POS)', () => {
    it('renderiza todos los íconos nuevos en SVG inline con trazo 2px', () => {
        const posIcons: IconName[] = [
            'search',
            'scan-barcode',
            'shopping-cart',
            'x',
            'plus',
            'backspace',
            'receipt',
            'user',
            'wifi',
            'wifi-off',
            'refresh-cw',
            'banknotes',
            'currency-dollar',
            'smartphone',
            'credit-card',
            'building-library',
            'bolt',
            'wallet',
        ];

        for (const name of posIcons) {
            const wrapper = mount(AppIcon, { props: { name } });
            const svg = wrapper.get('svg');
            expect(svg.attributes('stroke-width')).toBe('2');
            expect(svg.attributes('aria-hidden')).toBe('true');
            expect(svg.findAll('path').length).toBeGreaterThan(0);
        }
    });
});
