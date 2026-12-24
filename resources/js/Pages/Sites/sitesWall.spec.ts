import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { siteScope: { mode: 'all', site: null } } }),
    router: { visit: vi.fn(), delete: vi.fn() },
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
    Head: { template: '<i />' },
}))

const route = (name: string, id?: number) => (id ? `/sites/${id}` : `/${name}`)
;(globalThis as any).route = route

import SitesIndex from '@/Pages/Sites/Index.vue'

const site = (id: number, alias: string, over: Record<string, unknown> = {}) => ({
    id, alias, organization: null, primary_domain: `${alias}.test`, type: 'static',
    has_gsc: false, has_bing: false, has_ga4: false, is_active: true, monitors_count: 2,
    monitors_down: 0, alerts_critical: 0, alerts_warning: 0,
    tracking_status: 'tracked' as const, tracking_reason: null, tracking_changed_at: null, ...over,
})

const sites = [
    site(1, 'alpha'),
    site(2, 'beta', { alerts_warning: 1 }),
    site(3, 'gamma', { monitors_down: 1, alerts_critical: 1 }),
    site(4, 'delta', { tracking_status: 'paused' }),
    site(5, 'a-very-long-site-name-that-needs-room'),
]

let wrapper: VueWrapper
const show = () => (wrapper = mount(SitesIndex, {
    props: { sites: sites as any },
    global: { mocks: { route }, stubs: { SiteScopeBanner: true, PageHeader: true, ConfirmDialog: true } },
}))
const choose = (label: string) => wrapper.findAll('[aria-label="Display"] button').find((b) => b.text() === label)!.trigger('click')
const tiles = () => wrapper.findAll('[data-testid=site-tile]')

describe('sites wall', () => {
    beforeEach(() => localStorage.clear())
    afterEach(() => wrapper.unmount())

    it('starts with the list and remembers the wall', async () => {
        show()
        expect(tiles()).toHaveLength(0)
        expect(wrapper.findAll('[data-testid=site-row]')).toHaveLength(4)

        await choose('Wall')
        expect(tiles()).toHaveLength(4)
        expect(wrapper.findAll('[data-testid=site-row]')).toHaveLength(0)

        wrapper.unmount()
        show()
        expect(tiles()).toHaveLength(4)

        await choose('List')
        wrapper.unmount()
        show()
        expect(tiles()).toHaveLength(0)
    })

    it('puts the site in trouble first and tells every state in words', async () => {
        show()
        await choose('Wall')
        expect(tiles()[0].text()).toContain('gamma')
        expect(tiles()[0].text()).toContain('1 of 2 monitors down, 1 critical')
        expect(wrapper.text()).toContain('1 warning')
        expect(tiles().find((t) => t.text().startsWith('alpha'))!.text()).toContain('no problem')
        expect(tiles()[0].get('a').attributes('href')).toBe('/sites/3')
    })

    it('never cuts a long name: it takes a wider tile', async () => {
        show()
        await choose('Wall')
        const long = tiles().find((t) => t.text().includes('a-very-long-site-name-that-needs-room'))!
        expect(long.classes()).toContain('col-span-2')
    })

    it('widens a tile for a word that cannot fit on one line, not for a common name', async () => {
        wrapper = mount(SitesIndex, {
            props: { sites: [site(1, 'garden-site-b'), site(2, 'webcompare.com'), site(3, 'cafe-et-cie-boutique'), site(4, 'meilleursaspirateurs.fr')] as any },
            global: { mocks: { route }, stubs: { SiteScopeBanner: true, PageHeader: true, ConfirmDialog: true } },
        })
        await choose('Wall')
        const wide = tiles().filter((t) => t.classes().includes('col-span-2')).map((t) => t.text())
        expect(wide).toHaveLength(1)
        expect(wide[0]).toContain('meilleursaspirateurs.fr')
    })

    it('follows the same search and filter as the list', async () => {
        show()
        await choose('Wall')
        await wrapper.get('input[type=search]').setValue('beta')
        expect(tiles()).toHaveLength(1)

        await wrapper.get('input[type=search]').setValue('')
        await wrapper.findAll('button').find((b) => b.text() === 'Paused 1')!.trigger('click')
        expect(tiles()).toHaveLength(1)
        expect(tiles()[0].text()).toContain('Paused')
    })
})
