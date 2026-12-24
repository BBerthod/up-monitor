import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'
import type { ResourceThresholds } from '@/lib/servers'

export interface TriageCounts {
    total: number
    critical: number
    domains?: Record<string, number>
}

export interface TriageBreakdown {
    warnings?: number
    info_opportunity?: number
}

export interface TriageData {
    items: TriageItemData[]
    counts: TriageCounts
    breakdown: TriageBreakdown
}

export interface AvailabilityHealth {
    monitors_total: number
    monitors_up: number
    incidents_open: number
    uptime_30d: number
    worst_monitor?: { id: number; name: string; status: string } | null
}

export interface SeoHealth {
    health_avg: number | null
    quick_wins: number
    worst_site?: { id: number; name: string; score: number } | null
    seo_trend_counts?: Record<string, number>
}

export interface InfraHealth {
    worst_server?: { id: number; name: string; cpu: number; ram: number; disk: number; load_1: number; thresholds: ResourceThresholds } | null
    servers_total: number
    servers_silent: number
}

export interface AlertingHealth {
    channels_active: number
    last_notification_at?: string | null
    failures_24h: number
}

export interface DomainHealth {
    availability: AvailabilityHealth
    seo_business: SeoHealth
    infrastructure: InfraHealth
    alerting: AlertingHealth
}

export interface SiteHealth {
    monitor_id: number
    site: string
    name: string
    score: number
    status?: 'up' | 'down' | 'pending'
    /** Start of the open incident, only while the monitor is down. */
    down_since?: string | null
    uptime_30d?: number | null
    timeline?: Array<{ date: string; status: 'up' | 'partial' | 'down' | 'no_data'; uptime: number | null; incidents: number }>
}

export interface StatusSummary {
    level: 'ok' | 'warning' | 'critical'
    headline: string
    segments: Array<{ text: string; tone: 'ok' | 'warning' | 'critical' | 'neutral' }>
    monitors_total: number
    monitors_up: number
    monitors_down: number
    monitors_pending: number
    critical: number
    warnings: number
}

export interface OverviewSeries {
    response_time_24h: Array<{ hour: string; avg_ms: number | null }>
    server_cpu_24h: Array<{ hour: string; avg: number | null }>
    incidents_7d: Array<{ date: string; count: number }>
    channel_types: string[]
}
