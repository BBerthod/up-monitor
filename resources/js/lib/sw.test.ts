// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, test } from 'node:test'

type Handler = (event: any) => void
type FakeResponse = { ok: boolean; status: number; body: string; clone: () => FakeResponse }

const ORIGIN = 'https://up.test'
const source = readFileSync('public/sw.js', 'utf8')

const response = (body: string, status = 200): FakeResponse => {
    const r: FakeResponse = { ok: status >= 200 && status < 300, status, body, clone: () => response(body, status) }
    return r
}

class FakeRequest {
    url: string
    method = 'GET'
    mode: string
    cache?: string
    headers = { get: () => null }
    constructor(input: string, init: { cache?: string; mode?: string } = {}) {
        this.url = new URL(input, ORIGIN).href
        this.cache = init.cache
        this.mode = init.mode ?? 'no-cors'
    }
}

// Runs public/sw.js in a fake service worker scope.
const setup = (existing: Record<string, Record<string, FakeResponse>> = {}) => {
    const handlers: Record<string, Handler> = {}
    const stores = new Map<string, Map<string, FakeResponse>>(
        Object.entries(existing).map(([name, entries]) => [name, new Map(Object.entries(entries))]),
    )
    const fetchCalls: { input: any; init: any }[] = []
    let fetchImpl: (input: any, init: any) => Promise<FakeResponse> = () => Promise.reject(new TypeError('offline'))

    const urlOf = (input: any) => (typeof input === 'string' ? new URL(input, ORIGIN).href : input.url)
    const makeCache = (name: string) => {
        const store = stores.get(name)!
        return {
            put: async (req: any, res: FakeResponse) => { store.set(urlOf(req), res) },
            addAll: async (reqs: any[]) => {
                for (const req of reqs) store.set(urlOf(req), await fetch(req, undefined))
            },
        }
    }
    const caches = {
        open: async (name: string) => {
            if (!stores.has(name)) stores.set(name, new Map())
            return makeCache(name)
        },
        match: async (req: any) => {
            for (const store of stores.values()) {
                const hit = store.get(urlOf(req))
                if (hit) return hit
            }
            return undefined
        },
        keys: async () => [...stores.keys()],
        delete: async (name: string) => stores.delete(name),
    }
    const fetch = (input: any, init: any) => {
        fetchCalls.push({ input, init })
        return fetchImpl(input, init)
    }
    const clients = { claim: async () => {} }
    const self = {
        addEventListener: (type: string, handler: Handler) => { handlers[type] = handler },
        skipWaiting: async () => {},
        clients,
    }

    new Function('self', 'caches', 'fetch', 'location', 'clients', 'Request', source)(
        self, caches, fetch, { origin: ORIGIN }, clients, FakeRequest,
    )

    // Dispatches a fetch event and returns what the service worker answered and waited for.
    const dispatchFetch = async (path: string, mode?: string) => {
        const waited: Promise<unknown>[] = []
        let responded: Promise<FakeResponse> | undefined
        handlers.fetch({
            request: new FakeRequest(path, { mode }),
            respondWith: (p: Promise<FakeResponse>) => { responded = p },
            waitUntil: (p: Promise<unknown>) => { waited.push(p) },
        })
        assert.ok(responded, `${path} should be answered by the service worker`)
        return { answer: await responded, waited }
    }
    const dispatchLifecycle = async (type: 'install' | 'activate') => {
        const waited: Promise<unknown>[] = []
        handlers[type]({ waitUntil: (p: Promise<unknown>) => { waited.push(p) } })
        await Promise.all(waited)
    }

    return {
        stores,
        fetchCalls,
        setFetch: (impl: typeof fetchImpl) => { fetchImpl = impl },
        dispatchFetch,
        dispatchLifecycle,
    }
}

const cacheName = 'up-static-v8'

describe('service worker static assets', () => {
    test('a /build/ file already cached is served from the cache without any network call', async () => {
        const url = `${ORIGIN}/build/assets/app-abc123.js`
        const cached = response('cached build')
        const sw = setup({ [cacheName]: { [url]: cached } })

        const { answer, waited } = await sw.dispatchFetch('/build/assets/app-abc123.js')

        assert.equal(answer, cached)
        assert.equal(waited.length, 0)
        assert.equal(sw.fetchCalls.length, 0)
    })

    test('a fixed-URL file already cached is served at once and revalidated, bypassing the HTTP cache', async () => {
        const url = `${ORIGIN}/icons/icon-192.png`
        const cached = response('old icon')
        const fresh = response('new icon')
        const sw = setup({ [cacheName]: { [url]: cached } })
        sw.setFetch(async () => fresh)

        const { answer, waited } = await sw.dispatchFetch('/icons/icon-192.png')
        await Promise.all(waited)

        assert.equal(answer, cached)
        assert.equal(sw.fetchCalls.length, 1)
        assert.equal(sw.fetchCalls[0].input, url)
        assert.deepEqual(sw.fetchCalls[0].init, { cache: 'no-cache' })
        assert.equal(sw.stores.get(cacheName)!.get(url)!.body, 'new icon')
    })

    test('a fixed-URL file missing from the cache comes from the network, then is cached', async () => {
        const url = `${ORIGIN}/favicon.svg`
        const sw = setup()
        sw.setFetch(async () => response('logo'))

        const { answer, waited } = await sw.dispatchFetch('/favicon.svg')
        await Promise.all(waited)

        assert.equal(answer.body, 'logo')
        assert.equal(sw.stores.get(cacheName)!.get(url)!.body, 'logo')
    })

    test('a fixed-URL file missing from the cache and no network: the network error surfaces', async () => {
        const sw = setup()
        await assert.rejects(sw.dispatchFetch('/favicon.svg'), /offline/)
    })

    test('a failed revalidation serves the cached copy and the waited promise resolves', async () => {
        const url = `${ORIGIN}/icons/icon-192.png`
        const cached = response('old icon')
        const sw = setup({ [cacheName]: { [url]: cached } })
        sw.setFetch(() => Promise.reject(new TypeError('offline')))

        const { answer, waited } = await sw.dispatchFetch('/icons/icon-192.png')

        assert.equal(answer, cached)
        assert.equal(waited.length, 1)
        await assert.doesNotReject(waited[0])
        assert.equal(sw.stores.get(cacheName)!.get(url), cached)
    })

    test('a revalidation answering 500 keeps the old cached copy', async () => {
        const url = `${ORIGIN}/icons/icon-192.png`
        const cached = response('old icon')
        const sw = setup({ [cacheName]: { [url]: cached } })
        sw.setFetch(async () => response('boom', 500))

        const { answer, waited } = await sw.dispatchFetch('/icons/icon-192.png')
        await Promise.all(waited)

        assert.equal(answer, cached)
        assert.equal(sw.stores.get(cacheName)!.get(url), cached)
    })
})

describe('service worker precache refresh on navigation', () => {
    const assetUrls = ['/offline.html', '/fonts/inter-latin-400-normal.woff2', '/fonts/inter-latin-500-normal.woff2']
        .map(p => `${ORIGIN}${p}`)
    const oldCopies = () => Object.fromEntries(assetUrls.map(u => [u, response('old')]))
    const assetCalls = (sw: ReturnType<typeof setup>) => sw.fetchCalls.filter(c => typeof c.input === 'string')

    test('the first navigation comes from the network and re-requests every precached file with no-cache', async () => {
        const sw = setup({ [cacheName]: oldCopies() })
        sw.setFetch(async input => response(typeof input === 'string' ? `new ${input}` : 'page'))

        const { answer, waited } = await sw.dispatchFetch('/monitors', 'navigate')
        await Promise.all(waited)

        assert.equal(answer.body, 'page')
        const calls = assetCalls(sw)
        assert.ok(calls.length >= assetUrls.length)
        assert.ok(calls.every(c => c.init.cache === 'no-cache'))
        assert.ok(assetUrls.every(u => calls.some(c => new URL(c.input, ORIGIN).href === u)))
        for (const u of assetUrls) {
            assert.equal(sw.stores.get(cacheName)!.get(u)!.body, `new ${new URL(u).pathname}`)
        }
    })

    test('the second navigation of the same service worker does not refresh again', async () => {
        const sw = setup({ [cacheName]: oldCopies() })
        sw.setFetch(async () => response('page'))

        await Promise.all((await sw.dispatchFetch('/monitors', 'navigate')).waited)
        const before = sw.fetchCalls.length
        const second = await sw.dispatchFetch('/monitors', 'navigate')
        await Promise.all(second.waited)

        assert.equal(second.waited.length, 0)
        assert.equal(sw.fetchCalls.length, before + 1)
    })

    test('an offline first navigation serves the offline page, keeps the copies, and the next one retries', async () => {
        const sw = setup({ [cacheName]: oldCopies() })
        const offlineCopy = sw.stores.get(cacheName)!.get(`${ORIGIN}/offline.html`)!

        const first = await sw.dispatchFetch('/monitors', 'navigate')
        assert.equal(first.answer, offlineCopy)
        assert.equal(first.waited.length, 1)
        await assert.doesNotReject(first.waited[0])
        for (const u of assetUrls) assert.equal(sw.stores.get(cacheName)!.get(u)!.body, 'old')

        sw.setFetch(async input => response(typeof input === 'string' ? 'new' : 'page'))
        const second = await sw.dispatchFetch('/monitors', 'navigate')
        await Promise.all(second.waited)

        assert.equal(second.waited.length, 1)
        for (const u of assetUrls) assert.equal(sw.stores.get(cacheName)!.get(u)!.body, 'new')
    })

    test('a precached file answering 500 keeps its cached copy, the others are replaced', async () => {
        const sw = setup({ [cacheName]: oldCopies() })
        sw.setFetch(async input =>
            typeof input === 'string' && input === '/fonts/inter-latin-500-normal.woff2' ? response('boom', 500) : response('new'),
        )

        const { waited } = await sw.dispatchFetch('/monitors', 'navigate')
        await Promise.all(waited)

        const store = sw.stores.get(cacheName)!
        assert.equal(store.get(`${ORIGIN}/fonts/inter-latin-500-normal.woff2`)!.body, 'old')
        assert.equal(store.get(`${ORIGIN}/offline.html`)!.body, 'new')
    })
})

describe('service worker lifecycle', () => {
    test('install requests every precached file with cache: reload', async () => {
        const sw = setup()
        sw.setFetch(async () => response('ok'))

        await sw.dispatchLifecycle('install')

        const precached = sw.fetchCalls.map(c => c.input)
        assert.ok(precached.length > 0)
        assert.ok(precached.every(r => r instanceof FakeRequest && r.cache === 'reload'))
        assert.ok(precached.some(r => r.url === `${ORIGIN}/offline.html`))
        assert.equal(sw.stores.get(cacheName)!.size, precached.length)
    })

    test('activate deletes the old up-static-v7 cache and keeps the current one', async () => {
        const sw = setup({ 'up-static-v7': {}, [cacheName]: {} })

        await sw.dispatchLifecycle('activate')

        assert.deepEqual([...sw.stores.keys()], [cacheName])
    })
})
