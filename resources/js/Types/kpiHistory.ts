// Types and pure helpers for the "Trends" and "Monitor reports" cards of the
// site page. The KPI series are ROLLING totals (28 days for Search Console,
// Analytics and AdSense, N days for Amazon) recorded once a day: they are never
// summed, only compared first point to last point.

import { formatNumber } from '@/lib/format'
import type { SiteMilestone } from './milestones.ts'

export interface KpiPoint {
    /** YYYY-MM-DD */
    date: string
    value: number
}

export interface KpiSeries {
    key: string
    source: string
    metric: string
    period_days: number | null
    currency: string | null
    points: KpiPoint[]
}

export interface KpiHistory {
    days: number
    series: KpiSeries[]
}

/** One engine of a SearchClicks summary (Google or Bing). */
export interface SearchClicksEngine {
    clicks: number
    /** Same 28 days one period earlier; null without enough history. */
    previous: number | null
    /** YYYY-MM-DD */
    to: string
}

/** Google + Bing clicks over 28 days and their evolution; the five keys are null without any data. */
export interface SearchClicks {
    total: number | null
    /** null when one of the counted engines lacks history */
    previous: number | null
    /** In %, one decimal; null when `previous` is null or 0. */
    change_pct: number | null
    google: SearchClicksEngine | null
    bing: SearchClicksEngine | null
}

/** One day of Google + Bing clicks (prop `searchClicksDaily` of the site page). */
export interface SearchClicksDay {
    /** YYYY-MM-DD */
    day: string
    clicks: number
    google: number
    bing: number
}

/** Free-form numbers of a /monitor run, per site (`metrics` of a report, `site_metrics` of a row). */
export type SiteMetrics = Record<string, number | string | boolean | null>

export const KPI_DAYS = [30, 90, 400] as const
export type KpiDays = (typeof KPI_DAYS)[number]

export type KpiFormat = 'number' | 'currency'

/** A series ready to draw: display name instead of source/metric. */
export interface KpiChartSeries {
    key: string
    name: string
    currency: string | null
    points: KpiPoint[]
}

export interface KpiFamily {
    id: string
    title: string
    format: KpiFormat
    /** "Rolling 28-day totals" */
    note: string
    /** Plain-language sources of the series ("Search Console"), always shown under the title. */
    sources: string
    series: KpiChartSeries[]
    /** Daily values (not rolling totals): the chart shows their sum for the period and no first-to-last variation. */
    daily?: boolean
    /** "Users" family only: latest GA4 engagement rate in % (0 to 100), null when unknown. Never drawn. */
    engagement?: number | null
}

export interface MonitorCounts {
    crit: number
    high: number
    warn: number
    info: number
}

export interface MonitorReportRow {
    id: number
    run_at: string | null
    scope: string
    verdict: string | null
    counts: MonitorCounts
    artifact_url: string | null
    site_status: string | null
    site_counts: MonitorCounts | null
    /** Metrics of this site in the run (search_clicks_28d, ...); null on older reports. */
    site_metrics?: SiteMetrics | null
}

// ─── Series maths ────────────────────────────────────────────────────────────

const byDate = (a: KpiPoint, b: KpiPoint): number => (a.date < b.date ? -1 : a.date > b.date ? 1 : 0)

/** Above this variation (in absolute value, in %), the base is too low for a percentage to mean anything. */
export const MAX_MEANINGFUL_CHANGE = 999

export interface SeriesStats {
    latest: number | null
    /** Percentage between the first and the last point; null when it is not meaningful. */
    change: number | null
    /** Variation in value (last - first), only when the percentage is not meaningful; otherwise null. */
    delta: number | null
}

/**
 * Latest value and first-to-last variation of a rolling-total series.
 * Nothing is reported with fewer than 2 points. The variation is a percentage, except
 * when the first point is 0 (and the last is not) or the percentage exceeds
 * MAX_MEANINGFUL_CHANGE: it is then given in value (`delta`) and `change` is null.
 */
export function seriesStats(points: readonly KpiPoint[]): SeriesStats {
    if (points.length === 0) return { latest: null, change: null, delta: null }
    const sorted = [...points].sort(byDate)
    const first = sorted[0]!.value
    const latest = sorted[sorted.length - 1]!.value
    if (sorted.length < 2) return { latest, change: null, delta: null }
    if (first === 0) return { latest, change: null, delta: latest === 0 ? null : latest }
    const change = ((latest - first) / Math.abs(first)) * 100
    if (Math.abs(change) > MAX_MEANINGFUL_CHANGE) return { latest, change: null, delta: latest - first }
    return { latest, change, delta: null }
}

/** Rolling 28-day GA4 engagement rate, a PERCENTAGE from 0 to 100 (0.69 = 0.69 %). Shown, never drawn. */
export const ENGAGEMENT_SERIES_KEY = 'ga4.engagement_rate_28d'

/** Below this engagement rate (in %), the traffic is probably not human (bots): the Users card warns. */
export const LOW_ENGAGEMENT_RATE = 10

/**
 * Low engagement, decided on the value as displayed: rounded to one decimal with the same
 * formatter as formatChange, so 9.99 (shown "10%") is normal and 9.94 (shown "9.9%") is low.
 */
export const isLowEngagement = (rate: number): boolean =>
    Number(numberFormat('pct-raw', () => new Intl.NumberFormat('en-US', { maximumFractionDigits: 1, useGrouping: false })).format(rate)) < LOW_ENGAGEMENT_RATE

/**
 * Latest known engagement rate (last point by date), or null when the series is absent or empty.
 * It reads the raw history, so a series with a single point counts (the drawn series need 2).
 */
export function latestEngagementRate(history: KpiHistory | null | undefined): number | null {
    const points = history?.series.find((s) => s.key === ENGAGEMENT_SERIES_KEY)?.points ?? []
    if (points.length === 0) return null
    const latest = [...points].sort(byDate)[points.length - 1]!.value
    return Number.isFinite(latest) ? latest : null
}

/** A chart needs at least 2 points to draw a line. */
export const hasTrend = (series: readonly KpiChartSeries[]): boolean => series.some((s) => s.points.length >= 2)

// ─── Formatting ──────────────────────────────────────────────────────────────

const formatters = new Map<string, Intl.NumberFormat>()

function numberFormat(key: string, make: () => Intl.NumberFormat): Intl.NumberFormat {
    let f = formatters.get(key)
    if (!f) {
        f = make()
        formatters.set(key, f)
    }
    return f
}

/** Full value: grouped integer, or an amount in its currency when there is one. */
export function formatKpiValue(value: number, format: KpiFormat, currency: string | null = null): string {
    if (format === 'currency' && currency) {
        try {
            return numberFormat(`c:${currency}`, () => new Intl.NumberFormat('en-US', { style: 'currency', currency })).format(value)
        } catch {
            // Not an ISO 4217 code: show the amount with the raw code.
            return `${numberFormat('n:2', () => new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 })).format(value)} ${currency}`
        }
    }
    const digits = format === 'currency' ? 2 : 0
    return numberFormat(`n:${digits}`, () => new Intl.NumberFormat('en-US', { maximumFractionDigits: digits })).format(value)
}

export interface AxisTicks {
    min: number
    max: number
    step: number
}

/** Round tick positions covering the data: about `count` intervals, step in 1 / 2 / 2.5 / 5 x 10^n. */
export function axisTicks(values: readonly number[], count = 4): AxisTicks | null {
    const finite = values.filter((v) => Number.isFinite(v))
    if (finite.length === 0) return null
    let lo = Math.min(...finite)
    let hi = Math.max(...finite)
    if (lo === hi) {
        if (lo === 0) {
            // All zero: start at 0 and never show a negative tick.
            hi = count
        } else {
            const pad = Math.abs(lo) * 0.05
            lo -= pad
            hi += pad
        }
    }
    const raw = (hi - lo) / count
    const mag = 10 ** Math.floor(Math.log10(raw))
    const r = raw / mag
    const step = (r <= 1 ? 1 : r <= 2 ? 2 : r <= 2.5 ? 2.5 : r <= 5 ? 5 : 10) * mag
    return { min: Math.floor(lo / step) * step, max: Math.ceil(hi / step) * step, step }
}

/**
 * Round bounds covering the data that make the design system draw at most 4 graduations on a value axis it
 * imposes (`minY` / `maxY`). It takes the first step in 1 / 2 / 5 x 10^n for which a window of three steps
 * (two for the 5 step) aligned on the step covers every value: the design system, asked for 4 to 8 intervals,
 * then lands on exactly those steps, so the axis shows 3 or 4 graduations, the bounds included.
 */
export function axisTicksCompact(values: readonly number[]): AxisTicks | null {
    const finite = values.filter((v) => Number.isFinite(v))
    if (finite.length === 0) return null
    let lo = Math.min(...finite)
    let hi = Math.max(...finite)
    if (lo === hi) {
        if (lo === 0) {
            hi = 3
        } else {
            const pad = Math.abs(lo) * 0.05
            lo -= pad
            hi += pad
        }
    }
    const clean = (n: number): number => Number(n.toPrecision(12))
    const tolerance = (hi - lo) * 1e-9
    for (let mag = 10 ** Math.floor(Math.log10((hi - lo) / 3)); ; mag *= 10) {
        for (const [factor, intervals] of [[1, 3], [2, 3], [5, 2], [5, 3]] as const) {
            const step = clean(factor * mag)
            const min = clean(Math.floor(lo / step + 1e-9) * step)
            const max = clean(min + intervals * step)
            if (max >= hi - tolerance) return { min, max, step }
        }
    }
}

const tickValues = ({ min, max, step }: AxisTicks): number[] =>
    Array.from({ length: Math.round((max - min) / step) + 1 }, (_, i) => Number((min + i * step).toFixed(10)))

/**
 * Axis label formatter for a given set of ticks (no unit): the short form (1.2K, 3.4M)
 * while every tick keeps its own label, the full grouped number (2,060) as soon as two
 * neighbouring ticks would read the same after abbreviation.
 */
export function axisFormatter(ticks: AxisTicks): (value: number) => string {
    const compact = numberFormat('compact', () => new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 2 }))
    const labels = tickValues(ticks).map((v) => compact.format(v))
    if (new Set(labels).size === labels.length) return (v) => compact.format(v)
    const digits = Math.min(4, Math.max(0, Math.ceil(-Math.log10(ticks.step) - 1e-9)))
    const full = numberFormat(`n:${digits}`, () => new Intl.NumberFormat('en-US', { maximumFractionDigits: digits }))
    return (v) => full.format(v)
}

export function formatChange(change: number): string {
    return `${numberFormat('pct', () => new Intl.NumberFormat('en-US', { maximumFractionDigits: 1 })).format(Math.abs(change))}%`
}

/** Variation in value, signed and formatted like the main value: "+178,314". */
export function formatKpiDelta(delta: number, format: KpiFormat, currency: string | null = null): string {
    return `${delta < 0 ? '−' : '+'}${formatKpiValue(Math.abs(delta), format, currency)}`
}

const dateLong = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })
const dateAxisDay = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' })
const dateAxisMonth = new Intl.DateTimeFormat('en-US', { month: 'short', year: '2-digit', timeZone: 'UTC' })

// `YYYY-MM-DD` is a calendar day: read it as UTC so the local zone never shifts it.
const utc = (date: string): Date => new Date(`${date}T00:00:00Z`)

export const formatKpiDate = (date: string): string => dateLong.format(utc(date))
// Long range: "Oct ’25" (the apostrophe keeps the year from reading as a day of the month).
export const formatKpiAxisDate = (date: string, longRange: boolean): string =>
    longRange ? dateAxisMonth.formatToParts(utc(date)).map((p) => (p.type === 'literal' ? ' ’' : p.value)).join('') : dateAxisDay.format(utc(date))

// ─── Families ────────────────────────────────────────────────────────────────

const SOURCE_LABELS: Record<string, string> = {
    gsc: 'Search Console',
    ga4: 'Google Analytics',
    adsense: 'AdSense',
    amazon: 'Amazon Associates',
}

const sourceLabel = (source: string): string => SOURCE_LABELS[source] ?? source

function chartSeries(s: KpiSeries, withDetails: boolean): KpiChartSeries {
    const parts = [sourceLabel(s.source)]
    if (withDetails && s.period_days) parts.push(`${s.period_days}-day`)
    if (withDetails && s.currency) parts.push(s.currency)
    return {
        key: s.key,
        name: parts.join(' · '),
        currency: s.currency,
        points: [...s.points].sort(byDate),
    }
}

/** "Rolling 28-day totals", or "Rolling 28 / 30-day totals" when the series disagree. */
export function rollingNote(series: readonly KpiSeries[]): string {
    const periods = [...new Set(series.map((s) => s.period_days).filter((p): p is number => p !== null))].sort((a, b) => a - b)
    return periods.length === 0 ? 'Rolling totals' : `Rolling ${periods.join(' / ')}-day totals`
}

/**
 * "Amazon Associates · earnings_7d, earnings_30d": the source in plain words, plus the
 * metrics when a source has several series; several sources are joined with " + ".
 */
function sourcesText(series: readonly KpiSeries[], fallback: string): string {
    if (series.length === 0) return fallback
    const bySource = new Map<string, string[]>()
    for (const s of series) bySource.set(s.source, [...(bySource.get(s.source) ?? []), s.metric])
    return [...bySource].map(([source, metrics]) => (metrics.length > 1 ? `${sourceLabel(source)} · ${metrics.join(', ')}` : sourceLabel(source))).join(' + ')
}

/** "vs 90 days ago": the reference of the first-to-last variation, following the period shown. */
export function changeReference(points: readonly KpiPoint[], days: number): string {
    if (points.length < 2) return ''
    const sorted = [...points].sort(byDate)
    const span = Math.round((utc(sorted[sorted.length - 1]!.date).getTime() - utc(sorted[0]!.date).getTime()) / 86_400_000)
    // A history shorter than the period compares with its real first day.
    const n = span >= days - 3 ? days : span
    return `vs ${n} ${n === 1 ? 'day' : 'days'} ago`
}

/** Daily Google + Bing clicks as chart points, oldest first; days that are not finite numbers are skipped. */
export function searchClicksDailyPoints(days: readonly SearchClicksDay[] | null | undefined): KpiPoint[] {
    return (days ?? [])
        .filter((d) => Number.isFinite(d.clicks))
        .map((d) => ({ date: d.day, value: d.clicks }))
        .sort(byDate)
}

/** The "Search clicks" family drawn from the daily Google + Bing series; null (keep the GSC curve) with fewer than 2 days. */
function searchClicksFamily(days: readonly SearchClicksDay[] | null | undefined): KpiFamily | null {
    const points = searchClicksDailyPoints(days)
    if (points.length < 2) return null
    return {
        id: 'clicks',
        title: 'Search clicks',
        format: 'number',
        note: 'Daily totals',
        sources: 'Google + Bing · daily clicks',
        daily: true,
        series: [{ key: 'search.clicks_daily', name: 'Google + Bing', currency: null, points }],
    }
}

/** Sum of the values of a series (daily series only: rolling totals are never summed). */
export const sumPoints = (points: readonly KpiPoint[]): number => points.reduce((total, p) => total + p.value, 0)

// ─── Search clicks of a /monitor run ─────────────────────────────────────────

export interface RunSearchClicks {
    total: number
    /** In %, one decimal; null without a previous value above 0. */
    change: number | null
    google: number | null
    bing: number | null
}

const finiteNumber = (value: unknown): number | null => (typeof value === 'number' && Number.isFinite(value) ? value : null)

/**
 * Search clicks of a site in a /monitor run, from its free-form metrics. Null when the run
 * carries no `search_clicks_28d` (older reports). The variation is computed against
 * `search_clicks_prev_28d`, only when that is above 0.
 */
export function runSearchClicks(metrics: SiteMetrics | null | undefined): RunSearchClicks | null {
    const total = finiteNumber(metrics?.search_clicks_28d)
    if (total === null) return null
    const previous = finiteNumber(metrics?.search_clicks_prev_28d)
    return {
        total,
        change: previous !== null && previous > 0 ? Math.round(((total - previous) / previous) * 1000) / 10 : null,
        google: finiteNumber(metrics?.gsc_clicks_28d),
        bing: finiteNumber(metrics?.bing_clicks_28d),
    }
}

/** "Google 1,200 · Bing 340", only the engines that are known; empty when none is. */
export function searchClicksDetail(google: number | null | undefined, bing: number | null | undefined): string {
    const parts: string[] = []
    if (google != null) parts.push(`Google ${formatNumber(google)}`)
    if (bing != null) parts.push(`Bing ${formatNumber(bing)}`)
    return parts.join(' · ')
}

/**
 * The three chart families. Never mix units on one axis: Search clicks and Users
 * each have their own chart, revenue is split by currency (one chart per currency)
 * when the series disagree. Series with fewer than 2 points are not drawn.
 */
export function kpiFamilies(history: KpiHistory | null | undefined, searchClicksDaily?: readonly SearchClicksDay[] | null): KpiFamily[] {
    const all = history?.series ?? []
    const usable = all.filter((s) => s.points.length >= 2)

    const single = (id: string, title: string, key: string): KpiFamily => {
        const found = usable.filter((s) => s.key === key)
        return { id, title, format: 'number', note: rollingNote(found), sources: sourcesText(found, sourceLabel(key.split('.')[0]!)), series: found.map((s) => chartSeries(s, false)) }
    }

    const earnings = usable.filter((s) => s.metric.startsWith('earnings'))
    const currencies = [...new Set(earnings.map((s) => s.currency ?? ''))].sort()
    const revenue: KpiFamily[] = currencies.length === 0
        ? [{ id: 'revenue', title: 'Revenue', format: 'currency', note: 'Rolling totals', sources: `${sourceLabel('adsense')} + ${sourceLabel('amazon')}`, series: [] }]
        : currencies.map((currency) => {
            const group = earnings.filter((s) => (s.currency ?? '') === currency)
            return {
                id: `revenue-${currency || 'none'}`,
                title: currencies.length > 1 && currency ? `Revenue (${currency})` : 'Revenue',
                format: currency ? 'currency' : 'number',
                note: rollingNote(group),
                sources: sourcesText(group, ''),
                series: group.map((s) => chartSeries(s, true)),
            } satisfies KpiFamily
        })

    return [
        searchClicksFamily(searchClicksDaily) ?? single('clicks', 'Search clicks', 'gsc.clicks_28d'),
        { ...single('users', 'Users', 'ga4.users_28d'), engagement: latestEngagementRate(history) },
        ...revenue,
    ]
}

// ─── Milestone markers ───────────────────────────────────────────────────────

/** Milestones closer than this share of the displayed range form one marker. */
export const MILESTONE_GROUP_RATIO = 0.02

/** Titles listed by a marker tooltip before "+N more". */
export const MILESTONE_TOOLTIP_MAX = 5

export interface MilestoneMarker {
    /** YYYY-MM-DD of the earliest milestone of the marker. */
    date: string
    /** True only when every milestone of the marker is shared by all sites. */
    isGlobal: boolean
    /** Titles, in date order. */
    titles: string[]
}

const dayNumber = (date: string): number => Math.round(utc(date).getTime() / 86_400_000)

/**
 * Vertical markers of a chart: the milestones whose `occurred_on` falls in
 * [from, to] (both included), in date order whatever the input order. A milestone
 * joins the current marker while it is within `ratio` of the range from the
 * marker's first date (anchored on that date, so a long run never chains into one
 * giant marker); otherwise it starts a new one.
 */
export function groupMilestones(
    milestones: readonly Pick<SiteMilestone, 'occurred_on' | 'title' | 'is_global'>[] | null | undefined,
    from: string,
    to: string,
    ratio: number = MILESTONE_GROUP_RATIO,
): MilestoneMarker[] {
    if (!milestones?.length || from > to) return []
    const inRange = milestones
        .filter((m) => m.occurred_on >= from && m.occurred_on <= to)
        .sort((a, b) => (a.occurred_on < b.occurred_on ? -1 : a.occurred_on > b.occurred_on ? 1 : 0))
    const reach = Math.max(1, dayNumber(to) - dayNumber(from)) * ratio

    const markers: MilestoneMarker[] = []
    let anchor = 0
    for (const m of inRange) {
        const last = markers[markers.length - 1]
        if (last && dayNumber(m.occurred_on) - anchor <= reach) {
            last.titles.push(m.title)
            last.isGlobal = last.isGlobal && m.is_global
        } else {
            markers.push({ date: m.occurred_on, isGlobal: m.is_global, titles: [m.title] })
            anchor = dayNumber(m.occurred_on)
        }
    }
    return markers
}

/** Titles shown by a marker tooltip (at most `max`) and how many were left out. */
export function markerTooltip(marker: MilestoneMarker, max: number = MILESTONE_TOOLTIP_MAX): { titles: string[]; more: number } {
    return { titles: marker.titles.slice(0, max), more: Math.max(0, marker.titles.length - max) }
}

/** Index of the date closest to `date` in a sorted list of YYYY-MM-DD (-1 when the list is empty). */
export function nearestDateIndex(dates: readonly string[], date: string): number {
    const target = dayNumber(date)
    let best = -1
    let gap = Infinity
    dates.forEach((d, i) => {
        const g = Math.abs(dayNumber(d) - target)
        if (g < gap) {
            gap = g
            best = i
        }
    })
    return best
}

/**
 * Position of a calendar day on a chart whose points are the sorted `days` (YYYY-MM-DD): the index of the day
 * itself, or a decimal between two indexes (2.5 = halfway between the third and the fourth point) when the day
 * falls between two sampled points. The interpolation is linear in calendar days, so the position stays true
 * to time when the points are not evenly spaced. Undefined outside the plotted range.
 */
export function datePosition(days: readonly string[], date: string): number | undefined {
    const n = days.length
    const t = dayNumber(date)
    if (n === 0 || !Number.isFinite(t) || t < dayNumber(days[0]!) || t > dayNumber(days[n - 1]!)) return undefined
    let i = 0
    while (i < n - 1 && dayNumber(days[i + 1]!) <= t) i++
    if (i === n - 1) return i
    const from = dayNumber(days[i]!)
    const to = dayNumber(days[i + 1]!)
    return to > from ? i + (t - from) / (to - from) : i
}

/**
 * Formatter of the value axis AND of the tooltip of a KPI chart: short ("1.2K", "€1.2K") while every tick keeps
 * its own label, so the axis stays narrow and the plot wide; the grouped number (2,060, €2,060) as soon as
 * two ticks would read the same. An amount whose currency code is not ISO 4217 keeps the full formatKpiValue.
 */
export function valueAxisFormatter(ticks: AxisTicks, format: KpiFormat, currency: string | null): (value: number) => string {
    if (format !== 'currency' || !currency) return axisFormatter(ticks)
    let compact: Intl.NumberFormat
    try {
        compact = numberFormat(`cc:${currency}`, () => new Intl.NumberFormat('en-US', { style: 'currency', currency, notation: 'compact', maximumFractionDigits: 2 }))
    } catch {
        return (v) => formatKpiValue(v, format, currency)
    }
    const labels = tickValues(ticks).map((v) => compact.format(v))
    if (new Set(labels).size === labels.length) return (v) => compact.format(v)
    const digits = Math.min(4, Math.max(0, Math.ceil(-Math.log10(ticks.step) - 1e-9)))
    const full = numberFormat(`cf:${currency}:${digits}`, () => new Intl.NumberFormat('en-US', { style: 'currency', currency, minimumFractionDigits: 0, maximumFractionDigits: digits }))
    return (v) => full.format(v)
}

// ─── Monitor reports ─────────────────────────────────────────────────────────

/** Only https links are opened from the page. */
export const isHttpsUrl = (url: string | null | undefined): url is string => typeof url === 'string' && url.startsWith('https://')
