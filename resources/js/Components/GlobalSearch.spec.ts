import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { ICONES, type NomIcone } from '../../theme/src/charte/icones'

const visit = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
}))

import GlobalSearch from '@/Components/GlobalSearch.vue'

const fetchMock = vi.fn()

const RESULTS = {
    monitors: [
        { id: 1, name: 'Example API', url: 'https://api.example.com', is_active: true, status: 'up' },
        { id: 2, name: 'Example Web', url: 'https://www.example.com', is_active: true, status: 'down' },
    ],
    incidents: [
        { id: 10, monitor_id: 2, monitor_name: 'Example Web', cause: 'timeout', started_at: '2026-01-01T00:00:00Z', resolved_at: null },
    ],
    notification_channels: [
        { id: 20, name: 'Example Slack', type: 'slack', is_active: true },
    ],
    status_pages: [
        { id: 30, name: 'Example Status', slug: 'example-status', is_active: true },
    ],
    sites: [
        { id: 40, name: 'Example Site', domain: 'example.com' },
    ],
    servers: [
        { id: 50, name: 'example-server', is_active: true },
    ],
}

const EMPTY = {
    monitors: [],
    incidents: [],
    notification_channels: [],
    status_pages: [],
    sites: [],
    servers: [],
}

let wrapper: VueWrapper | null = null

const body = () => new DOMWrapper(document.body)
const dialog = () => body().find('dialog')
const isOpen = () => dialog().exists() && dialog().attributes('open') !== undefined
const input = () => body().find('input[type="text"]')
const options = () => body().findAll('[role="option"]')
const groupTitles = () => body().findAll('.rk-combobox-groupe-titre').map(t => t.text())

const respondWith = (data: unknown) => fetchMock.mockResolvedValue({ ok: true, json: async () => data })

const mountSearch = () => {
    wrapper = mount(GlobalSearch, { attachTo: document.body })
    return wrapper
}

const openSearch = async () => {
    document.dispatchEvent(new CustomEvent('open-global-search'))
    await nextTick()
    await nextTick()
}

const type = async (value: string) => {
    await input().setValue(value)
}

// Types a query, lets the 200 ms delay elapse and flushes the request.
const searchFor = async (value: string) => {
    await type(value)
    vi.advanceTimersByTime(200)
    await flushPromises()
}

const press = async (key: string, init: KeyboardEventInit = {}) => {
    document.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init }))
    await nextTick()
    await nextTick()
}

const pressInInput = async (key: string) => {
    await input().trigger('keydown', { key })
}

// The markup of a catalogue icon, as the DOM normalises it.
const iconMarkup = (name: NomIcone) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
    svg.innerHTML = ICONES[name]
    return svg.innerHTML
}

beforeEach(() => {
    // flushPromises relies on setImmediate: leave it real.
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    vi.stubGlobal('fetch', fetchMock)
    vi.stubGlobal('route', (name: string, id: number) => `${name}#${id}`)
    Element.prototype.scrollIntoView = vi.fn()
    localStorage.clear()
    fetchMock.mockReset()
    visit.mockReset()
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

describe('GlobalSearch opening and closing', () => {
    it('is closed until asked to open', () => {
        mountSearch()
        expect(isOpen()).toBe(false)
    })

    it('opens on the open-global-search event, with its English labels', async () => {
        mountSearch()
        await openSearch()

        expect(isOpen()).toBe(true)
        expect(dialog().attributes('aria-label')).toBe('Search')
        expect(input().attributes('placeholder')).toBe('Search monitors, incidents, channels...')
    })

    it('toggles on Ctrl+K and on Cmd+K', async () => {
        mountSearch()

        await press('k', { ctrlKey: true })
        expect(isOpen()).toBe(true)

        await press('k', { ctrlKey: true })
        expect(isOpen()).toBe(false)

        await press('k', { metaKey: true })
        expect(isOpen()).toBe(true)
    })

    it('ignores a plain k key press', async () => {
        mountSearch()
        await press('k')
        expect(isOpen()).toBe(false)
    })

    it('stops listening to the document once unmounted', async () => {
        const w = mountSearch()
        w.unmount()
        wrapper = null

        await openSearch()
        await press('k', { ctrlKey: true })
        expect(body().find('dialog').exists()).toBe(false)
    })
})

describe('GlobalSearch querying', () => {
    it('does not query for fewer than two characters', async () => {
        mountSearch()
        await openSearch()
        await searchFor('e')

        expect(fetchMock).not.toHaveBeenCalled()
    })

    it('waits 200 ms after the last keystroke, then queries the search endpoint', async () => {
        respondWith(EMPTY)
        mountSearch()
        await openSearch()

        await type('ex')
        vi.advanceTimersByTime(199)
        expect(fetchMock).not.toHaveBeenCalled()

        vi.advanceTimersByTime(1)
        expect(fetchMock).toHaveBeenCalledTimes(1)

        const [url, options] = fetchMock.mock.calls[0]
        expect(url).toBe('/search?q=ex')
        expect(options.headers).toEqual({ Accept: 'application/json' })
        expect(options.credentials).toBe('include')
        expect(options.signal).toBeInstanceOf(AbortSignal)
    })

    it('URL-encodes the query', async () => {
        respondWith(EMPTY)
        mountSearch()
        await openSearch()
        await searchFor('a&b c')

        expect(fetchMock.mock.calls[0][0]).toBe('/search?q=a%26b%20c')
    })

    it('aborts the request that became stale', async () => {
        fetchMock.mockReturnValue(new Promise(() => {}))
        mountSearch()
        await openSearch()
        await searchFor('ex')
        await searchFor('exa')

        expect(fetchMock.mock.calls[0][1].signal.aborted).toBe(true)
        expect(fetchMock.mock.calls[1][1].signal.aborted).toBe(false)
    })

    it('shows a searching status while the request is pending', async () => {
        fetchMock.mockReturnValue(new Promise(() => {}))
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(body().find('.rk-palette-statut').text()).toBe('Searching…')
    })
})

describe('GlobalSearch results', () => {
    it('renders one group per kind, in a fixed order', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(groupTitles()).toEqual([
            'Monitors',
            'Incidents',
            'Notification Channels',
            'Status Pages',
            'Sites',
            'Servers',
        ])
        expect(options()).toHaveLength(7)
    })

    it('shows the label and the secondary line of each kind of result', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        const text = options().map(o => o.text())
        expect(text[0]).toContain('Example API')
        expect(text[0]).toContain('https://api.example.com')
        expect(text[2]).toContain('Example Web')
        expect(text[2]).toContain('timeout')
        expect(text[3]).toContain('Example Slack')
        expect(text[3]).toContain('slack')
        expect(text[4]).toContain('Example Status')
        expect(text[4]).toContain('/example-status')
        expect(text[5]).toContain('Example Site')
        expect(text[5]).toContain('example.com')
        expect(text[6]).toContain('example-server')
    })

    const descriptions = () => options().map((o) => {
        const line = o.find('.rk-combobox-option-description')
        return line.exists() ? line.text() : null
    })

    it('leads the description with the state of a probe and of an incident', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        const lines = descriptions()
        expect(lines[0]).toBe('Up · https://api.example.com')
        expect(lines[1]).toBe('Down · https://www.example.com')
        expect(lines[2]).toBe('Ongoing · timeout')
    })

    it('labels a resolved incident as resolved', async () => {
        respondWith({ ...EMPTY, incidents: [{ ...RESULTS.incidents[0], resolved_at: '2026-01-02T00:00:00Z' }] })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(descriptions()[0]).toBe('Resolved · timeout')
    })

    it('mentions the state of a channel, a status page or a server only when inactive', async () => {
        respondWith({
            ...EMPTY,
            notification_channels: [{ ...RESULTS.notification_channels[0], type: 'email', is_active: false }],
            status_pages: [{ ...RESULTS.status_pages[0], slug: 'statut', is_active: false }],
            servers: [{ ...RESULTS.servers[0], is_active: false }, { ...RESULTS.servers[0], id: 51 }],
        })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        const lines = descriptions()
        expect(lines[0]).toBe('Inactive · email')
        expect(lines[1]).toBe('Inactive · /statut')
        expect(lines[2]).toBe('Inactive')
        expect(lines[3]).toBeNull()
    })

    it('shows the plain detail of an active channel, status page or site', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        const lines = descriptions()
        expect(lines[3]).toBe('slack')
        expect(lines[4]).toBe('/example-status')
        expect(lines[5]).toBe('example.com')
    })

    it('gives each kind its catalogue icon', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        const icons = options().map(o => o.find('svg').element.innerHTML)
        expect(icons).toEqual([
            iconMarkup('activite'),
            iconMarkup('activite'),
            iconMarkup('alerte'),
            iconMarkup('cloche'),
            iconMarkup('tableau-de-bord'),
            iconMarkup('globe'),
            iconMarkup('serveur'),
        ])
    })

    it('skips groups with no result and copes with missing sites and servers keys', async () => {
        respondWith({ monitors: RESULTS.monitors })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(groupTitles()).toEqual(['Monitors'])
        expect(options()).toHaveLength(2)
    })

    it('replaces the previous results with the new ones', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')
        expect(options()).toHaveLength(7)

        respondWith({ ...EMPTY, servers: RESULTS.servers })
        await searchFor('exa')
        expect(options()).toHaveLength(1)
    })

    it('says so when nothing matches', async () => {
        respondWith(EMPTY)
        mountSearch()
        await openSearch()
        await searchFor('zz')

        expect(options()).toHaveLength(0)
        expect(body().find('.rk-combobox-vide').text()).toBe('No results')
    })

    it('announces the number of results in English', async () => {
        respondWith({ ...EMPTY, servers: RESULTS.servers })
        mountSearch()
        await openSearch()
        await searchFor('ex')
        expect(body().find('[aria-live="polite"]').text()).toBe('1 result')

        respondWith(RESULTS)
        await searchFor('exa')
        expect(body().find('[aria-live="polite"]').text()).toBe('7 results')
    })
})

describe('GlobalSearch navigation', () => {
    const CASES = [
        [0, 'monitors.show#1'],
        [2, 'monitors.show#2'],
        [3, 'channels.edit#20'],
        [4, 'status-pages.edit#30'],
        [5, 'sites.show#40'],
        [6, 'servers.show#50'],
    ] as const

    it.each(CASES)('clicking result %i visits %s, closes the palette and remembers the query', async (index, target) => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        await options()[index].trigger('click')
        await nextTick()

        expect(visit).toHaveBeenCalledExactlyOnceWith(target)
        expect(isOpen()).toBe(false)
        expect(JSON.parse(localStorage.getItem('recentSearches') ?? '[]')).toEqual(['ex'])
    })

    it('Enter visits the active result, the arrow keys moving it', async () => {
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        await pressInInput('ArrowDown')
        await pressInInput('Enter')

        expect(visit).toHaveBeenCalledExactlyOnceWith('monitors.show#2')
    })

    it('Enter does nothing without results', async () => {
        respondWith(EMPTY)
        mountSearch()
        await openSearch()
        await searchFor('ex')

        await pressInInput('Enter')
        expect(visit).not.toHaveBeenCalled()
        expect(isOpen()).toBe(true)
    })
})

describe('GlobalSearch recent searches', () => {
    const recentOptions = () => options().filter(o => ['alpha', 'beta'].includes(o.text()))

    it('lists stored recent searches while the text is short, with a clock icon', async () => {
        localStorage.setItem('recentSearches', JSON.stringify(['alpha', 'beta']))
        mountSearch()
        await openSearch()

        expect(groupTitles()).toEqual(['Recent searches'])
        expect(recentOptions()).toHaveLength(2)
        expect(options()[0].find('svg').element.innerHTML).toBe(iconMarkup('horloge'))
    })

    it('lists nothing when no recent search is stored', async () => {
        mountSearch()
        await openSearch()
        expect(groupTitles()).toEqual([])
    })

    it('ignores a corrupted stored value', async () => {
        localStorage.setItem('recentSearches', '{not json')
        mountSearch()
        await openSearch()
        expect(groupTitles()).toEqual([])
    })

    it('fills the field without closing, then runs the search', async () => {
        localStorage.setItem('recentSearches', JSON.stringify(['alpha']))
        respondWith(RESULTS)
        mountSearch()
        await openSearch()

        await options()[0].trigger('click')
        await nextTick()
        expect(isOpen()).toBe(true)
        expect((input().element as HTMLInputElement).value).toBe('alpha')

        vi.advanceTimersByTime(200)
        await flushPromises()
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(fetchMock.mock.calls[0][0]).toBe('/search?q=alpha')
        expect(groupTitles()).not.toContain('Recent searches')
        expect(options()).toHaveLength(7)
    })

    it('hides the recent searches from two characters on', async () => {
        localStorage.setItem('recentSearches', JSON.stringify(['alpha']))
        respondWith(EMPTY)
        mountSearch()
        await openSearch()
        await searchFor('zz')

        expect(groupTitles()).toEqual([])
    })

    it('keeps five entries, most recent first, without duplicates', async () => {
        localStorage.setItem('recentSearches', JSON.stringify(['a1', 'b2', 'c3', 'd4', 'e5']))
        respondWith(RESULTS)
        mountSearch()
        await openSearch()
        await searchFor('c3')
        await options()[0].trigger('click')
        await nextTick()

        expect(JSON.parse(localStorage.getItem('recentSearches') ?? '[]')).toEqual(['c3', 'a1', 'b2', 'd4', 'e5'])

        await openSearch()
        await searchFor('zzz')
        await options()[0].trigger('click')
        await nextTick()

        expect(JSON.parse(localStorage.getItem('recentSearches') ?? '[]')).toEqual(['zzz', 'c3', 'a1', 'b2', 'd4'])
    })
})

describe('GlobalSearch failures', () => {
    const status = () => body().find('.rk-palette-statut')

    it('shows the error line when the server answers with an error status', async () => {
        fetchMock.mockResolvedValue({ ok: false, status: 500, json: async () => ({}) })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(status().text()).toBe('Search failed. Try again.')
        expect(options()).toHaveLength(0)
    })

    it('treats an expired session (HTTP 419) like any other error', async () => {
        fetchMock.mockResolvedValue({ ok: false, status: 419, json: async () => ({}) })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(status().text()).toBe('Search failed. Try again.')
    })

    it('shows the same line when the network fails', async () => {
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'))
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(status().text()).toBe('Search failed. Try again.')
    })

    it('shows the same line when the body is not valid JSON', async () => {
        fetchMock.mockResolvedValue({ ok: true, json: async () => { throw new SyntaxError('Unexpected token') } })
        mountSearch()
        await openSearch()
        await searchFor('ex')

        expect(status().text()).toBe('Search failed. Try again.')
    })

    it('recovers on the next successful request', async () => {
        fetchMock.mockResolvedValue({ ok: false, status: 500, json: async () => ({}) })
        mountSearch()
        await openSearch()
        await searchFor('ex')
        expect(status().exists()).toBe(true)

        respondWith(RESULTS)
        await searchFor('exa')
        expect(status().exists()).toBe(false)
        expect(options()).toHaveLength(7)
    })
})
