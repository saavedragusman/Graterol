/* BR-26 (DEC-11 A): Service Worker nativo sin dependencias externas para el POS PWA. */
const CACHE_NAME = 'erp-pos-shell-v4';
const PRECACHE_URLS = [
    '/manifest.webmanifest',
    '/pwa-icon/192.png',
    '/pwa-icon/512.png',
    '/pwa-icon/512-maskable.png',
    '/fonts/baloo-2-latin-700.woff2',
    '/fonts/baloo-2-latin-800.woff2',
    '/fonts/figtree-latin-400.woff2',
    '/fonts/figtree-latin-600.woff2',
    '/fonts/figtree-latin-700.woff2',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE_NAME)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

// Precalienta el shell del POS y los bundles Vite activos desde la primera visita (BR-26).
self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'WARM_POS_CACHE' && Array.isArray(event.data.urls)) {
        event.waitUntil(
            caches.open(CACHE_NAME).then(async (cache) => {
                for (const url of event.data.urls) {
                    try {
                        const res = await fetch(url, { credentials: 'same-origin' });
                        if (res.ok && !res.redirected) {
                            await cache.put(url, res);
                        }
                    } catch {
                        // Sin conexión durante el precalentamiento; se reintenta al reconectar.
                    }
                }
            }),
        );
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    // Oficina Filament requiere conexión (docs/design.md §2.5 y §4).
    if (url.pathname.startsWith('/admin')) {
        event.respondWith(
            fetch(request).catch(
                () =>
                    new Response(
                        '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Necesita conexión</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#F7F3EE;color:#1F1A17;font-family:system-ui,sans-serif;padding:24px}main{max-width:420px;background:#fff;border:1px solid #E6DFD7;border-radius:20px;padding:24px;text-align:center}h1{margin:0 0 8px;font-size:20px}p{margin:0 0 16px;color:#6B625C;font-size:15px}a{display:inline-block;padding:12px 18px;border-radius:14px;background:#F6B01A;color:#2B1D00;font-weight:700;text-decoration:none}</style></head><body><main><h1>Necesita conexión</h1><p>La oficina requiere conexión al servidor para mostrar datos actualizados. El POS sigue disponible sin conexión.</p><a href="/pos">Ir al POS</a></main></body></html>',
                        { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
                    ),
            ),
        );
        return;
    }

    // Manifest e íconos PWA dinámicos (C6): network-first para reflejar cambios de logo/marca sin perder soporte offline.
    if (url.pathname === '/manifest.webmanifest' || url.pathname.startsWith('/pwa-icon/')) {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    if (response.ok) {
                        const clone = response.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put(request, clone));
                    }
                    return response;
                })
                .catch(() => caches.match(request)),
        );
        return;
    }

    // Assets compilados de Vite, fuentes, íconos e imágenes de productos: cache-first para uso offline (BR-26).
    if (
        url.pathname.startsWith('/build/') ||
        url.pathname.startsWith('/fonts/') ||
        url.pathname.startsWith('/icons/') ||
        url.pathname.startsWith('/storage/products/') ||
        url.pathname.startsWith('/storage/branding/')
    ) {
        event.respondWith(
            caches.match(request).then((cached) => {
                if (cached) {
                    return cached;
                }
                return fetch(request).then((response) => {
                    if (response.ok) {
                        const clone = response.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put(request, clone));
                    }
                    return response;
                });
            }),
        );
        return;
    }

    // Shell del POS (`/pos`): network-first con respaldo cacheado para abrir y vender sin internet.
    if (url.pathname === '/pos' || url.pathname.startsWith('/pos/')) {
        if (url.pathname === '/pos/bootstrap' || url.pathname.includes('/summary')) {
            return;
        }
        event.respondWith(
            fetch(request)
                .then((response) => {
                    const finalPath = new URL(response.url || request.url).pathname;
                    if (response.ok && !response.redirected && request.mode === 'navigate' && finalPath === '/pos') {
                        const clone = response.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put('/pos', clone));
                    }
                    return response;
                })
                .catch(async () => {
                    const cached = await caches.match('/pos');
                    if (cached) {
                        return cached;
                    }
                    return new Response('Sin conexión y sin copia local del POS. Abre /pos con internet una vez primero.', {
                        status: 503,
                        headers: { 'Content-Type': 'text/plain; charset=utf-8' },
                    });
                }),
        );
    }
});

// Avisos Web Push nativos (recepciones pendientes y alertas operativas).
self.addEventListener('push', (event) => {
    let data = {};

    if (event.data) {
        try {
            data = event.data.json();
        } catch {
            data = { body: event.data.text() };
        }
    }

    const title = data.title || 'ERP Graterol';
    const options = {
        body: data.body || '',
        icon: data.icon || '/pwa-icon/192.png',
        badge: '/pwa-icon/192.png',
        tag: data.tag || 'erp-notification',
        data: {
            url: data.url || '/purchasing/receipts',
        },
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const rawUrl = event.notification.data && event.notification.data.url ? event.notification.data.url : '/purchasing/receipts';
    const targetUrl = new URL(rawUrl, self.location.origin).href;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            for (const client of clients) {
                if (new URL(client.url).origin === self.location.origin) {
                    if ('navigate' in client) {
                        client.navigate(targetUrl);
                    }
                    return client.focus();
                }
            }

            return self.clients.openWindow(targetUrl);
        }),
    );
});
