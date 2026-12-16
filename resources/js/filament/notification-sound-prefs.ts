import {
    isNotificationSoundMuted,
    setNotificationSoundMuted,
    subscribeNotificationSoundMuted,
} from '../lib/bellSound';

/**
 * Puente de la preferencia de silencio para la Oficina (S2, B6).
 *
 * El panel es Filament con Alpine en línea y no puede importar módulos, así que este entry de
 * Vite deja la preferencia en `window` y el Blade la consume desde ahí. El dueño único de la
 * clave `erp_notif_sound_muted`, de la lectura/escritura y de la suscripción (incluido el evento
 * `storage` que sincroniza las pestañas) sigue siendo `resources/js/lib/bellSound.ts`.
 *
 * Importar `bellSound.ts` no tiene efectos secundarios; el único efecto de este archivo es
 * publicar el puente y avisar que está listo. El aviso importa porque este entry se sirve como
 * módulo (diferido) y Alpine puede inicializar el componente x-data antes o después: el Blade
 * se engancha con `attachPrefs()` en su `init()` y, si el puente aún no existe, espera este evento.
 */
export const NOTIFICATION_SOUND_PREFS_READY_EVENT = 'erp-notification-sound-prefs-ready';

export interface NotificationSoundPrefs {
    muted: () => boolean;
    set: (muted: boolean) => void;
    subscribe: (listener: (muted: boolean) => void) => () => void;
}

declare global {
    interface Window {
        erpNotificationSoundPrefs?: NotificationSoundPrefs;
    }
}

export const notificationSoundPrefs: NotificationSoundPrefs = {
    muted: isNotificationSoundMuted,
    set: setNotificationSoundMuted,
    subscribe: subscribeNotificationSoundMuted,
};

if (typeof window !== 'undefined') {
    // El script puede evaluarse más de una vez en la navegación SPA de Livewire: se conserva el
    // puente ya instalado en vez de reemplazarlo.
    if (window.erpNotificationSoundPrefs === undefined) {
        window.erpNotificationSoundPrefs = notificationSoundPrefs;
    }

    window.dispatchEvent(new CustomEvent(NOTIFICATION_SOUND_PREFS_READY_EVENT));
}

export default notificationSoundPrefs;
