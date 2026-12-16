<div
    x-data="{
        muted: false,
        lastUnread: null,
        observer: null,
        audioCtx: null,
        init() {
            try {
                this.muted = window.localStorage.getItem('erp_notif_sound_muted') === '1';
            } catch {
                this.muted = false;
            }

            this.$nextTick(() => {
                this.lastUnread = this.readUnreadCount();
                this.observeTopbar();
            });

            // Un único hook de Livewire por documento: Livewire no expone `unhook`, así que
            // registrarlo dentro de init() acumulaba una clausura por navegación SPA (timbre
            // repetido y scopes muertos retenidos). El hook siempre consulta al componente vivo.
            window.__erpNotifSound = this;
            if (! window.__erpNotifHookRegistered && window.Livewire && typeof window.Livewire.hook === 'function') {
                window.__erpNotifHookRegistered = true;
                window.Livewire.hook('morphed', () => window.__erpNotifSound?.checkUnreadIncrease());
            }
        },
        destroy() {
            if (this.observer) {
                this.observer.disconnect();
                this.observer = null;
            }
            if (window.__erpNotifSound === this) {
                window.__erpNotifSound = null;
            }
        },
        toggleMute() {
            this.muted = !this.muted;
            try {
                window.localStorage.setItem('erp_notif_sound_muted', this.muted ? '1' : '0');
            } catch {
                // Silencioso en modos privados restrictivos.
            }
        },
        readUnreadCount() {
            const btn = document.querySelector('.fi-topbar-database-notifications-btn');
            if (!btn) return null;
            const badge = btn.querySelector('.fi-badge');
            if (!badge) return 0;
            const num = parseInt((badge.textContent || '').replace(/\D+/g, ''), 10);
            return Number.isNaN(num) ? 0 : num;
        },
        observeTopbar() {
            const btn = document.querySelector('.fi-topbar-database-notifications-btn');
            if (!btn || typeof MutationObserver === 'undefined') return;
            this.observer = new MutationObserver(() => this.checkUnreadIncrease());
            this.observer.observe(btn, { childList: true, subtree: true, characterData: true });
        },
        checkUnreadIncrease() {
            const current = this.readUnreadCount();
            if (current === null) return;
            if (this.lastUnread !== null && current > this.lastUnread && !this.muted) {
                this.playBell();
            }
            this.lastUnread = current;
        },
        playBell() {
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return;
                const ctx = this.audioCtx || new Ctx();
                this.audioCtx = ctx;
                if (ctx.state === 'suspended') {
                    ctx.resume().catch(() => {});
                }
                const now = ctx.currentTime;
                [[880, 0.14], [1318.5, 0.08]].forEach(([freq, peak]) => {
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
                });
            } catch {
                // El navegador puede bloquear audio hasta que haya interacción del usuario.
            }
        }
    }"
    class="flex items-center"
>
    {{-- S1: color, hover y anillo de foco solo desde los tokens del tema de la Oficina
         (resources/css/app.css → resources/css/filament/admin/theme.css). El tema no tiene
         variante oscura de los tokens de superficie (docs/design.md §2.5), así que el modo
         oscuro usa blanco con opacidad, como el resto de la barra superior. --}}
    <button
        type="button"
        data-testid="filament-notification-sound-toggle"
        :aria-pressed="muted ? 'true' : 'false'"
        :aria-label="muted ? 'Activar sonido de notificaciones' : 'Silenciar sonido de notificaciones'"
        :title="muted ? 'Sonido silenciado' : 'Sonido activo'"
        x-on:click="toggleMute()"
        class="fi-icon-btn relative flex h-10 w-10 items-center justify-center rounded-full text-ink-muted transition hover:bg-line-soft hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand dark:text-white/70 dark:hover:bg-white/10 dark:hover:text-white dark:focus-visible:ring-white/40"
    >
        <svg x-show="!muted" xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M11 5 6 9H2v6h4l5 4z" />
            <path d="M15.54 8.46a5 5 0 0 1 0 7.07" />
            <path d="M19.07 4.93a10 10 0 0 1 0 14.14" />
        </svg>
        <svg x-show="muted" x-cloak xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M11 5 6 9H2v6h4l5 4z" />
            <path d="m22 9-6 6" />
            <path d="m16 9 6 6" />
        </svg>
    </button>
</div>
