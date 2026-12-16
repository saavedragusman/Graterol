@php
    $canReceive = auth()->check() && \Illuminate\Support\Facades\Gate::allows('receiveAny', \App\Domain\Purchasing\Models\Purchase::class);
    $vapidPublicKey = config('services.webpush.vapid_public_key');
@endphp

@if ($canReceive && filled($vapidPublicKey))
    <div
        x-data="{
            state: 'idle',
            vapidKey: @js((string) $vapidPublicKey),
            csrf: @js(csrf_token()),
            toBytes(base64String) {
                const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
                const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
                const raw = window.atob(base64);
                const bytes = new Uint8Array(raw.length);
                for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
                return bytes;
            },
            supported() {
                return window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
            },
            async init() {
                if (!window.isSecureContext) { this.state = 'insecure'; return; }
                if (!this.supported()) return;
                if (Notification.permission === 'denied') { this.state = 'denied'; return; }
                try {
                    const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
                    await navigator.serviceWorker.ready;
                    const sub = await reg.pushManager.getSubscription();
                    this.state = sub ? 'subscribed' : 'idle';
                } catch { this.state = 'idle'; }
            },
            async toggle() {
                if (['loading', 'denied', 'insecure'].includes(this.state)) return;
                if (this.state === 'subscribed') {
                    this.state = 'loading';
                    try {
                        const reg = await navigator.serviceWorker.ready;
                        const sub = await reg.pushManager.getSubscription();
                        if (sub) {
                            const endpoint = sub.endpoint;
                            await sub.unsubscribe();
                            await fetch('/push/subscriptions', {
                                method: 'DELETE',
                                credentials: 'same-origin',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf },
                                body: JSON.stringify({ endpoint }),
                            });
                        }
                        this.state = 'idle';
                    } catch { this.state = 'subscribed'; }
                    return;
                }
                this.state = 'loading';
                try {
                    const perm = await Notification.requestPermission();
                    if (perm !== 'granted') { this.state = 'denied'; return; }
                    const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
                    await navigator.serviceWorker.ready;
                    const existing = await reg.pushManager.getSubscription();
                    const sub = existing ?? await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: this.toBytes(this.vapidKey),
                    });
                    const json = sub.toJSON();
                    const res = await fetch('/push/subscriptions', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf },
                        body: JSON.stringify({
                            endpoint: sub.endpoint,
                            keys: { p256dh: json.keys?.p256dh ?? '', auth: json.keys?.auth ?? '' },
                            contentEncoding: 'aes128gcm',
                        }),
                    });
                    this.state = res.ok ? 'subscribed' : 'idle';
                } catch { this.state = 'idle'; }
            },
            get label() {
                return ({ loading: 'Activando…', subscribed: 'Avisos activos', denied: 'Avisos bloqueados', insecure: 'Requiere HTTPS', idle: 'Activar avisos' })[this.state];
            }
        }"
        class="me-2 flex items-center"
    >
        {{-- S3: el estado en reposo necesita su propio hover oscuro; sin él, `dark:text-white`
             quedaba sobre el fondo claro de `hover:bg-line-soft`. --}}
        <button
            type="button"
            x-on:click="toggle"
            x-bind:disabled="['loading', 'denied', 'insecure'].includes(state)"
            x-bind:title="state === 'insecure' ? 'Las notificaciones push requieren HTTPS' : ''"
            x-bind:class="state === 'subscribed'
                ? 'bg-accent-soft text-on-accent-soft ring-accent/40 dark:bg-amber-950/60 dark:text-amber-200'
                : 'bg-canvas text-ink ring-line hover:bg-line-soft dark:bg-white/10 dark:text-white dark:ring-white/15 dark:hover:bg-white/20 dark:hover:text-white'"
            class="inline-flex min-h-9 items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold ring-1 transition-colors disabled:cursor-not-allowed disabled:opacity-60"
        >
            <x-filament::icon icon="heroicon-o-bell" class="h-4 w-4" />
            <span x-text="label"></span>
        </button>
    </div>
@endif
