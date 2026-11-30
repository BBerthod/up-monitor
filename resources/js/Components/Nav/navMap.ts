// Where each section of the app lives in the navigation. navEntries.ts builds
// the menu; this table lets other chrome (page header, mobile bar) name the
// current section and pick its icon from the URL.

import type { NomIcone } from '../../../theme/src/vue'

export interface NavContext {
    /** Navigation section shown above page titles (the sidebar's group name). */
    section: string
    /** Label of the matching navigation link. */
    label: string
    /** Catalogue icon name of the matching navigation link. */
    icon: NomIcone
}

const ENTRIES: Array<[prefix: string, section: string, label: string, icon: NomIcone]> = [
    ['/dashboard', 'Overview', 'Overview', 'grille'],
    ['/inbox', 'Overview', 'Inbox', 'cloche'],
    ['/monitors', 'Availability', 'Monitors', 'activite'],
    ['/incidents', 'Availability', 'Incidents', 'alerte'],
    ['/status-pages', 'Availability', 'Status Pages', 'globe'],
    ['/events', 'Availability', 'Events', 'cloche'],
    ['/sites', 'SEO & Business', 'Sites', 'page-web'],
    ['/action-plan', 'SEO & Business', 'Action Plan', 'liste-cochee'],
    ['/week', 'SEO & Business', 'Week', 'liste-cochee'],
    ['/kpi-trends', 'SEO & Business', 'KPI & Trends', 'graphique'],
    ['/monitor-reports', 'SEO & Business', 'Monitor reports', 'liste-cochee'],
    ['/striking-distance', 'SEO & Business', 'Striking Distance', 'cible'],
    ['/servers', 'Infrastructure', 'Servers', 'serveur'],
    ['/heartbeats', 'Infrastructure', 'Heartbeats', 'activite'],
    ['/warming', 'Infrastructure', 'Cache Warming', 'flamme'],
    ['/deployments', 'Infrastructure', 'Deployments', 'fusee'],
    ['/channels', 'Alerting', 'Channels', 'cloche-point'],
    ['/notification-logs', 'Alerting', 'Notification History', 'cloche-sonne'],
    ['/sources', 'Alerting', 'Sources', 'serveur'],
    ['/settings/alerts', 'Alerting', 'Alert Settings', 'reglages'],
    ['/settings', 'Account', 'Settings', 'reglages'],
    ['/admin/users', 'Account', 'Users', 'utilisateurs'],
    ['/digest', 'Account', 'Digest', 'document'],
    ['/profile', 'Account', 'My account', 'utilisateurs'],
]

/** The navigation entry whose prefix is the longest match for an Inertia page URL, or null. */
export function navContextFor(url: string): NavContext | null {
    const path = url.split(/[?#]/)[0]
    let best: (typeof ENTRIES)[number] | null = null

    for (const entry of ENTRIES) {
        const prefix = entry[0]
        const matches = path === prefix || path.startsWith(`${prefix}/`)
        if (matches && (!best || prefix.length > best[0].length)) best = entry
    }

    return best ? { section: best[1], label: best[2], icon: best[3] } : null
}
