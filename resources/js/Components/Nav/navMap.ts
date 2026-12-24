// Where each section of the app lives in the navigation. navEntries.ts builds
// the menu; this table lets other chrome (breadcrumb, page header, mobile bar)
// name the current section and pick its icon from the URL.

import type { EtapeFil, NomIcone } from '../../../theme/src/vue'

export interface NavContext {
    /** Navigation section shown above page titles (the sidebar's group name). */
    section: string
    /** Label of the matching navigation link. */
    label: string
    /** Catalogue icon name of the matching navigation link. */
    icon: NomIcone
    /** Address of the matching navigation link (its prefix). */
    href: string
}

const ENTRIES: Array<[prefix: string, section: string, label: string, icon: NomIcone]> = [
    ['/dashboard', 'Overview', 'Overview', 'grille'],
    ['/inbox', 'Inbox', 'Inbox', 'cloche'],
    ['/sites', 'Sites', 'Sites', 'page-web'],
    ['/monitors', 'Sites', 'Monitors', 'activite'],
    ['/status-pages', 'Sites', 'Status Pages', 'globe'],
    ['/monitor-reports', 'Sites', 'Monitor reports', 'fichier'],
    ['/action-plan', 'SEO', 'Action Plan', 'liste-cochee'],
    ['/striking-distance', 'SEO', 'Striking Distance', 'cible'],
    ['/servers', 'Infrastructure', 'Servers', 'serveur'],
    ['/containers', 'Infrastructure', 'Containers', 'serveur'],
    ['/heartbeats', 'Infrastructure', 'Heartbeats', 'activite'],
    ['/warming', 'Infrastructure', 'Cache Warming', 'flamme'],
    ['/deployments', 'Infrastructure', 'Deployments', 'fusee'],
    ['/incidents', 'Alerts', 'Incidents', 'alerte'],
    ['/events', 'Alerts', 'Events', 'cloche'],
    ['/channels', 'Alerts', 'Channels', 'cloche-point'],
    ['/notification-logs', 'Alerts', 'Notification History', 'cloche-sonne'],
    ['/sources', 'Alerts', 'Sources', 'serveur'],
    ['/settings/alerts', 'Alerts', 'Alert Settings', 'reglages'],
    ['/settings', 'Account', 'Settings', 'reglages'],
    ['/admin/users', 'Account', 'Users', 'utilisateurs'],
    ['/admin/adsense', 'Account', 'AdSense', 'portefeuille'],
    ['/digest', 'Account', 'Digest', 'document'],
    ['/profile', 'Account', 'My account', 'utilisateurs'],
]

/** The Week and Trends tabs of the overview (OverviewTabs): pages of the Overview, not entries of the rail. */
export const OVERVIEW_TABS = ['/week', '/kpi-trends']
const OVERVIEW: NavContext = { section: 'Overview', label: 'Overview', icon: 'grille', href: '/dashboard' }

/** Path of an Inertia URL. A container's page lives under its server's address but belongs to Containers. */
const pathOf = (url: string): string => url.split(/[?#]/)[0]!.replace(/^\/servers\/\d+(\/containers\/\d+)/, '$1')
const isUnder = (path: string, prefix: string): boolean => path === prefix || path.startsWith(`${prefix}/`)
const isOverviewTab = (path: string): boolean => OVERVIEW_TABS.some((tab) => isUnder(path, tab))

/** The navigation entry whose prefix is the longest match for an Inertia page URL, or null. */
export function navContextFor(url: string): NavContext | null {
    const path = pathOf(url)
    if (isOverviewTab(path)) return OVERVIEW
    let best: (typeof ENTRIES)[number] | null = null

    for (const entry of ENTRIES) {
        const prefix = entry[0]
        if (isUnder(path, prefix) && (!best || prefix.length > best[0].length)) best = entry
    }

    return best ? { section: best[1], label: best[2], icon: best[3], href: best[0] } : null
}

/** Whether the menu link `href` is current at `url`: the URL starts with it, and Overview stays current on its tabs. */
export function isCurrentNav(href: string, url: string): boolean {
    return pathOf(url).startsWith(href) || (href === OVERVIEW.href && isOverviewTab(pathOf(url)))
}

/**
 * Breadcrumb of the page header: Up, the rail group, the menu entry (a link when a detail page sits
 * below it), then the page. A step equal to the one before is dropped (Overview, Settings...), and a
 * group named like its entry (Sites) gives way to the entry.
 */
export function breadcrumbFor(context: NavContext | null, section: string | undefined, title: string): EtapeFil[] {
    const steps: EtapeFil[] = [{ libelle: 'Up', href: '/dashboard' }]
    const add = (step: EtapeFil) => {
        if (steps[steps.length - 1]!.libelle !== step.libelle) steps.push(step)
    }
    if (section) add({ libelle: section })
    if (context && context.label !== title) {
        if (steps[steps.length - 1]!.libelle === context.label) steps.pop()
        add({ libelle: context.label, href: context.href })
    }
    add({ libelle: title })
    return steps
}
