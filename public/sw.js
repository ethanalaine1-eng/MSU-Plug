/**
 * MSU Plug Service Worker — Enables PWA installation while keeping PHP pages & sessions live.
 */
const STATIC_CACHE = 'msu-plug-static-v4';
const STATIC_ASSETS = [
    './assets/css/style.css',
    './assets/js/app.js',
    './assets/img/favicon.svg',
    './assets/img/favicon.png',
    './assets/img/icon-192.png',
    './assets/img/icon-512.png',
    './assets/img/placeholder-item.png'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then((cache) => cache.addAll(STATIC_ASSETS))
            .catch(() => undefined)
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== STATIC_CACHE).map((k) => caches.delete(k)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // Always hit the network for PHP pages, root navigation, APIs, and uploaded images
    if (req.mode === 'navigate' || url.pathname.endsWith('.php') || url.pathname === '/' || url.pathname.includes('/api/') || url.pathname.includes('/uploads/')) {
        event.respondWith(
            fetch(req).catch(() => new Response('You appear to be offline. Reconnect to continue using MSU Plug.', {
                status: 503,
                headers: { 'Content-Type': 'text/plain; charset=utf-8' }
            }))
        );
        return;
    }

    event.respondWith(
        fetch(req)
            .then((res) => {
                if (res && res.ok && STATIC_ASSETS.some((a) => url.pathname.endsWith(a.replace('./', '/')))) {
                    const copy = res.clone();
                    caches.open(STATIC_CACHE).then((cache) => cache.put(req, copy));
                }
                return res;
            })
            .catch(() => caches.match(req))
    );
});
