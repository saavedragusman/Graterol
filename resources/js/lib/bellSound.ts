const STORAGE_KEY = 'erp_notif_sound_muted';

type NotificationSoundListener = (muted: boolean) => void;

/** Suscriptores vivos de la preferencia (los de esta pestaña y los que llegan por `storage`). */
const listeners = new Set<NotificationSoundListener>();

let storageListenerAttached = false;

function parseStoredMute(rawValue: string | null): boolean {
    return rawValue === '1';
}

function notifyListeners(muted: boolean): void {
    // Se copia la lista: un suscriptor puede darse de baja desde su propio callback.
    for (const listener of [...listeners]) {
        try {
            listener(muted);
        } catch {
            // Un consumidor roto no debe dejar sin aviso a los demás.
        }
    }
}

/** Otra pestaña cambió la preferencia: `storage` solo se emite fuera del documento que escribió. */
function handleStorageEvent(event: StorageEvent): void {
    if (event.key !== STORAGE_KEY) {
        return;
    }

    notifyListeners(parseStoredMute(event.newValue));
}

export function isNotificationSoundMuted(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    try {
        return parseStoredMute(window.localStorage.getItem(STORAGE_KEY));
    } catch {
        return false;
    }
}

export function setNotificationSoundMuted(muted: boolean): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(STORAGE_KEY, muted ? '1' : '0');
    } catch {
        // Modos privados restrictivos pueden bloquear localStorage.
    }

    // La pestaña que escribe no recibe su propio evento `storage`, así que se avisa aquí.
    notifyListeners(muted);
}

/**
 * Suscribe un consumidor a la preferencia de silencio. Devuelve la baja del suscriptor.
 * No invoca al suscriptor al registrarse: el consumidor lee el estado inicial con
 * `isNotificationSoundMuted()` y desde ahí escucha los cambios, también los de otra pestaña.
 */
export function subscribeNotificationSoundMuted(listener: NotificationSoundListener): () => void {
    if (typeof window === 'undefined') {
        return () => {};
    }

    listeners.add(listener);

    if (! storageListenerAttached) {
        window.addEventListener('storage', handleStorageEvent);
        storageListenerAttached = true;
    }

    return () => {
        listeners.delete(listener);

        if (listeners.size === 0 && storageListenerAttached) {
            window.removeEventListener('storage', handleStorageEvent);
            storageListenerAttached = false;
        }
    };
}

/**
 * Sintetiza un timbre breve y claro con Web Audio API (C1: cero dependencias ni MP3 externos).
 * Devuelve false si está silenciado, no soportado o bloqueado por política de autoplay.
 */
export function playNotificationBell(): boolean {
    if (typeof window === 'undefined' || isNotificationSoundMuted()) {
        return false;
    }

    const win = window as Window & { webkitAudioContext?: typeof AudioContext };
    const AudioCtx = window.AudioContext ?? win.webkitAudioContext;
    if (typeof AudioCtx !== 'function') {
        return false;
    }

    try {
        const ctx = new AudioCtx();
        if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
            void ctx.resume().catch(() => {});
        }

        const now = ctx.currentTime;
        const partials: Array<[number, number]> = [
            [880, 0.14],
            [1318.5, 0.08],
        ];

        for (const [freq, peak] of partials) {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(freq, now);
            gain.gain.setValueAtTime(0.0001, now);
            gain.gain.exponentialRampToValueAtTime(peak, now + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.45);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.46);
        }

        setTimeout(() => {
            if (typeof ctx.close === 'function' && ctx.state !== 'closed') {
                void ctx.close().catch(() => {});
            }
        }, 550);

        return true;
    } catch {
        return false;
    }
}
