/* بوابة المجد التعليمية — minimal, safe service worker.
 *
 * Purpose: satisfy PWA installability only. Deliberately conservative:
 * - Navigations are network-first and are never served from cache, so
 *   authenticated pages, Inertia payloads and fresh deploys always win.
 * - API / auth / upload / non-GET requests are never intercepted.
 * - Only a tiny allowlist of static brand assets is cached (stale-while-
 *   revalidate) so the installed app shell icon works offline.
 */
const CACHE_NAME = 'almagd-static-v1';
const STATIC_ASSETS = [
    '/manifest.webmanifest',
    '/images/logo-icon-192.png',
    '/images/logo-icon.png',
    '/favicon.ico',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(STATIC_ASSETS))
            .then(() => self.skipWaiting())
            .catch(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    // Never touch mutations, uploads, API calls or cross-origin traffic.
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Navigations (HTML / Inertia page loads): network only, no caching.
    if (request.mode === 'navigate' || request.destination === 'document') return;

    // Only the allowlisted static assets get stale-while-revalidate.
    if (!STATIC_ASSETS.includes(url.pathname)) return;

    event.respondWith(
        caches.open(CACHE_NAME).then(async (cache) => {
            const cached = await cache.match(request);
            const network = fetch(request)
                .then((response) => {
                    if (response && response.ok) {
                        cache.put(request, response.clone());
                    }
                    return response;
                })
                .catch(() => cached);
            return cached || network;
        }),
    );
});
