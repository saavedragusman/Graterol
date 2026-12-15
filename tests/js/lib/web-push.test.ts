import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PushNotificationsButton from '@/components/PushNotificationsButton.vue';
import { urlBase64ToUint8Array } from '@/lib/webPush';

let mockPermissions: string[] = [];
let mockVapidKey: string | null = 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: {
            auth: { user: { permissions: mockPermissions } },
            webPush: { vapidPublicKey: mockVapidKey },
        },
    }),
}));

describe('webPush helpers y PushNotificationsButton', () => {
    const originalIsSecureContext = window.isSecureContext;

    beforeEach(() => {
        mockPermissions = ['purchasing.receive'];
        mockVapidKey = 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8';
    });

    afterEach(() => {
        Object.defineProperty(window, 'isSecureContext', {
            value: originalIsSecureContext,
            configurable: true,
        });
    });

    it('convierte una clave VAPID base64url a Uint8Array de 65 bytes', () => {
        // 87 caracteres base64url = 65 bytes (clave pública P-256 sin comprimir).
        const bytes = urlBase64ToUint8Array('BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8A');

        expect(bytes).toBeInstanceOf(Uint8Array);
        expect(bytes.length).toBe(65);
    });

    it('oculta el botón si el usuario no tiene permiso purchasing.receive', () => {
        mockPermissions = ['sales.create'];

        const wrapper = mount(PushNotificationsButton);

        expect(wrapper.find('[data-testid="push-toggle-button"]').exists()).toBe(false);
    });

    it('muestra "Requiere HTTPS" cuando no está en contexto seguro', async () => {
        Object.defineProperty(window, 'isSecureContext', {
            value: false,
            configurable: true,
        });

        const wrapper = mount(PushNotificationsButton);
        await wrapper.vm.$nextTick();

        const btn = wrapper.get('[data-testid="push-toggle-button"]');
        expect(btn.text()).toBe('Requiere HTTPS');
        expect(btn.attributes('disabled')).toBeDefined();
    });

    it('muestra "Activar avisos" en contexto seguro cuando aún no está suscrito', async () => {
        Object.defineProperty(window, 'isSecureContext', {
            value: true,
            configurable: true,
        });

        const wrapper = mount(PushNotificationsButton);
        await wrapper.vm.$nextTick();

        expect(wrapper.get('[data-testid="push-toggle-button"]').text()).toBe('Activar avisos');
    });
});
