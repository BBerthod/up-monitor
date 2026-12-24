import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, nextTick } from 'vue'

const router = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    reload: vi.fn(),
    on: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    router,
    usePage: () => ({ url: '/inbox', props: {} }),
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: () => () => null,
    }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import Inbox from '@/Pages/Inbox.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const makeItem = (id: number, over: Partial<TriageItemData> = {}): TriageItemData => ({
    id,
    severity: 'critical',
    type: 'health_drop',
    label: 'Health drop',
    domain: 'availability',
    title: `Alert ${id}`,
    display_title: `Alert ${id} on Example`,
    site: { id: 4, name: 'Example' },
    detected_at: new Date(Date.now() - 2 * 3_600_000).toISOString(),
    impact_score: 70 + id,
    fix_url: `/insights/${id}/fix`,
    acknowledge_url: `/insights/${id}/acknowledge`,
    vikunja_url: `/insights/${id}/vikunja`,
    board_name: 'Tascinx',
    agent_url: `/insights/${id}/agent`,
    ...over,
})

let wrapper: VueWrapper | null = null

function mockMatchMedia(desktop: boolean) {
    const mql = {
        matches: desktop,
        media: '(min-width: 1024px)',
        onchange: null,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        addListener: vi.fn(),
        removeListener: vi.fn(),
        dispatchEvent: vi.fn(),
    }
    vi.stubGlobal('matchMedia', vi.fn(() => mql))
    return mql
}

function mountInbox(props: Record<string, unknown> = {}, desktop = true) {
    mockMatchMedia(desktop)
    const itemsData = (props.itemsData as TriageItemData[] | undefined) ?? [
        makeItem(1, { display_title: 'Checkout latency spike' }),
        makeItem(2, { severity: 'warning', domain: 'seo_business', display_title: 'Sitemap 404 detected' }),
        makeItem(3, { severity: 'info', domain: 'infrastructure', display_title: 'Disk usage at 80%' }),
    ]
    const w = mount(Inbox, {
        props: {
            items: {
                data: itemsData,
                links: [],
                last_page: 1,
                current_page: 1,
                total: itemsData.length,
            },
            counts: { total: 2, critical: 1 },
            severityCounts: { critical: 1, warning: 1, info: 1 },
            filters: {},
            siteOptions: [{ id: 4, name: 'Example', count: 3 }],
            selected: null,
            suggestions: null,
            ...props,
        },
        attachTo: document.body,
        global: {
            stubs: { Icone: true },
            mocks: {
                route: (name: string, id?: number) => (id !== undefined ? `/${name}/${id}` : `/${name}`),
            },
        },
    })
    wrapper = w
    return w
}

beforeEach(() => {
    router.get.mockReset()
    router.post.mockReset()
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.unstubAllGlobals()
})

describe('Inbox', () => {
    it('renders a listbox with one option per item', () => {
        const w = mountInbox()
        const listbox = w.find('[role="listbox"]')
        expect(listbox.exists()).toBe(true)
        const options = listbox.findAll('[role="option"]')
        expect(options).toHaveLength(3)
        expect(options[0].text()).toContain('Checkout latency spike')
        expect(options[1].text()).toContain('Sitemap 404 detected')
        expect(options[2].text()).toContain('Disk usage at 80%')
    })

    it('counts the open alerts by severity, so critical and warnings match the badge of the bell', () => {
        const w = mountInbox({ severityCounts: { critical: 7, warning: 1, info: 12 } })
        expect(w.text()).toContain('7 critical, 1 warning, 12 info')
    })

    it('moves focus to the next option on ArrowDown', async () => {
        const w = mountInbox()
        await nextTick()
        const options = w.findAll('[role="option"]')
        const first = options[0].element as HTMLButtonElement
        const second = options[1].element as HTMLButtonElement

        first.focus()
        expect(document.activeElement).toBe(first)

        await options[0].trigger('keydown', { key: 'ArrowDown' })
        await nextTick()

        expect(document.activeElement).toBe(second)
    })

    it('calls router.get with alert id and only selected on Enter, and marks the option aria-selected', async () => {
        const w = mountInbox()
        await nextTick()
        const options = w.findAll('[role="option"]')
        const first = options[0].element as HTMLButtonElement
        const second = options[1].element as HTMLButtonElement

        first.focus()
        await options[0].trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        expect(document.activeElement).toBe(second)

        // Native <button> activates via click on Enter/Space; jsdom does not synthesize that click.
        await options[1].trigger('keydown', { key: 'Enter' })
        ;(document.activeElement as HTMLButtonElement).click()
        await nextTick()

        expect(router.get).toHaveBeenCalledTimes(1)
        expect(router.get).toHaveBeenCalledWith(
            '/inbox',
            { alert: 2 },
            expect.objectContaining({
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['selected'],
            }),
        )
        expect(options[1].attributes('aria-selected')).toBe('true')
        expect(options[0].attributes('aria-selected')).toBe('false')
    })

    it('clears the alert query param when selected transitions from an alert to null', async () => {
        window.history.replaceState({}, '', '/inbox?alert=2')
        try {
            const selected = makeItem(2)
            const w = mountInbox({ selected }, true)
            await nextTick()

            await w.setProps({ selected: null })
            await nextTick()

            expect(router.get).toHaveBeenCalledTimes(1)
            expect(router.get).toHaveBeenCalledWith(
                '/inbox',
                {},
                expect.objectContaining({
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                    only: ['selected'],
                }),
            )
        } finally {
            window.history.replaceState({}, '', '/inbox')
        }
    })

    it('shows the selected item title in the detail panel on a large screen', async () => {
        const selected = makeItem(2, {
            severity: 'warning',
            domain: 'seo_business',
            display_title: 'Sitemap 404 detected',
        })
        const w = mountInbox({ selected }, true)
        await nextTick()

        const detailSection = w.findAll('section').find(s => s.text().includes('Alert detail'))
        expect(detailSection).toBeDefined()
        expect(detailSection!.text()).toContain('Sitemap 404 detected')
    })

    it('opens the drawer when selecting an alert on a small screen', async () => {
        const w = mountInbox({}, false)
        await nextTick()

        const dialog = document.body.querySelector('dialog') as HTMLDialogElement
        expect(dialog).not.toBeNull()
        expect(dialog.open).toBe(false)

        const options = w.findAll('[role="option"]')
        await options[1].trigger('click')
        await nextTick()
        await nextTick()

        expect(dialog.open).toBe(true)
        expect(dialog.textContent).toContain('Sitemap 404 detected')
    })
})
