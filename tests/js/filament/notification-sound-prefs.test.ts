import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// S2 (B6): la Oficina no puede importar módulos desde Alpine, así que el entry de Vite
// `resources/js/filament/notification-sound-prefs.ts` deja un puente mínimo en window.
// El dueño de la clave y de la sincronización sigue siendo `resources/js/lib/bellSound.ts`.
declare global {
    interface Window {
        erpNotificationSoundPrefs?: {
            muted: () => boolean;
            set: (muted: boolean) => void;
            subscribe: (listener: (muted: boolean) => void) => () => void;
        };
    }
}

const STORAGE_KEY = 'erp_notif_sound_muted';

async function installBridge(): Promise<NonNullable<Window['erpNotificationSoundPrefs']>> {
    await import('@/filament/notification-sound-prefs');

    const prefs = window.erpNotificationSoundPrefs;
    expect(prefs).toBeDefined();

    return prefs as NonNullable<Window['erpNotificationSoundPrefs']>;
}

describe('puente de la preferencia de sonido para la Oficina', () => {
    beforeEach(() => {
        vi.resetModules();
        window.localStorage.clear();
        delete window.erpNotificationSoundPrefs;
    });

    afterEach(() => {
        window.localStorage.clear();
        delete window.erpNotificationSoundPrefs;
    });

    it('deja la preferencia en window.erpNotificationSoundPrefs al cargarse', async () => {
        const prefs = await installBridge();

        expect(prefs.muted()).toBe(false);

        prefs.set(true);
        expect(window.localStorage.getItem(STORAGE_KEY)).toBe('1');
        expect(prefs.muted()).toBe(true);

        prefs.set(false);
        expect(window.localStorage.getItem(STORAGE_KEY)).toBe('0');
        expect(prefs.muted()).toBe(false);
    });

    it('avisa al consumidor cuando otra pestaña cambia la preferencia', async () => {
        const prefs = await installBridge();
        const received: boolean[] = [];
        const unsubscribe = prefs.subscribe((muted) => received.push(muted));

        window.dispatchEvent(new StorageEvent('storage', { key: STORAGE_KEY, newValue: '1' }));

        expect(received).toEqual([true]);
        unsubscribe();
    });

    it('avisa cuando el puente queda disponible para Alpine', async () => {
        // Alpine puede inicializar antes o después del script diferido: el evento evita
        // depender del orden de arranque entre el módulo y los componentes x-data.
        const events: string[] = [];
        const listener = () => events.push('ready');
        window.addEventListener('erp-notification-sound-prefs-ready', listener);

        await installBridge();

        expect(events).toEqual(['ready']);
        window.removeEventListener('erp-notification-sound-prefs-ready', listener);
    });

    it('no vuelve a registrar el puente si el script se carga dos veces', async () => {
        await installBridge();
        const first = window.erpNotificationSoundPrefs;

        await import('@/filament/notification-sound-prefs');

        expect(window.erpNotificationSoundPrefs).toBe(first);
    });
});
