// Shape of the site page's cockpit payload (SiteCockpitService).
import type { AvailabilityDay, Response24h } from '@/Components/Sites/SiteHeaderStats.vue'
import type { SearchClicks } from '@/Types/kpiHistory'

export interface MonitorRef {
    id: number
    name: string
    type: string
    status: 'up' | 'down' | 'paused'
    uptime_30d: number | null
    response_ms: number | null
}

export interface Availability {
    uptime_30d: number | null
    incidents_30d: number | null
    incidents_open: number | null
    mttr_minutes: number | null
    monitors: MonitorRef[]
    warming: { hit_ratio: number | null; last_run_at: string | null } | null
    days: AvailabilityDay[]
    response_24h: Response24h
}

export interface SeoData {
    gsc: { clicks_28d: number; impressions_28d: number } | null
    bing: { clicks_28d: number } | null
    /** Google + Bing total over 28 days and its evolution. */
    search_clicks?: SearchClicks | null
    ga4: { users_28d: number } | null
    position_avg: number | null
    ttfb_p75: number | null
    lighthouse: {
        performance: number | null
        seo: number | null
        accessibility: number | null
        best_practices: number | null
        scored_at: string
    } | null
}

export interface InfrastructureData {
    server_metric: {
        cpu: number
        ram: number
        disk: number
        load_1: number | null
        captured_at: string | null
    } | null
    /** Alert thresholds of this server. Absent from a payload cached before they were added. */
    thresholds?: Record<'cpu_warning' | 'cpu_critical' | 'ram_warning' | 'ram_critical' | 'disk_warning' | 'disk_critical', number>
    cohosted_sites: { id: number; name: string }[]
}

export interface TimelineItem {
    kind: 'incident' | 'insight'
    at: string
    title: string
    severity?: string | null
    resolved_at?: string | null
    url?: string | null
    /** Incidents only: the monitor and the cause in plain words. */
    monitor_id?: number
    cause?: string
}
