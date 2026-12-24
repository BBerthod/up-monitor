// Site milestones: the intervention log of a site (see SiteMilestoneResource).
// A milestone with `is_global` is a marker shared by every site of the team.

export const MILESTONE_CATEGORIES = [
    'content',
    'technical',
    'linking',
    'structure',
    'performance',
    'monetization',
    'migration',
    'google',
    'observation',
    'other',
] as const
export type MilestoneCategory = (typeof MILESTONE_CATEGORIES)[number]

export const MILESTONE_CATEGORY_LABELS: Record<MilestoneCategory, string> = {
    content: 'Content',
    technical: 'Technical',
    linking: 'Linking',
    structure: 'Structure',
    performance: 'Performance',
    monetization: 'Monetization',
    migration: 'Migration',
    google: 'Google',
    observation: 'Observation',
    other: 'Other',
}

export const MILESTONE_METRICS = ['clicks', 'impressions', 'ctr', 'position', 'indexing', 'revenue'] as const
export type MilestoneMetric = (typeof MILESTONE_METRICS)[number]

export const MILESTONE_METRIC_LABELS: Record<MilestoneMetric, string> = {
    clicks: 'Clicks',
    impressions: 'Impressions',
    ctr: 'CTR',
    position: 'Position',
    indexing: 'Indexing',
    revenue: 'Revenue',
}

export type MilestoneVerdict = 'clear' | 'weak' | 'none' | 'unreadable'

/** Measured before/after effect of a milestone; null on the milestone until computed. */
export interface MilestoneImpact {
    metric: MilestoneMetric
    before: number | null
    after: number | null
    /** Signed percent change; null when the verdict is `unreadable`. */
    delta_pct: number | null
    verdict: MilestoneVerdict
    computed_at: string
}

export interface ImpactSummary {
    text: string
    /** `muted` when the data is too thin to read, `secondary` otherwise: never an alert colour. */
    tone: 'secondary' | 'muted'
}

const VERDICT_TEXT: Record<MilestoneVerdict, string> = {
    clear: 'clear effect',
    weak: 'weak effect',
    none: 'no visible effect',
    unreadable: 'too little data to read',
}

const formatImpactValue = (metric: MilestoneMetric, value: number | null): string => {
    if (value === null) return 'n/a'
    switch (metric) {
        case 'ctr':
            // Stored as a 0-1 ratio.
            return `${(value * 100).toFixed(1)}%`
        case 'position':
            return value.toFixed(1)
        default:
            return Math.round(value).toLocaleString('en-US')
    }
}

/**
 * One line describing the measured effect, e.g. `Clicks: 120 → 180 (+50%) · clear effect`.
 * A verdict says how much a metric moved, not whether that is good, so the tone never signals alarm.
 */
export const impactSummary = (impact: MilestoneImpact): ImpactSummary => {
    const label = MILESTONE_METRIC_LABELS[impact.metric] ?? impact.metric
    const range = `${formatImpactValue(impact.metric, impact.before)} → ${formatImpactValue(impact.metric, impact.after)}`
    const verdict = VERDICT_TEXT[impact.verdict] ?? impact.verdict

    if (impact.verdict === 'unreadable' || impact.delta_pct === null) {
        return { text: `${label}: ${range} · ${VERDICT_TEXT.unreadable}`, tone: 'muted' }
    }

    const delta = impact.delta_pct.toLocaleString('en-US', { maximumFractionDigits: 1, signDisplay: 'exceptZero' })

    return { text: `${label}: ${range} (${delta}%) · ${verdict}`, tone: 'secondary' }
}

export interface SiteMilestone {
    id: number
    site_id: number | null
    is_global: boolean
    /** YYYY-MM-DD */
    occurred_on: string
    /** YYYY-MM-DD */
    ended_on: string | null
    category: MilestoneCategory
    title: string
    detail: string | null
    expected_metric: MilestoneMetric | null
    source: string | null
    confidence: string | null
    origin: 'manual' | 'deploy' | 'monitor' | 'import'
    status: 'confirmed' | 'proposed'
    impact: MilestoneImpact | null
}
