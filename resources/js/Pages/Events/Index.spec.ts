import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'

const { patch, get, reload } = vi.hoisted(() => ({ patch: vi.fn(), get: vi.fn(), reload: vi.fn() }))

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { patch, get, reload },
    usePage: () => ({ url: '/events', props: { auth: { team: { id: 1 } } } }),
}))

import EventsIndex from '@/Pages/Events/Index.vue'

;(globalThis as any).route = (name: string, param?: unknown) => `/${name}${param !== undefined ? `/${param}` : ''}`

const cursorPage = <T>(data: T[]) => ({
    data,
    next_cursor: null,
    prev_cursor: null,
    next_page_url: null,
    prev_page_url: null,
})

const issue = (over: Record<string, unknown> = {}) => ({
    id: 7,
    source_id: 1,
    source_name: 'api',
    type: 'application_log',
    level: 'error',
    title: 'Call to undefined method',
    sample_message: null,
    occurrences: 5060,
    first_seen_at: new Date(Date.now() - 3 * 86_400_000).toISOString(),
    last_seen_at: new Date(Date.now() - 60_000).toISOString(),
    status: 'open',
    resolved_at: null,
    ...over,
})

const mountPage = (issues: unknown[] = [issue()], filters: Record<string, string | null> = {}) =>
    mount(EventsIndex, {
        props: {
            issues: cursorPage(issues),
            events: cursorPage([]),
            sources: [{ id: 1, name: 'api' }],
            alertCount: 0,
            levels: [],
            types: [],
            statuses: [
                { value: 'open', label: 'Open' },
                { value: 'resolved', label: 'Resolved' },
                { value: 'ignored', label: 'Ignored' },
            ],
            filters: { view: 'issues', status: 'open', issue_id: null, ...filters },
        } as any,
        global: { stubs: { Select: true } },
    })

const lastGetParams = () => get.mock.calls.at(-1)?.[1] as Record<string, string>

describe('Events page', () => {
    beforeEach(() => {
        patch.mockReset()
        get.mockReset()
        reload.mockReset()
        localStorage.clear()
    })

    it('shows the issues view by default with a formatted occurrence count', () => {
        const wrapper = mountPage()

        // Grouping separator follows the runtime locale (formatNumber).
        expect(wrapper.text()).toMatch(/5\D060\u00a0×/)
        expect(wrapper.text()).toContain('First seen 3d ago · Last seen 1m ago')
        expect(wrapper.text()).toContain('Call to undefined method')
        expect(wrapper.find('input[type="date"]').exists()).toBe(false)
    })

    it('shows an empty message that matches the status filter', () => {
        expect(mountPage([]).text()).toContain('No open issues')
        expect(mountPage([], { status: 'resolved' }).text()).toContain('No resolved issues')
    })

    it('switches to the raw stream with the view parameter', async () => {
        const wrapper = mountPage()
        await nextTick()

        const raw = wrapper.findAll('[role="radio"]').find(b => b.text() === 'Raw stream')!
        await raw.trigger('click')
        await nextTick()

        expect(lastGetParams().view).toBe('raw')
        expect(wrapper.find('input[type="date"]').exists()).toBe(true)
    })

    it('opens the raw stream of an issue and lets the chip remove the filter', async () => {
        const wrapper = mountPage()
        await nextTick()

        await wrapper.find('li button[aria-label^="View events"]').trigger('click')
        await nextTick()

        expect(lastGetParams()).toMatchObject({ view: 'raw', issue_id: '7' })
        const chip = wrapper.find('button[aria-label="Remove the filter on issue #7"]')
        expect(chip.text()).toContain('Issue #7')

        await chip.trigger('click')
        await nextTick()

        expect(lastGetParams().issue_id).toBeUndefined()
    })

    it('resolves an open issue with router.patch and keeps the scroll position', async () => {
        const wrapper = mountPage()

        const resolve = wrapper.findAll('button').find(b => b.text() === 'Resolve')!
        await resolve.trigger('click')

        expect(patch).toHaveBeenCalledTimes(1)
        expect(patch.mock.calls[0][0]).toBe('/events.issues.update/7')
        expect(patch.mock.calls[0][1]).toEqual({ status: 'resolved' })
        expect(patch.mock.calls[0][2]).toMatchObject({ preserveScroll: true })
    })

    it('offers to reopen an ignored issue instead of resolve and ignore', async () => {
        const wrapper = mountPage([issue({ status: 'ignored' })], { status: 'all' })
        const labels = wrapper.findAll('button').map(b => b.text())

        expect(labels).toContain('Reopen')
        expect(labels).not.toContain('Resolve')
        expect(labels).not.toContain('Ignore')

        await wrapper.findAll('button').find(b => b.text() === 'Reopen')!.trigger('click')
        expect(patch.mock.calls[0][1]).toEqual({ status: 'open' })
    })
})
