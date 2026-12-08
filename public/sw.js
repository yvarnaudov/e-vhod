/* Service worker of the app: makes it installable, shows push messages and opens the right page when one is tapped.
 * It deliberately caches NO pages or data: everything behind the login is private and must always come fresh from the server.
 * Only the offline page and the icons are kept, so a missing connection shows a clear message instead of the browser's error. */
const CACHE = 'shell-v9'; // bump when the cached icons change, so installed apps drop the old ones
const SHELL = ['/offline.html', '/icons/icon-192.png', '/icons/badge-96.png'];

self.addEventListener('install', (event) => {
    // cache: 'reload' skips the browser's own HTTP cache, which may still hold an older icon of the same name.
    event.waitUntil(
        caches
            .open(CACHE)
            .then((cache) => Promise.all(SHELL.map((url) => fetch(new Request(url, { cache: 'reload' })).then((res) => cache.put(url, res)))))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()),
    );
});

// A page that cannot be reached shows the offline page; the kept icons come from the cache (so the offline page can draw them);
// everything else goes to the network untouched.
self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate') {
        if (SHELL.includes(new URL(event.request.url).pathname)) event.respondWith(caches.match(event.request).then((hit) => hit || fetch(event.request)));
        return;
    }

    event.respondWith(fetch(event.request).catch(() => caches.match('/offline.html')));
});

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        self.registration.showNotification(data.title || 'еВход', {
            body: data.body || '',
            icon: '/icons/icon-192.png',
            badge: '/icons/badge-96.png',
            tag: data.tag || undefined, // a new message of the same kind replaces the one still on the screen
            renotify: !!data.tag,
            data: { url: data.url || '/' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url || '/', self.location.origin).href;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            const open = windows.find((w) => new URL(w.url).origin === self.location.origin);

            return open ? open.focus().then((w) => ('navigate' in w ? w.navigate(target) : w)) : self.clients.openWindow(target);
        }),
    );
});
