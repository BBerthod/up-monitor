// No need to bump this for a changed file: fixed-URL assets are revalidated in the
// background and /build/ files are named by their hash.
const STATIC_CACHE = 'up-static-v7'
const OFFLINE_URL = '/offline.html'

// Assets to pre-cache on install
const PRECACHE_ASSETS = [
    OFFLINE_URL,
    // What the offline page itself needs: fonts and topographic relief.
    '/relief-topo.svg',
    '/fonts/ibm-plex-sans-latin-400-normal.woff2',
    '/fonts/ibm-plex-sans-latin-500-normal.woff2',
    '/fonts/ibm-plex-sans-latin-600-normal.woff2',
]

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC_CACHE)
            .then(cache => cache.addAll(PRECACHE_ASSETS.map(asset => new Request(asset, { cache: 'reload' }))))
            .then(() => self.skipWaiting())
    )
})

self.addEventListener('activate', (event) => {
    const validCaches = [STATIC_CACHE]
    event.waitUntil(
        caches.keys()
            .then(names => Promise.all(
                names
                    .filter(name => !validCaches.includes(name))
                    .map(name => caches.delete(name))
            ))
            .then(() => self.clients.claim())
    )
})

// Re-requests every pre-cached file, bypassing the HTTP cache, and replaces the cached copy of each OK response
function refreshPrecache() {
    return caches.open(STATIC_CACHE).then(cache =>
        Promise.all(PRECACHE_ASSETS.map(asset =>
            fetch(asset, { cache: 'no-cache' }).then(response => {
                if (response.ok) return cache.put(asset, response)
            })
        ))
    )
}

let precacheRefresh = null

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') return

    const url = new URL(event.request.url)
    if (url.origin !== location.origin) return

    // Static assets — cache-first
    if (/\.(css|js|png|jpg|jpeg|gif|svg|woff2?|ttf|ico)$/i.test(url.pathname) || url.pathname.startsWith('/build/')) {
        // Files at a fixed URL — cached copy served at once, revalidated in the background
        if (!url.pathname.startsWith('/build/')) {
            event.respondWith(
                caches.match(event.request).then(cached => {
                    const revalidation = fetch(event.request.url, { cache: 'no-cache' }).then(response => {
                        if (!response.ok) return response
                        const clone = response.clone()
                        return caches.open(STATIC_CACHE).then(cache => cache.put(event.request, clone)).then(() => response)
                    })
                    if (cached) {
                        event.waitUntil(revalidation.catch(() => {}))
                        return cached
                    }
                    return revalidation
                })
            )
            return
        }

        event.respondWith(
            caches.match(event.request).then(cached =>
                cached || fetch(event.request).then(response => {
                    if (response.ok) {
                        const clone = response.clone()
                        caches.open(STATIC_CACHE).then(cache => cache.put(event.request, clone))
                    }
                    return response
                })
            )
        )
        return
    }

    // Inertia and API requests — network only. Their responses are specific to the
    // signed-in account, and the cache is keyed by URL alone, so on a shared browser
    // one account could be handed another's cached response.
    if (event.request.headers.get('X-Inertia') || url.pathname.startsWith('/api/')) return

    // Navigation requests (HTML) — network only, offline page as the fallback. A page's
    // HTML carries the signed-in account's data and a cache is keyed by URL alone, so
    // it is never stored.
    if (event.request.mode === 'navigate') {
        // No online page requests the pre-cached files, so refresh them once per service worker start
        if (!precacheRefresh) {
            precacheRefresh = refreshPrecache().catch(() => { precacheRefresh = null })
            event.waitUntil(precacheRefresh)
        }
        event.respondWith(
            fetch(event.request).catch(() => caches.match(OFFLINE_URL))
        )
        return
    }
})

// Push notifications
self.addEventListener('push', (event) => {
    let data = { title: 'Up', body: 'New notification', data: {} }
    if (event.data) {
        try { data = { ...data, ...event.data.json() } } catch (e) { data.body = event.data.text() }
    }
    event.waitUntil(
        self.registration.showNotification(data.title, {
            body: data.body,
            icon: '/icons/icon-192.png?v=cd2c7a25',
            tag: 'up-notification',
            data: data.data,
            vibrate: [100, 50, 100],
        })
    )
})

self.addEventListener('notificationclick', (event) => {
    event.notification.close()
    const url = event.notification.data?.url || '/monitors'
    event.waitUntil(
        clients.matchAll({ type: 'window' }).then(wins => {
            for (const win of wins) {
                if (new URL(win.url).origin === location.origin) {
                    win.focus()
                    return win.navigate(url)
                }
            }
            return clients.openWindow(url)
        })
    )
})
