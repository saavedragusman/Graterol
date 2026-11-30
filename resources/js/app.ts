import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';

createInertiaApp({
    resolve: (name) => {
        const pages = import.meta.glob<{ default: object }>('./pages/**/*.vue');

        return pages[`./pages/${name}.vue`]().then((module) => module.default);
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
});

if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker
            .register('/sw.js', { scope: '/' })
            .then(async () => {
                if (!window.location.pathname.startsWith('/pos')) {
                    return;
                }
                const reg = await navigator.serviceWorker.ready;
                const assetUrls = Array.from(
                    document.querySelectorAll<HTMLScriptElement | HTMLLinkElement>(
                        'script[src*="/build/"], link[rel="stylesheet"][href*="/build/"]',
                    ),
                )
                    .map((el) => ('src' in el ? el.src : el.href))
                    .filter((u): u is string => Boolean(u));

                reg.active?.postMessage({
                    type: 'WARM_POS_CACHE',
                    urls: ['/pos', ...assetUrls],
                });
            })
            .catch(() => {
                // El registro puede omitirse en entornos sin HTTPS fuera de localhost.
            });
    });
}
