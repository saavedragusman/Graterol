export function urlBase64ToUint8Array(base64String: string): Uint8Array {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);

    for (let i = 0; i < rawData.length; i++) {
        outputArray[i] = rawData.charCodeAt(i);
    }

    return outputArray;
}

export function isWebPushSupported(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.isSecureContext &&
        'serviceWorker' in navigator &&
        'PushManager' in window &&
        'Notification' in window
    );
}

function csrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    const meta = document.querySelector('meta[name="csrf-token"]');

    return meta?.getAttribute('content') ?? '';
}

export async function getCurrentPushSubscription(): Promise<PushSubscription | null> {
    if (!isWebPushSupported()) {
        return null;
    }

    const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
    await navigator.serviceWorker.ready;

    return registration.pushManager.getSubscription();
}

export async function subscribeToWebPush(vapidPublicKey: string): Promise<'subscribed' | 'denied' | 'unsupported'> {
    if (!isWebPushSupported() || !vapidPublicKey) {
        return 'unsupported';
    }

    const permission = await Notification.requestPermission();

    if (permission !== 'granted') {
        return 'denied';
    }

    const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
    await navigator.serviceWorker.ready;

    const existing = await registration.pushManager.getSubscription();
    const keyBytes = urlBase64ToUint8Array(vapidPublicKey);
    const subscription =
        existing ??
        (await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: keyBytes.buffer as ArrayBuffer,
        }));

    const json = subscription.toJSON();
    const contentEncoding =
        Array.isArray(PushManager.supportedContentEncodings) && PushManager.supportedContentEncodings.includes('aes128gcm')
            ? 'aes128gcm'
            : 'aesgcm';

    const response = await fetch('/push/subscriptions', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({
            endpoint: subscription.endpoint,
            keys: {
                p256dh: json.keys?.p256dh ?? '',
                auth: json.keys?.auth ?? '',
            },
            contentEncoding,
        }),
    });

    if (!response.ok) {
        throw new Error('No se pudo guardar la suscripción push.');
    }

    return 'subscribed';
}

export async function unsubscribeFromWebPush(): Promise<void> {
    const subscription = await getCurrentPushSubscription();

    if (!subscription) {
        return;
    }

    const endpoint = subscription.endpoint;
    await subscription.unsubscribe();

    await fetch('/push/subscriptions', {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({ endpoint }),
    });
}
