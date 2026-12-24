// Weekly-analysis recommendations of a site (see the recommendations API of the
// server). Pure helpers, no Vue import: run with `npm test` (recommendations.test.ts).
// Business states mapped to the design system's Etiquette tones.
type Tone = 'succes' | 'alerte' | 'danger' | 'info' | 'neutre' | 'attenue'

export const RECOMMENDATION_KINDS = ['problem', 'action', 'opportunity'] as const
export type RecommendationKind = (typeof RECOMMENDATION_KINDS)[number]

export type RecommendationStatus = 'open' | 'measuring' | 'done' | 'dismissed'
export type Level = 'high' | 'medium' | 'low'

export interface Recommendation {
    id: number
    site_id: number
    site_alias: string
    kind: RecommendationKind
    facet: string | null
    title: string
    detail: string | null
    evidence: string | null
    impact: Level | null
    effort: Level | null
    status: RecommendationStatus
    status_changed_at: string | null
    first_seen_on: string
    last_seen_on: string
    source_run_id: string | null
    vikunja_task_id: number | null
    tascinx_item_id: string | null
    /** The card the recommendation is on, whichever board holds it. */
    card: RecommendationCard | null
    kanban_url: string | null
}

export type KanbanProvider = 'tascinx' | 'vikunja'

export interface RecommendationCard {
    provider: KanbanProvider
    id: string | number
    url: string | null
}

export interface WeekSummary {
    problems: Recommendation[]
    actions: Recommendation[]
    counts: {
        open_problems: number
        open_actions: number
        open_opportunities: number
        done_last_7_days: number
    }
    sites: {
        id: number
        name: string
        problems: number
        actions: number
        opportunities: number
        recommendations: Recommendation[]
    }[]
    last_run: { run_id: string; seen_on: string } | null
}

export const KIND_LABELS: Record<RecommendationKind, string> = {
    problem: 'Problem',
    action: 'Action',
    opportunity: 'Opportunity',
}

export const KIND_PLURAL_LABELS: Record<RecommendationKind, string> = {
    problem: 'Problems',
    action: 'Actions',
    opportunity: 'Opportunities',
}

export const IMPACT_LABELS: Record<Level, string> = {
    high: 'High impact',
    medium: 'Medium impact',
    low: 'Low impact',
}

export const EFFORT_LABELS: Record<Level, string> = {
    high: 'High effort',
    medium: 'Medium effort',
    low: 'Low effort',
}

/** A recommendation not seen again for more than this many days is flagged as stale. */
export const STALE_AFTER_DAYS = 8

// ─── Grouping ────────────────────────────────────────────────────────────────

export interface KindGroup {
    kind: RecommendationKind
    items: Recommendation[]
}

/** Groups by kind in the fixed order problem, action, opportunity; empty groups are left out. Input order is kept inside a group. */
export function groupByKind(items: Recommendation[]): KindGroup[] {
    return RECOMMENDATION_KINDS.map((kind) => ({ kind, items: items.filter((r) => r.kind === kind) })).filter(
        (g) => g.items.length > 0,
    )
}

/** Open items on one side, done and dismissed on the other. */
export function splitByStatus(items: Recommendation[]): { open: Recommendation[]; closed: Recommendation[] } {
    return {
        open: items.filter((r) => ['open', 'measuring'].includes(r.status)),
        closed: items.filter((r) => !['open', 'measuring'].includes(r.status)),
    }
}

// ─── Dates ───────────────────────────────────────────────────────────────────

const monthDay = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' })
const monthDayYear = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })

// `YYYY-MM-DD` is a calendar day: read it as UTC so the local zone never shifts it.
const utc = (date: string): Date => new Date(`${date.slice(0, 10)}T00:00:00Z`)

/** "Nov 2", or "Nov 2, 2025" when the year differs from the reference day's. */
function shortDay(date: string, today: string): string {
    const d = utc(date)
    return d.getUTCFullYear() === utc(today).getUTCFullYear() ? monthDay.format(d) : monthDayYear.format(d)
}

const daysBetween = (from: string, to: string): number => Math.round((utc(to).getTime() - utc(from).getTime()) / 86_400_000)

/** True when the last sighting is older than STALE_AFTER_DAYS compared with `today` (YYYY-MM-DD). */
export function isStale(rec: Pick<Recommendation, 'last_seen_on'>, today: string): boolean {
    return daysBetween(rec.last_seen_on, today) > STALE_AFTER_DAYS
}

/** "First seen Nov 2 · last seen Nov 9", or "Not seen since Nov 2" when the item went stale. */
export function seenSince(rec: Pick<Recommendation, 'first_seen_on' | 'last_seen_on'>, today: string): string {
    if (isStale(rec, today)) return `Not seen since ${shortDay(rec.last_seen_on, today)}`
    return `First seen ${shortDay(rec.first_seen_on, today)} · last seen ${shortDay(rec.last_seen_on, today)}`
}

/** Subtitle of the Week page: "Last analysis: Nov 9, 2026 · run 2026-w46". */
export function lastRunLabel(run: WeekSummary['last_run']): string {
    if (!run) return 'No analysis yet'
    return `Last analysis: ${monthDayYear.format(utc(run.seen_on))} · run ${run.run_id}`
}

// ─── Tones ───────────────────────────────────────────────────────────────────

// Sober on purpose: a high impact is a reason to look, not an error, so it takes
// the calm `info` tone; alerte and danger stay reserved for real faults. Medium
// is neutre, low is attenue. Effort and facet never carry a colour, only a word.

const IMPACT_TONES: Record<Level, Tone> = { high: 'info', medium: 'neutre', low: 'attenue' }

export const impactTone = (level: Level): Tone => IMPACT_TONES[level] ?? 'neutre'
export const EFFORT_TONE: Tone = 'attenue'

// One tone per kind, read with the dot: a problem is the amber one, an action the
// blue one, an opportunity the green one. Never danger: a recommendation is not a fault.
const KIND_TONES: Record<RecommendationKind, Tone> = { problem: 'alerte', action: 'info', opportunity: 'succes' }

export const kindTone = (kind: RecommendationKind): Tone => KIND_TONES[kind] ?? 'neutre'

// Done reads as an outcome (green dot), dismissed as set aside (hollow attenue ring).
export const statusTone = (status: RecommendationStatus): Tone => (status === 'done' ? 'succes' : 'attenue')
