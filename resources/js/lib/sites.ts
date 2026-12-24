import { activeState, trackingState, type StateView } from './state.ts'

export interface SiteRow {
    id: number
    alias: string
    organization: string | null
    primary_domain: string
    type: string
    has_gsc: boolean
    has_bing: boolean
    has_ga4: boolean
    is_active: boolean
    tracking_status: 'tracked' | 'paused' | 'dropped'
    tracking_reason: string | null
    tracking_changed_at: string | null
    monitors_count: number
    monitors_down: number
    alerts_critical: number
    alerts_warning: number
}

type Problems = Pick<SiteRow, 'monitors_down' | 'alerts_critical' | 'alerts_warning'>

/** Something to look at now: a monitor down or a critical alert. A warning alone can wait. */
export const needsAttention = (site: Problems): boolean => site.monitors_down > 0 || site.alerts_critical > 0

/** Worst first: monitors down, then critical alerts, then warnings. Equal sites keep the order they came in. */
export function worstFirst<T extends Problems>(sites: T[]): T[] {
    return [...sites].sort(
        (a, b) =>
            b.monitors_down - a.monitors_down
            || b.alerts_critical - a.alerts_critical
            || b.alerts_warning - a.alerts_warning,
    )
}

const fold = (text: string): string => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()

/** A site matches when every word of the query is in its name, domain or organization, accents ignored. */
export function matchesSite(site: Pick<SiteRow, 'alias' | 'primary_domain' | 'organization'>, query: string): boolean {
    const text = fold(`${site.alias} ${site.primary_domain} ${site.organization ?? ''}`)
    return fold(query).split(/\s+/).every((word) => text.includes(word))
}

const TYPE_LABELS: Record<string, string> = {
    laravel: 'Laravel',
    wordpress: 'WordPress',
    shopify: 'Shopify',
    static: 'Static',
    compose: 'Compose',
}

export const siteTypeLabel = (type: string): string =>
    TYPE_LABELS[type] ?? type.charAt(0).toUpperCase() + type.slice(1)

const plural = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`

type Status = Problems & Pick<SiteRow, 'tracking_status' | 'is_active' | 'monitors_count'>

/** The worst thing true of a site, in one tone and two or three words. */
export function siteState(site: Status): StateView {
    if (site.monitors_down > 0) return { tone: 'danger', label: 'Down' }
    if (site.tracking_status !== 'tracked') return trackingState(site.tracking_status)
    if (!site.is_active) return activeState(false)
    if (site.alerts_critical > 0) return { tone: 'danger', label: 'Critical alerts open' }
    if (site.alerts_warning > 0) return { tone: 'warning', label: 'Warnings open' }
    if (site.monitors_count === 0) return { tone: 'neutral', label: 'No monitor' }
    return activeState(true)
}

export function monitorsLabel(site: Pick<SiteRow, 'monitors_count' | 'monitors_down'>): string {
    if (site.monitors_count === 0) return 'No monitor'
    if (site.monitors_down === 0) return plural(site.monitors_count, 'monitor', 'monitors')
    return site.monitors_count === 1 ? 'Monitor down' : `${site.monitors_down} of ${site.monitors_count} monitors down`
}

/** "2 critical, 1 warning"; empty when no alert is open. */
export function alertsLabel(site: Pick<SiteRow, 'alerts_critical' | 'alerts_warning'>): string {
    return [
        site.alerts_critical > 0 ? `${site.alerts_critical} critical` : '',
        site.alerts_warning > 0 ? plural(site.alerts_warning, 'warning', 'warnings') : '',
    ].filter(Boolean).join(', ')
}

// ─── List or wall ────────────────────────────────────────────────────────────

export type SitesView = 'list' | 'wall'

const VIEW_KEY = 'up-sites-view'

/** The display chosen last in this browser; the list by default. */
export function storedSitesView(): SitesView {
    try {
        return localStorage.getItem(VIEW_KEY) === 'wall' ? 'wall' : 'list'
    } catch {
        return 'list'
    }
}

export function storeSitesView(view: SitesView): void {
    try {
        localStorage.setItem(VIEW_KEY, view)
    } catch {
        // Storage unavailable: the choice holds until the page is left.
    }
}
