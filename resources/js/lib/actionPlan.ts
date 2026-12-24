export interface ActionItem {
    insight_id: number
    site: string
    type: string
    severity: string
    title: string
    action: string
    impact: number
    effort: number
    priority_score: number
}

export interface ActionPlanData {
    actions: ActionItem[]
    total_actionable: number
    generated_at: string | null
}

// Mirrors InsightType::label() for the types ActionPlanService lists.
const TYPE_LABELS: Record<string, string> = {
    striking_distance: 'Striking distance',
    content_decay: 'Content decay',
    revenue_at_risk: 'Revenue at risk',
    traffic_change: 'Traffic change',
    position_change: 'Position change',
    ctr_change: 'CTR change',
    perf_regression: 'Performance regression',
    affiliate_leak: 'Affiliate commission leak',
    affiliate_redirect_broken: 'Affiliate redirect broken',
}

export function actionTypeLabel(type: string): string {
    if (TYPE_LABELS[type]) return TYPE_LABELS[type]
    const words = type.replace(/_/g, ' ')
    return words.charAt(0).toUpperCase() + words.slice(1)
}

// The scale ActionPlanService scores effort on: 1 = minutes of work, 5 = several days.
const EFFORT_LABELS: Record<number, string> = {
    1: 'Minutes',
    2: 'About an hour',
    3: 'Half a day',
    4: 'A day or more',
    5: 'Several days',
}

export function effortLabel(effort: number): string {
    return EFFORT_LABELS[Math.min(5, Math.max(1, Math.round(effort)))]
}
