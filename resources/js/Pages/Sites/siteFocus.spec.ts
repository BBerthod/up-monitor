import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const page = vi.hoisted(() => ({ props: { siteScope: { mode: 'all', site: null } } as Record<string, any> }))
const visit = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    router: { visit, delete: vi.fn() },
    Link: { template: '<a><slot /></a>' },
    Head: { template: '<i />' },
}))

;(globalThis as any).route = (name: string) => `/${name}`

import SitesIndex from '@/Pages/Sites/Index.vue'

const site = (id: number, alias: string) => ({
    id, alias, organization: null, primary_domain: `${alias}.test`, type: 'static',
    has_gsc: false, has_bing: false, has_ga4: false, is_active: true, monitors_count: 0,
    monitors_down: 0, alerts_critical: 0, alerts_warning: 0,
    tracking_status: 'tracked' as const, tracking_reason: null, tracking_changed_at: null,
})

let mounted: { unmount: () => void } | null = null
const mountPage = () => {
    const wrapper = mount(SitesIndex, {
        attachTo: document.body,
        props: { sites: [site(1, 'alpha'), site(2, 'beta')] },
        global: { mocks: { route: (name: string) => `/${name}` }, stubs: { SiteScopeBanner: true, PageHeader: true, ConfirmDialog: true, StateDot: true } },
    })
    mounted = wrapper
    return wrapper
}

const button = (w: ReturnType<typeof mountPage>, label: string) =>
    w.findAll('button').filter((b) => b.text() === label)

// The row actions live in a menu that the design system teleports to the body.
const openMenu = (w: ReturnType<typeof mountPage>, alias: string) => w.get(`button[aria-label="Actions for ${alias}"]`).trigger('click')
const menuEntry = (label: string) =>
    [...document.body.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((e) => e.textContent?.includes(label))!

describe('sites focus action', () => {
    beforeEach(() => {
        visit.mockClear()
        page.props.siteScope = { mode: 'all', site: null }
    })

    afterEach(() => { mounted?.unmount() })

    it('"Focus" visits the sites page with site=<id>', async () => {
        const w = mountPage()
        await openMenu(w, 'beta')
        menuEntry('Focus').click()
        expect(visit).toHaveBeenCalledWith('/sites?site=2', { preserveScroll: true })
    })

    it('shows "Focused" and "Clear focus" (site=all) on the scoped site only', async () => {
        page.props.siteScope = { mode: 'site', site: { id: 1, name: 'alpha', domain: 'alpha.test' } }
        const w = mountPage()
        expect(w.text().match(/Focused/g)).toHaveLength(1)
        await openMenu(w, 'alpha')
        menuEntry('Clear focus').click()
        expect(visit).toHaveBeenCalledWith('/sites?site=all', { preserveScroll: true })
    })

    it('"Unassigned items" visits site=unassigned, then becomes "Clear focus"', async () => {
        const w = mountPage()
        await button(w, 'Unassigned items')[0].trigger('click')
        expect(visit).toHaveBeenCalledWith('/sites?site=unassigned', { preserveScroll: true })
        page.props.siteScope = { mode: 'unassigned', site: null }
        expect(button(mountPage(), 'Clear focus')).toHaveLength(1)
    })
})
