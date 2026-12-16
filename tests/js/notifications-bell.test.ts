import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import NotificationsBell from '@/components/NotificationsBell.vue';
import * as bellSound from '@/lib/bellSound';

describe('NotificationsBell', () => {
    beforeEach(() => {
        window.localStorage.clear();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('carga buzón inicial, muestra badge 48x48 y aria-label accesible sin sonar en carga inicial', async () => {
        const playSpy = vi.spyOn(bellSound, 'playNotificationBell').mockReturnValue(true);
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                new Response(
                    JSON.stringify({
                        unread_count: 3,
                        items: [
                            {
                                id: 'n-1',
                                title: 'Nueva recepción pendiente',
                                body: 'Avícola Demo · FAC-10',
                                tone: 'info',
                                category: 'pending_receipt',
                                url: '/purchasing/receipts/10',
                                read_at: null,
                                created_at: new Date().toISOString(),
                            },
                        ],
                    }),
                    { status: 200 },
                ),
            ),
        );

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 0 } });
        await flushPromises();

        const bell = wrapper.get('[data-testid="notifications-bell"]');
        expect(bell.classes()).toEqual(expect.arrayContaining(['h-12', 'w-12', 'rounded-full']));
        expect(bell.attributes('aria-label')).toBe('Notificaciones, 3 sin leer');
        expect(wrapper.get('[data-testid="notifications-badge"]').text()).toBe('3');
        expect(playSpy).not.toHaveBeenCalled();

        wrapper.unmount();
    });

    it('reproduce timbre solo cuando aumenta unread_count tras carga inicial y respeta silencio', async () => {
        vi.useFakeTimers();
        const playSpy = vi.spyOn(bellSound, 'playNotificationBell').mockReturnValue(true);

        let count = 1;
        vi.stubGlobal(
            'fetch',
            vi.fn().mockImplementation(async () =>
                new Response(JSON.stringify({ unread_count: count, items: [] }), { status: 200 }),
            ),
        );

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 30_000 } });
        await flushPromises();
        expect(playSpy).not.toHaveBeenCalled();

        // Sube a 2 en el siguiente polling -> suena campanita.
        count = 2;
        await vi.advanceTimersByTimeAsync(30_000);
        await flushPromises();
        expect(playSpy).toHaveBeenCalledTimes(1);

        // Activar silencio persiste en localStorage y evita nuevo timbre.
        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await wrapper.get('[data-testid="notifications-sound-toggle"]').trigger('click');
        expect(window.localStorage.getItem('erp_notif_sound_muted')).toBe('1');

        count = 3;
        await vi.advanceTimersByTimeAsync(30_000);
        await flushPromises();
        expect(playSpy).toHaveBeenCalledTimes(1);

        wrapper.unmount();
    });

    it('omite peticiones cuando online=false y muestra aviso sin conexión dentro del sheet', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: false, pollMs: 0 } });
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-testid="notifications-offline-notice"]').text()).toContain('Sin conexión');
        wrapper.unmount();
    });

    it('marca una notificación como leída con X-CSRF-TOKEN y permite marcar todas como leídas', async () => {
        const meta = document.createElement('meta');
        meta.name = 'csrf-token';
        meta.content = 'test-csrf-token';
        document.head.appendChild(meta);

        const fetchMock = vi.fn().mockImplementation(async (url: string) => {
            if (url === '/notifications') {
                return new Response(
                    JSON.stringify({
                        unread_count: 2,
                        items: [
                            {
                                id: 'uuid-1',
                                title: 'Desvío de merma',
                                body: 'Orden DSP-001',
                                tone: 'warning',
                                category: 'butchery_deviation',
                                url: '/admin/butchery-orders/1',
                                read_at: null,
                                created_at: new Date().toISOString(),
                            },
                        ],
                    }),
                    { status: 200 },
                );
            }
            if (url === '/notifications/uuid-1/read') {
                return new Response(JSON.stringify({ unread_count: 1 }), { status: 200 });
            }
            if (url === '/notifications/read-all') {
                return new Response(JSON.stringify({ unread_count: 0 }), { status: 200 });
            }
            return new Response('{}', { status: 404 });
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 0 } });
        await flushPromises();

        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await flushPromises();

        await wrapper.get('[data-testid="notification-item"]').trigger('click');
        await flushPromises();

        const readCall = fetchMock.mock.calls.find(([url]) => url === '/notifications/uuid-1/read');
        expect(readCall).toBeDefined();
        expect((readCall?.[1] as RequestInit).headers).toMatchObject({ 'X-CSRF-TOKEN': 'test-csrf-token' });
        expect(wrapper.get('[data-testid="notifications-badge"]').text()).toBe('1');

        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await wrapper.get('[data-testid="notifications-mark-all"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="notifications-badge"]').exists()).toBe(false);

        meta.remove();
        wrapper.unmount();
    });

    it('señala la sesión expirada y reintenta con backoff cuando el polling responde 401', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ message: 'Unauthenticated.' }), { status: 401 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 10_000 } });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Señal visible sin abrir la hoja: el timbre no se queda mudo ante un 401.
        const indicator = wrapper.get('[data-testid="notifications-bell-error"]');
        expect(indicator.attributes('title')).toContain('sesión');

        // No reintenta al ritmo normal: el backoff lo aplaza al doble del intervalo.
        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // El buzón queda usable: la hoja explica el fallo en lugar de congelarse en silencio.
        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await flushPromises();
        expect(wrapper.get('[data-testid="notifications-poll-error"]').text()).toContain('sesión');

        wrapper.unmount();
    });

    it('señala el fallo de red, reintenta con backoff y vuelve a mostrar el buzón al recuperarse', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockRejectedValue(new TypeError('Failed to fetch'));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 10_000 } });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        expect(wrapper.get('[data-testid="notifications-bell-error"]').attributes('title')).toContain('conexión');

        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // El servidor vuelve: el siguiente reintento (backoff 4x) recupera el buzón.
        fetchMock.mockImplementation(async () =>
            new Response(JSON.stringify({ unread_count: 2, items: [] }), { status: 200 }),
        );
        await vi.advanceTimersByTimeAsync(40_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(wrapper.get('[data-testid="notifications-badge"]').text()).toBe('2');
        expect(wrapper.find('[data-testid="notifications-bell-error"]').exists()).toBe(false);

        wrapper.unmount();
    });

    it('trata una respuesta JSON inválida como fallo observable y reintenta sin congelar el buzón', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockResolvedValue(new Response('<html>sesión expirada</html>', { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 10_000 } });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        expect(wrapper.get('[data-testid="notifications-bell-error"]').attributes('title')).toContain('inválida');
        expect(wrapper.find('[data-testid="notifications-badge"]').exists()).toBe(false);

        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(10_000);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });

    it('limpia el intervalo de polling al desmontar el componente', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ unread_count: 0, items: [] }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 10_000 } });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        wrapper.unmount();
        await vi.advanceTimersByTimeAsync(30_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});

describe('hoja de notificaciones en escritorio/tablet [S2]', () => {
    beforeEach(() => {
        window.localStorage.clear();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    async function openNotificationsSheet(): Promise<ReturnType<typeof mount>> {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(new Response(JSON.stringify({ unread_count: 0, items: [] }), { status: 200 })),
        );

        const wrapper = mount(NotificationsBell, { props: { online: true, pollMs: 0 } });
        await flushPromises();
        await wrapper.get('[data-testid="notifications-bell"]').trigger('click');
        await flushPromises();

        return wrapper;
    }

    it('acota la hoja en escritorio/tablet y la deja a ancho completo en móvil', async () => {
        const wrapper = await openNotificationsSheet();
        const dialog = wrapper.get('dialog');

        // Móvil: ancho completo. La utilidad `max-w-none` es la que vence al ancho por defecto
        // que el navegador aplica a <dialog>; antes vivía en el CSS sin capa del componente.
        expect(dialog.classes()).toEqual(expect.arrayContaining(['w-full', 'max-w-none']));

        // Escritorio/tablet (≥768 px): panel acotado (32rem) en el centro, nunca ancho completo.
        expect(dialog.classes()).toEqual(expect.arrayContaining(['md:max-w-lg']));

        wrapper.unmount();
    });

    it('no fija el ancho de la hoja con CSS sin capa, que anularía el tope de escritorio', async () => {
        const source = readFileSync(resolve(process.cwd(), 'resources/js/components/BottomSheet.vue'), 'utf8');
        const style = source.slice(source.indexOf('<style'), source.lastIndexOf('</style>'));

        // El CSS de un SFC no entra en `@layer` y por eso gana a cualquier utilidad de Tailwind:
        // un `max-width` ahí dejaría la hoja a ancho completo en escritorio (el fallo de S2).
        expect(style).not.toMatch(/max-width\s*:/);
    });
});
