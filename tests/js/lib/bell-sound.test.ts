import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
    isNotificationSoundMuted,
    setNotificationSoundMuted,
    subscribeNotificationSoundMuted,
} from '@/lib/bellSound';

// S2 (B6): la preferencia de silencio tiene un solo dueño (resources/js/lib/bellSound.ts) y
// se sincroniza entre pestañas con el evento `storage` de window.
const STORAGE_KEY = 'erp_notif_sound_muted';

function otherWindowChanged(storageKey: string | null, newValue: string | null): StorageEvent {
    return new StorageEvent('storage', { key: storageKey, newValue });
}

describe('preferencia de sonido de notificaciones', () => {
    beforeEach(() => {
        window.localStorage.clear();
    });

    afterEach(() => {
        window.localStorage.clear();
    });

    it('persiste el silencio en la clave compartida erp_notif_sound_muted', () => {
        expect(isNotificationSoundMuted()).toBe(false);

        setNotificationSoundMuted(true);
        expect(window.localStorage.getItem(STORAGE_KEY)).toBe('1');
        expect(isNotificationSoundMuted()).toBe(true);

        setNotificationSoundMuted(false);
        expect(window.localStorage.getItem(STORAGE_KEY)).toBe('0');
        expect(isNotificationSoundMuted()).toBe(false);
    });

    it('avisa a los suscriptores de la misma pestaña cuando cambia la preferencia', () => {
        const received: boolean[] = [];
        const unsubscribe = subscribeNotificationSoundMuted((muted) => received.push(muted));

        setNotificationSoundMuted(true);
        setNotificationSoundMuted(false);

        expect(received).toEqual([true, false]);
        unsubscribe();
    });

    it('sincroniza las pestañas abiertas con el evento storage de window', () => {
        const received: boolean[] = [];
        const unsubscribe = subscribeNotificationSoundMuted((muted) => received.push(muted));

        // Otra pestaña silencia y luego reactiva el timbre.
        window.dispatchEvent(otherWindowChanged(STORAGE_KEY, '1'));
        window.dispatchEvent(otherWindowChanged(STORAGE_KEY, '0'));

        expect(received).toEqual([true, false]);
        expect(isNotificationSoundMuted()).toBe(false);
        unsubscribe();
    });

    it('ignora los cambios de otras claves de localStorage', () => {
        const received: boolean[] = [];
        const unsubscribe = subscribeNotificationSoundMuted((muted) => received.push(muted));

        window.dispatchEvent(otherWindowChanged('erp_other_preference', '1'));

        expect(received).toEqual([]);
        unsubscribe();
    });

    it('avisa a todos los suscriptores y deja de avisar a los que se dan de baja', () => {
        const first: boolean[] = [];
        const second: boolean[] = [];

        const unsubscribeFirst = subscribeNotificationSoundMuted((muted) => first.push(muted));
        const unsubscribeSecond = subscribeNotificationSoundMuted((muted) => second.push(muted));

        window.dispatchEvent(otherWindowChanged(STORAGE_KEY, '1'));
        expect(first).toEqual([true]);
        expect(second).toEqual([true]);

        unsubscribeFirst();
        setNotificationSoundMuted(false);

        expect(first).toEqual([true]);
        expect(second).toEqual([true, false]);

        unsubscribeSecond();
    });
});
