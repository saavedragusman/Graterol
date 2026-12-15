const STORAGE_KEY = 'erp_notif_sound_muted';

export function isNotificationSoundMuted(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    try {
        return window.localStorage.getItem(STORAGE_KEY) === '1';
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
