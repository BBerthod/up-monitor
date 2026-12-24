import { describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: { triage: { counts: { total: 7, critical: 0 }, pages: { incidents: 2 } } } }) }))
vi.mock('@/Composables/useAuth', () => ({ useAuth: () => ({ isAdmin: { value: true } }) }))
// Ziggy returns absolute addresses: a menu link built with route() would never match the page URL.
;(globalThis as any).route = (name: string) => `https://up.example.com/${name}`

import { groupNavEntries, NAV_RUBRIQUES, useNavEntries } from './navEntries'
import { breadcrumbFor, isCurrentNav, navContextFor, OVERVIEW_TABS } from './navMap'

// Every page the menu reached before the 1.0 shell: none may be lost by the regrouping. Week and Trends are
// reached by the tabs of the overview (OVERVIEW_TABS), so the rail no longer lists them.
const PAGES = [
    '/dashboard', '/inbox', '/monitors', '/incidents', '/status-pages', '/events', '/sites', '/action-plan',
    '/monitor-reports', '/striking-distance', '/servers', '/containers', '/heartbeats', '/warming',
    '/deployments', '/channels', '/notification-logs', '/sources', '/settings/alerts', '/settings', '/admin/users',
    '/admin/adsense', '/digest',
]

describe('rail of the 1.0 shell', () => {
    it('lays out the mockup: overview and inbox on top, then Sites, SEO, Infrastructure, Alerts, Account', () => {
        const { entries } = useNavEntries()
        const groups = groupNavEntries(entries.value, NAV_RUBRIQUES)
        expect(groups.map((g) => g.titre)).toEqual([null, 'Sites', 'SEO', 'Infrastructure', 'Alerts', 'Account'])
        expect(groups[0]!.liens.map((e) => e.libelle)).toEqual(['Overview', 'Inbox'])
        expect(groups[5]!.liens.map((e) => e.libelle)).toEqual(['Users', 'AdSense', 'Digest'])
    })

    it('keeps the foot of the rail to the settings, as the mockup does', () => {
        const { footerEntries } = useNavEntries()
        expect(footerEntries.value.map((e) => e.href)).toEqual(['/settings'])
    })

    it('keeps every page reachable from the rail or its foot', () => {
        const { entries, footerEntries } = useNavEntries()
        const hrefs = [...entries.value, ...footerEntries.value].map((e) => e.href)
        for (const page of PAGES) expect(hrefs).toContain(page)
        for (const tab of OVERVIEW_TABS) expect(hrefs).not.toContain(tab)
    })

    it('gives the tab bar the first four mockup sections', () => {
        const { entries } = useNavEntries()
        expect(entries.value.slice(0, 4).map((e) => e.libelle)).toEqual(['Overview', 'Inbox', 'Sites', 'Action Plan'])
    })

    it('names a rail group for every menu page', () => {
        for (const page of PAGES) expect(navContextFor(page)).not.toBeNull()
        expect(navContextFor('/incidents/12')).toMatchObject({ section: 'Alerts', label: 'Incidents', href: '/incidents' })
    })

    it('files the page of a container under Containers, not under the server its address starts with', () => {
        expect(navContextFor('/servers/3/containers/12')).toMatchObject({ label: 'Containers', href: '/containers' })
        expect(isCurrentNav('/containers', '/servers/3/containers/12')).toBe(true)
        expect(isCurrentNav('/servers', '/servers/3/containers/12')).toBe(false)
        expect(navContextFor('/servers/3/containers')).toMatchObject({ label: 'Servers' })
    })

    it('marks exactly one entry as current on every menu page', () => {
        const { entries, footerEntries } = useNavEntries()
        const hrefs = [...entries.value, ...footerEntries.value].map((e) => e.href)
        for (const page of PAGES) expect(hrefs.filter((href) => isCurrentNav(href, page))).toContain(page)
    })

    it('files the Week and Trends tabs under the overview, which stays current on them', () => {
        for (const tab of OVERVIEW_TABS) {
            expect(navContextFor(`${tab}?site=3`)).toMatchObject({ section: 'Overview', label: 'Overview', href: '/dashboard' })
            expect(isCurrentNav('/dashboard', tab)).toBe(true)
        }
        expect(isCurrentNav('/dashboard', '/sites')).toBe(false)
        expect(isCurrentNav('/sites', '/sites/3')).toBe(true)
        expect(isCurrentNav('/sites', '/week')).toBe(false)
    })
})

describe('breadcrumb', () => {
    it('reads Up, then the page, on the overview', () => {
        expect(breadcrumbFor(navContextFor('/dashboard'), 'Overview', 'Overview')).toEqual([
            { libelle: 'Up', href: '/dashboard' },
            { libelle: 'Overview' },
        ])
    })

    it('reads Up, Overview, then the tab, on Week and Trends', () => {
        expect(breadcrumbFor(navContextFor('/week'), undefined, 'Week')).toEqual([
            { libelle: 'Up', href: '/dashboard' },
            { libelle: 'Overview', href: '/dashboard' },
            { libelle: 'Week' },
        ])
    })

    it('links the menu entry above a detail page', () => {
        expect(breadcrumbFor(navContextFor('/incidents/12'), 'Alerts', 'Checkout down')).toEqual([
            { libelle: 'Up', href: '/dashboard' },
            { libelle: 'Alerts' },
            { libelle: 'Incidents', href: '/incidents' },
            { libelle: 'Checkout down' },
        ])
    })

    it('lets the Sites entry stand for its group of the same name', () => {
        expect(breadcrumbFor(navContextFor('/sites/3'), 'Sites', 'example.com')).toEqual([
            { libelle: 'Up', href: '/dashboard' },
            { libelle: 'Sites', href: '/sites' },
            { libelle: 'example.com' },
        ])
    })

    it('stays short on a page outside the menu', () => {
        expect(breadcrumbFor(null, undefined, 'Up')).toEqual([{ libelle: 'Up', href: '/dashboard' }])
    })
})
