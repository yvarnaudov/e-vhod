// Web push from the browser's side: is it possible on this device, subscribe, unsubscribe. The server side is PushSubscriptionController.

const csrf = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? '');

const call = async (method, name, body) => {
    const response = await fetch(route(name), {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body ? JSON.stringify(body) : undefined,
    });
    if (!response.ok) throw new Error(`${name}: ${response.status}`);

    return response.json();
};

export const pushSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

export const isStandalone = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

// iPhone and iPad only deliver push to an app that was added to the home screen.
export const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export const currentSubscription = async () => (await navigator.serviceWorker.ready).pushManager.getSubscription();

const keyBytes = (base64Url) => {
    const padded = (base64Url + '='.repeat((4 - (base64Url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');

    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
};

/** Asks for permission, subscribes this device and tells the server. Returns the number of the user's devices, or null when permission was refused. */
export async function subscribe(publicKey) {
    if ((await Notification.requestPermission()) !== 'granted') return null;

    const registration = await navigator.serviceWorker.ready;
    const subscription = (await registration.pushManager.getSubscription()) ?? (await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) }));
    const json = subscription.toJSON();

    return (await call('POST', 'push.subscribe', { endpoint: json.endpoint, keys: json.keys, contentEncoding: (PushManager.supportedContentEncodings ?? ['aes128gcm'])[0] })).devices;
}

export async function unsubscribe() {
    const subscription = await currentSubscription();
    if (!subscription) return null;

    const { endpoint } = subscription.toJSON();
    await subscription.unsubscribe();

    return (await call('DELETE', 'push.unsubscribe', { endpoint })).devices;
}

export const sendTest = () => call('POST', 'push.test');
