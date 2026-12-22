/**
 * MSU Plug Service Worker — Enables PWA installation while keeping PHP pages & APIs network-live.
 */
const STATIC_CACHE = 'msu-plug-static-v2';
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

    // Keep dynamic PHP pages, API endpoints, and uploads live on the network
    if (url.pathname.endsWith('.php') || url.pathname === '/' || url.pathname.includes('/api/') || url.pathname.includes('/uploads/')) {
        event.respondWith(fetch(req));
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
