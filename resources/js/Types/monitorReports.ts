// Types and pure helpers of the "Monitor reports" pages (history of the
// /monitor skill runs). The props are built by MonitorReportOverviewService.
import type { MonitorCounts, SiteMetrics } from '@/Types/kpiHistory'

export type { MonitorCounts }

export const REPORT_DAYS = [30, 90, 400] as const
export type ReportDays = (typeof REPORT_DAYS)[number]

export interface ReportSummary {
    id: number
    run_id: string
    /** ISO 8601 */
    run_at: string
    /** `organization` = full run; anything else is the list of aliases of a partial run. */
    scope: string
    organization: string | null
    verdict: string | null
    counts: MonitorCounts
    artifact_url: string | null
}

export interface ReportListItem extends ReportSummary {
    site_count: number
}

export interface TrendPoint {
    id: number
    run_at: string
    counts: MonitorCounts
}

export interface GridRun {
    id: number
    run_at: string
}

export interface GridSite {
    alias: string
    site_id: number | null
    /** statuses[i] belongs to runs[i]; null = the site is not in that run. */
    statuses: Array<string | null>
}

export interface ReportGrid {
    runs: GridRun[]
    sites: GridSite[]
}

export interface TodoItem {
    site: string | null
    severity: string | null
    code: string | null
    title: string | null
    status: 'new' | 'persistent' | null
}

export interface ReportSite {
    alias: string
    site_id: number | null
    status: string | null
    counts: MonitorCounts
    /** Metrics of the site in this run; null on older reports. */
    metrics?: SiteMetrics | null
}

export interface ReportDetail extends ReportSummary {
    todo: TodoItem[]
    sites: ReportSite[]
}

export interface RunRef {
    id: number
    run_at: string
}

export interface ChangeEntry {
    site: string | null
    severity: string
    code: string | null
    title: string
}

/** Findings compared with the previous run of the same scope. */
export interface ReportChanges {
    previous: RunRef
    new: ChangeEntry[]
    resolved: ChangeEntry[]
    unchanged_count: number
}

// ─── Runs ────────────────────────────────────────────────────────────────────

export const isFullRun = (report: Pick<ReportSummary, 'scope'>): boolean => report.scope === 'organization'

/** "Full run" or "Partial · 3 sites". */
export function scopeLabel(report: Pick<ReportSummary, 'scope'>, siteCount: number): string {
    if (isFullRun(report)) return 'Full run'
    return `Partial · ${siteCount} ${siteCount === 1 ? 'site' : 'sites'}`
}

// Run times are shown in the reader's time zone.
const dateTime = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const dateShort = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric' })
const dateDay = new Intl.DateTimeFormat('en-US', { day: 'numeric' })
const dateMonth = new Intl.DateTimeFormat('en-US', { month: 'short' })
const dateMonthYear = new Intl.DateTimeFormat('en-US', { month: 'short', year: '2-digit' })

export const formatRunDate = (iso: string): string => dateTime.format(new Date(iso))
export const formatRunDay = (iso: string): string => dateShort.format(new Date(iso))
export const runDayOfMonth = (iso: string): string => dateDay.format(new Date(iso))
export const runMonth = (iso: string): string => dateMonth.format(new Date(iso))
// "Aug ’26": the apostrophe keeps the year from reading as a day of the month.
export const runMonthYear = (iso: string): string =>
    dateMonthYear.formatToParts(new Date(iso)).map((p) => (p.type === 'literal' ? ' ’' : p.value)).join('')

// ─── Status of a run ─────────────────────────────────────────────────────────

export type RunStatus = 'crit' | 'high' | 'warn' | 'ok'

/** The verdict is free text: the state of a run is read from its counters, worst first. */
export function runStatus(counts: MonitorCounts): RunStatus {
    if (counts.crit > 0) return 'crit'
    if (counts.high > 0) return 'high'
    if (counts.warn > 0) return 'warn'
    return 'ok'
}

/** The verdict text when it says more than the badge already does, otherwise null. */
export function verdictNote(verdict: string | null, status: RunStatus): string | null {
    const text = verdict?.trim()
    if (!text) return null
    return text.toLowerCase() === statusLabel(status).toLowerCase() || text.toLowerCase() === status ? null : text
}

// ─── Status of a site in a run ───────────────────────────────────────────────

export type CellKind = 'crit' | 'high' | 'warn' | 'ok' | 'other' | 'none'

const STATUS_LABELS: Record<string, string> = { crit: 'Critical', high: 'High', warn: 'Warning', ok: 'OK' }

export function cellKind(status: string | null): CellKind {
    if (status === null) return 'none'
    const key = status.trim().toLowerCase()
    return key === 'crit' || key === 'high' || key === 'warn' || key === 'ok' ? key : 'other'
}

export function statusLabel(status: string | null): string {
    if (status === null) return 'Not in this run'
    const key = status.trim().toLowerCase()
    return STATUS_LABELS[key] ?? (status.trim() || 'Unknown')
}

const SITE_RANK: Record<CellKind, number> = { crit: 0, high: 1, warn: 2, other: 3, ok: 4, none: 5 }

/** Worst first (critical, high, warning, other, ok), then by alias; same order as the grid. */
export function sortSitesWorstFirst<T extends { alias: string; status: string | null }>(sites: readonly T[]): T[] {
    return [...sites].sort((a, b) => SITE_RANK[cellKind(a.status)] - SITE_RANK[cellKind(b.status)] || a.alias.localeCompare(b.alias))
}

// ─── To do grouping ──────────────────────────────────────────────────────────

export interface TodoGroup {
    key: string
    label: string
    /** Colour token of the group marker. */
    color: string
    items: TodoItem[]
}

const SEVERITY_ORDER = ['CRIT', 'HIGH', 'WARN', 'INFO']
const SEVERITY_LABELS: Record<string, string> = { CRIT: 'Critical', HIGH: 'High', WARN: 'Warnings', INFO: 'Info' }
const SEVERITY_COLORS: Record<string, string> = {
    CRIT: 'var(--danger)',
    HIGH: 'var(--alerte)',
    WARN: 'var(--etat-avert)',
}

/** CRIT, then HIGH, then the other severities (WARN, INFO, anything else) in that order. */
export function groupTodo(items: readonly TodoItem[]): TodoGroup[] {
    const groups = new Map<string, TodoItem[]>()
    for (const item of items) {
        const key = item.severity?.trim().toUpperCase() || 'OTHER'
        groups.set(key, [...(groups.get(key) ?? []), item])
    }
    const rank = (key: string): number => {
        const i = SEVERITY_ORDER.indexOf(key)
        return i === -1 ? SEVERITY_ORDER.length : i
    }
    return [...groups]
        .sort(([a], [b]) => rank(a) - rank(b))
        .map(([key, list]) => ({
            key,
            label: SEVERITY_LABELS[key] ?? (key === 'OTHER' ? 'Other' : key),
            color: SEVERITY_COLORS[key] ?? 'var(--faible)',
            items: list,
        }))
}

// ─── Changes since the previous run ──────────────────────────────────────────

export const CHANGES_PREVIEW = 10

const SEVERITY_ENTRY_LABELS: Record<string, string> = { CRIT: 'Critical', HIGH: 'High', WARN: 'Warning', INFO: 'Info' }

/** Marker of one finding: same colour tokens as the to do groups, the label always names it. */
export function severityMarker(severity: string): { label: string; color: string } {
    const key = severity.trim().toUpperCase()
    return {
        label: SEVERITY_ENTRY_LABELS[key] ?? (severity.trim() || 'Unknown'),
        color: SEVERITY_COLORS[key] ?? 'var(--faible)',
    }
}

/** The first `max` entries unless the list is expanded. */
export function visibleEntries<T>(entries: readonly T[], expanded: boolean, max: number = CHANGES_PREVIEW): T[] {
    return expanded ? [...entries] : entries.slice(0, max)
}

/** "3 new · 1 resolved since the previous run". */
export function changesSummary(changes: Pick<ReportChanges, 'new' | 'resolved'>): string {
    return `${changes.new.length} new · ${changes.resolved.length} resolved since the previous run`
}

/** Only https links are opened from the page. */
export { isHttpsUrl } from '@/Types/kpiHistory'
