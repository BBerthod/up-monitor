<script setup lang="ts">
import { Etiquette, Icone, Variation } from '../../../theme/src/vue'
import { usePageTitle } from '@/Composables/usePageMeta'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { Bouton } from '../../../theme/src/vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import BackLink from '@/Components/BackLink.vue'
import KpiTrendChart from '@/Components/Charts/KpiTrendChart.vue'
import GlassCard from '@/Components/GlassCard.vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import SiteMilestones from '@/Components/Sites/SiteMilestones.vue'
import SiteRecommendations from '@/Components/Sites/SiteRecommendations.vue'
import ReportStatusBadge from '@/Components/ReportStatusBadge.vue'
import StateDot from '@/Components/StateDot.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { TONE_DOT, TONE_TEXT, containerState, healthScoreTone, incidentState, severityState, trackingState, etiquetteTon, uptimeTone } from '@/lib/state'
import { isHttpsUrl, kpiFamilies, KPI_DAYS, runSearchClicks, searchClicksDetail } from '@/Types/kpiHistory'
import type { KpiHistory, MonitorReportRow, SearchClicks, SearchClicksDay } from '@/Types/kpiHistory'
import type { SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'
import type { Recommendation } from '@/Types/recommendations'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import { formatMemMb, type ContainerRow } from '@/Types/containers'
import { formatDateTime, formatDateTimeYear, formatMs, formatNumber, timeAgo } from '@/lib/format'

// ─── Types ────────────────────────────────────────────────────────────────────

interface MonitorRef {
    id: number
    name: string
    type: string
    status: 'up' | 'down' | 'paused'
    uptime_30d: number | null
    response_ms: number | null
}

interface WarmingData {
    hit_ratio: number | null
    last_run_at: string | null
}

interface Availability {
    uptime_30d: number | null
    incidents_30d: number | null
    incidents_open: number | null
    mttr_minutes: number | null
    monitors: MonitorRef[]
    warming: WarmingData | null
}

interface SeoData {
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

interface InfrastructureData {
    server_metric: {
        cpu: number
        ram: number
        disk: number
        load_1: number | null
        captured_at: string | null
    } | null
    cohosted_sites: { id: number; name: string }[]
}

interface Cockpit {
    availability: Availability
    seo: SeoData
    infrastructure: InfrastructureData
}

interface HealthData {
    score: number
    trend?: 'up' | 'down' | 'stable' | null
}

interface ServerRef {
    id: number
    name: string
}

interface Site {
    id: number
    name: string
    domain: string
    locales: string[] | null
    tracking_status: 'tracked' | 'paused' | 'dropped'
    tracking_reason: string | null
    tracking_changed_at: string | null
    server: ServerRef | null
    is_up: boolean | null
    health: HealthData | null
}

interface TimelineItem {
    kind: 'incident' | 'insight'
    at: string
    title: string
    severity?: string | null
    resolved_at?: string | null
    url?: string | null
}

const props = defineProps<{
    site: Site
    cockpit: Cockpit | null
    insights: TriageItemData[]
    timeline: TimelineItem[]
    containers: (ContainerRow & { server_id: number })[]
    kpiHistory: KpiHistory
    kpiDays: number
    searchClicksDaily?: SearchClicksDay[]
    monitorReports: MonitorReportRow[]
    searchUpdates?: SearchUpdate[]
    milestones?: SiteMilestone[]
    recommendations?: Recommendation[]
    kanbanEnabled?: boolean
    kanbanProvider?: 'tascinx' | 'vikunja' | null
    agentEnabled?: boolean
}>()

// Only confirmed milestones are drawn on the curves; the proposed ones wait for a decision.
const confirmedMilestones = computed(() => (props.milestones ?? []).filter((m) => m.status === 'confirmed'))

// ─── Realtime ─────────────────────────────────────────────────────────────────
useRealtimeUpdates({
    onMonitorChecked: ['site', 'cockpit', 'insights', 'timeline'],
    onServerMetricReceived: ['site', 'cockpit', 'insights', 'timeline'],
    onInsightChanged: ['site', 'cockpit', 'insights', 'timeline'],
    onIncidentCreated: ['site', 'cockpit', 'insights', 'timeline'],
    onIncidentResolved: ['site', 'cockpit', 'insights', 'timeline'],
})

// ─── Derived ──────────────────────────────────────────────────────────────────

const siteStatus = computed<'up' | 'down' | 'paused'>(() => {
    if (props.site.is_up === null) return 'paused'
    return props.site.is_up ? 'up' : 'down'
})

const healthScore = computed(() => props.site.health?.score ?? null)

const healthBarWidth = computed(() => {
    if (healthScore.value == null) return '0%'
    return `${Math.max(0, Math.min(100, healthScore.value))}%`
})

const healthBarColor = computed(() => TONE_DOT[healthScoreTone(healthScore.value)])

const healthScoreColor = computed(() => TONE_TEXT[healthScoreTone(healthScore.value)])

const trendIcon = computed(() => {
    const t = props.site.health?.trend
    if (t === 'up') return '▲'
    if (t === 'down') return '▼'
    return null
})

const trendColor = computed(() => {
    const t = props.site.health?.trend
    if (t === 'up') return 'text-[var(--succes)]'
    if (t === 'down') return 'text-[var(--danger)]'
    return 'text-[var(--doux)]'
})

const availability = computed(() => props.cockpit?.availability ?? null)
const seo = computed(() => props.cockpit?.seo ?? null)
const infra = computed(() => props.cockpit?.infrastructure ?? null)

// An incident is ongoing or resolved; an insight carries its own severity.
const timelineState = (item: TimelineItem) =>
    item.kind === 'incident' ? incidentState(item.resolved_at) : severityState(item.severity)

function containerMemory(row: ContainerRow): string {
    const used = formatMemMb(row.mem_used_mb)
    return row.mem_limit_mb == null ? `${used} / no limit` : `${used} / ${formatMemMb(row.mem_limit_mb)}`
}

// Health word from state.ts; the raw run state only when it adds something (not running,
// not already the label). The raw health value is never shown ("none" means no healthcheck).
function containerDetail(row: ContainerRow): string {
    const label = containerState(row.status, row.state).label
    const run = row.state?.trim()
    return run && run !== 'running' && run.toLowerCase() !== label.toLowerCase() ? `${label} · ${run}` : label
}

const monitorsTotal = computed(() => availability.value?.monitors.length ?? 0)

const ttfbColor = computed(() => {
    const ms = seo.value?.ttfb_p75
    if (ms == null) return 'text-zinc-400'
    if (ms < 800) return 'text-[var(--succes)]'
    if (ms < 2000) return 'text-amber-400'
    return 'text-[var(--danger)]'
})

const monitorTypeColors: Record<string, string> = {
    http: 'bg-blue-500/15 text-blue-400 border-blue-500/20',
    ping: 'bg-violet-500/15 text-violet-400 border-violet-500/20',
    port: 'bg-amber-500/15 text-amber-400 border-amber-500/20',
    dns:  'bg-cyan-500/15 text-cyan-400 border-cyan-500/20',
}

// Timeline sorted newest first (defensive: sort if backend sends unsorted)
const sortedTimeline = computed(() =>
    [...props.timeline].sort((a, b) => new Date(b.at).getTime() - new Date(a.at).getTime()),
)

const insightStorageKey = computed(() => `ctx-insights.sites.${props.site.id}`)

// Lighthouse score colour — same 90/50 thresholds as LighthouseScores.vue
function lhColor(v: number | null | undefined): string {
    if (v == null) return 'var(--faible)'
    if (v >= 90) return 'var(--succes)'
    if (v >= 50) return 'var(--alerte)'
    return 'var(--danger)'
}

// Flat array of 4 scores for the inline mini-grid
const lhScores = computed(() => {
    const lh = seo.value?.lighthouse
    if (!lh) return null
    return [
        { label: 'Perf', value: lh.performance },
        { label: 'SEO',  value: lh.seo },
        { label: 'A11y', value: lh.accessibility },
        { label: 'BP',   value: lh.best_practices },
    ]
})

const siteUrl = computed(() => `https://${props.site.domain}`)

// ─── Trends (rolling KPI totals) ──────────────────────────────────────────────

const kpiOptions = KPI_DAYS.map(d => `${d}d`)
const kpiSelected = ref(`${props.kpiDays}d`)
const kpiLoading = ref(false)
watch(() => props.kpiDays, d => { kpiSelected.value = `${d}d` })

// Reload the curves, daily search clicks and Google updates for the same period.
function setKpiDays(option: string) {
    const days = parseInt(option, 10)
    if (days === props.kpiDays) return
    kpiSelected.value = option
    router.get(route('sites.show', props.site.id), { kpi_days: days }, {
        only: ['kpiHistory', 'kpiDays', 'searchClicksDaily', 'searchUpdates'],
        preserveState: true,
        preserveScroll: true,
        onStart: () => { kpiLoading.value = true },
        onFinish: () => { kpiLoading.value = false },
    })
}

const kpiFamilyList = computed(() => kpiFamilies(props.kpiHistory, props.searchClicksDaily))

// ─── Search clicks (Google + Bing, 28 days) ───────────────────────────────────

const searchClicks = computed(() => seo.value?.search_clicks ?? null)
const searchClicksDetailText = computed(() => searchClicksDetail(searchClicks.value?.google?.clicks, searchClicks.value?.bing?.clicks))
const searchClicksChange = computed(() => searchClicks.value?.change_pct ?? null)

// The 10 latest /monitor reports, with the search clicks of the run (older runs have none: `clicks` is null).
const reportRows = computed(() =>
    (props.monitorReports ?? []).slice(0, 10).map((report) => {
        const clicks = runSearchClicks(report.site_metrics)
        return { ...report, clicks: clicks && { ...clicks, detail: searchClicksDetail(clicks.google, clicks.bing) } }
    }),
)
// Four charts (revenue split over two currencies) read better as 2 x 2 than as 3 + 1.
const kpiColumns = computed(() => (kpiFamilyList.value.length === 4 ? 2 : 3))
const kpiGridClass = computed(() => (kpiColumns.value === 2 ? 'lg:grid-cols-2' : 'lg:grid-cols-3'))
// When a chart shows an engagement line, the charts of its row (grid at lg) keep room for it so they start level.
const kpiReserveEngagement = computed(() => {
    const row = kpiFamilyList.value.findIndex((f) => f.engagement != null)
    return kpiFamilyList.value.map((_, i) => row !== -1 && Math.floor(i / kpiColumns.value) === Math.floor(row / kpiColumns.value))
})

// ─── Monitor reports ──────────────────────────────────────────────────────────

const formatReportDate = (iso: string | null): string => formatDateTimeYear(iso, '—')

usePageTitle(() => props.site.name)
</script>

<template>
    <Head :title="site.name" />

    <div class="space-y-6">

        <!-- ─── Set-aside banner ────────────────────────────────────────────── -->
        <div
            v-if="site.tracking_status !== 'tracked'"
            role="status"
            class="flex flex-wrap items-center gap-x-3 gap-y-1 carte px-4 py-3 text-sm text-[var(--doux)]"
        >
            <Etiquette :ton="etiquetteTon(trackingState(site.tracking_status).tone)" point>{{ trackingState(site.tracking_status).label }}</Etiquette>
            <span>No longer collected or alerted on.</span>
            <span v-if="site.tracking_reason">{{ site.tracking_reason }}</span>
            <span v-if="site.tracking_changed_at" class="text-[var(--faible)]">Since {{ formatDateTimeYear(site.tracking_changed_at) }}</span>
        </div>

        <!-- ─── Header ──────────────────────────────────────────────────────── -->
        <div class="flex flex-col gap-4">
            <!-- Breadcrumb -->
            <BackLink :href="route('sites.index')" label="Sites" />

            <div class="carte flex flex-col sm:flex-row sm:items-start gap-4 p-4">
                <!-- Left: identity + health bar -->
                <div class="flex-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <StatusBadge v-if="site.tracking_status === 'tracked'" :status="siteStatus" size="md" />
                    </div>

                    <!-- Sub-line: domain + server + locales + monitor count -->
                    <div class="flex flex-wrap items-center gap-2 mt-1.5 text-sm text-[var(--doux)]">
                        <a
                            :href="siteUrl"
                            target="_blank"
                            rel="noopener"
                            class="font-mono text-[var(--doux)] hover:text-[var(--texte)] transition-colors"
                        >{{ site.domain }}</a>

                        <template v-if="site.server">
                            <span class="text-[var(--faible)]" aria-hidden="true">·</span>
                            <Link
                                :href="route('servers.show', site.server.id)"
                                class="hover:text-[var(--texte)] transition-colors"
                            >{{ site.server.name }}</Link>
                        </template>

                        <template v-if="site.locales && site.locales.length">
                            <span class="text-[var(--faible)]" aria-hidden="true">·</span>
                            <span>{{ site.locales.join(' / ') }}</span>
                        </template>

                        <template v-if="monitorsTotal > 0">
                            <span class="text-[var(--faible)]" aria-hidden="true">·</span>
                            <span>{{ monitorsTotal }} monitor{{ monitorsTotal === 1 ? '' : 's' }}</span>
                        </template>
                    </div>

                    <!-- Health score bar — visible only when both health object and score are present -->
                    <div v-if="site.health != null && healthScore != null" class="mt-3 flex items-center gap-3">
                        <div class="flex-1 h-1.5 rounded-full bg-[var(--bord)] overflow-hidden max-w-[220px]">
                            <div
                                class="h-full rounded-full transition-[width] duration-700 motion-reduce:transition-none"
                                :class="healthBarColor"
                                :style="{ width: healthBarWidth }"
                                role="progressbar"
                                :aria-valuenow="healthScore"
                                :aria-valuemin="0"
                                :aria-valuemax="100"
                                :aria-label="`Health score: ${healthScore}/100`"
                            />
                        </div>
                        <span :class="['text-sm font-semibold tabular-nums', healthScoreColor]">
                            {{ healthScore }}<span class="text-[var(--faible)]">/100</span>
                        </span>
                        <span v-if="trendIcon" :class="['text-xs font-bold', trendColor]" :aria-label="`Trend: ${site.health?.trend}`">
                            {{ trendIcon }}
                        </span>
                    </div>
                </div>

                <!-- Right: action buttons -->
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <a
                        :href="siteUrl"
                        target="_blank"
                        rel="noopener"
                        class="rk-bouton rk-bouton-secondaire rk-bouton-moyen"
                    >
                        Open site
                        <Icone nom="lien-externe" taille="sm" />
                    </a>
                    <Bouton :href="route('sites.keywords', site.id)" variante="secondaire">Keywords</Bouton>
                    <Bouton :href="route('sites.edit', site.id)" variante="primaire">
                        <template #icone-avant>
                            <Icone nom="modifier" taille="sm" />
                        </template>
                        Edit
                    </Bouton>
                </div>
            </div>
        </div>

        <!-- ─── Copilot insights (collapsible, hidden when empty) ─────────── -->
        <ContextualInsights
            :items="insights"
            :title="`Copilot — ${site.name}`"
            :storage-key="insightStorageKey"
        />

        <!-- ─── Cockpit columns (3-col grid) ──────────────────────────────── -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">

            <!-- ── AVAILABILITY ──────────────────────────────────────────── -->
            <GlassCard :padding="5" class="flex flex-col">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-zinc-400">Availability</h2>
                    <span class="text-xs text-zinc-600 uppercase tracking-wide">30d</span>
                </div>

                <div v-if="availability" class="flex-1 space-y-4">
                    <!-- Uptime big number -->
                    <div>
                        <div class="text-4xl font-bold tracking-tight tabular-nums" :class="TONE_TEXT[uptimeTone(availability.uptime_30d)]">
                            {{ availability.uptime_30d != null ? availability.uptime_30d.toFixed(2) + '%' : '—' }}
                        </div>
                        <div class="text-xs text-[var(--doux)] mt-0.5">Uptime (30d)</div>
                    </div>

                    <!-- Stats row -->
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <div class="text-xl font-bold tabular-nums" :class="(availability.incidents_open ?? 0) > 0 ? 'text-[var(--danger)]' : 'text-white'">
                                {{ availability.incidents_open ?? '—' }}
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">Open incidents</div>
                        </div>
                        <div>
                            <div class="text-xl font-bold text-white tabular-nums">
                                {{ availability.incidents_30d ?? '—' }}
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">Incidents (30d)</div>
                        </div>
                        <div class="col-span-2">
                            <div class="text-xl font-bold text-white tabular-nums">
                                {{ availability.mttr_minutes != null ? availability.mttr_minutes + ' min' : '—' }}
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">Avg. recovery (MTTR)</div>
                        </div>
                    </div>

                    <!-- Monitor list (compact) -->
                    <div v-if="availability.monitors.length > 0" class="space-y-1.5">
                        <div
                            v-for="m in availability.monitors"
                            :key="m.id"
                            class="flex items-center justify-between gap-2"
                        >
                            <div class="flex items-center gap-2 min-w-0">
                                <StatusBadge :status="m.status" :show-label="false" />
                                <Link
                                    :href="route('monitors.show', m.id)"
                                    class="text-xs text-zinc-300 hover:text-white truncate transition-colors"
                                >{{ m.name }}</Link>
                                <span
                                    v-if="m.type"
                                    class="shrink-0 px-1.5 py-0.5 rounded text-xs font-bold uppercase border"
                                    :class="monitorTypeColors[m.type] ?? monitorTypeColors.http"
                                >{{ m.type }}</span>
                            </div>
                            <span v-if="m.uptime_30d != null" class="text-xs font-mono text-[var(--doux)] shrink-0 tabular-nums">
                                {{ m.uptime_30d.toFixed(1) }}%
                            </span>
                        </div>
                    </div>

                    <!-- Cache warming -->
                    <div v-if="availability.warming" class="pt-2 border-t border-white/5">
                        <div class="flex items-center justify-between">
                            <span class="text-xs text-[var(--doux)]">Cache hit ratio</span>
                            <span class="text-xs font-mono text-[var(--succes)] tabular-nums">
                                {{ availability.warming.hit_ratio != null ? (availability.warming.hit_ratio * 100).toFixed(0) + '%' : '—' }}
                            </span>
                        </div>
                        <div v-if="availability.warming.last_run_at" class="text-xs text-zinc-700 mt-0.5">
                            last run {{ timeAgo(availability.warming.last_run_at) }}
                        </div>
                    </div>
                </div>

                <div v-else class="flex-1 flex items-center justify-center py-8">
                    <span class="text-sm text-zinc-600">No data yet</span>
                </div>

                <!-- Footer link -->
                <div class="mt-4 pt-4 border-t border-white/5">
                    <Link
                        :href="route('monitors.index')"
                        class="text-xs text-accent hover:underline transition-colors"
                    >
                        All monitors &rarr;
                    </Link>
                </div>
            </GlassCard>

            <!-- ── SEO & BUSINESS ─────────────────────────────────────────── -->
            <GlassCard :padding="5" class="flex flex-col">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-zinc-400">SEO &amp; Business</h2>
                    <span class="text-xs text-zinc-600 uppercase tracking-wide">28d</span>
                </div>

                <div v-if="seo" class="flex-1 space-y-4">
                    <!-- KPI row: search clicks (Google + Bing, with the split) + GA4 -->
                    <div class="grid grid-cols-3 gap-4">
                        <!-- Search clicks: the Google + Bing total, its evolution, the split underneath -->
                        <div class="col-span-2">
                            <div class="flex items-center gap-1 mb-1.5">
                                <span class="flex gap-0.5">
                                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span>
                                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>
                                    <span class="w-1.5 h-1.5 rounded-full bg-amber-400"></span>
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                </span>
                                <span class="w-1.5 h-1.5 rounded-full bg-[var(--graph-1)] inline-block ml-0.5"></span>
                            </div>
                            <div class="flex flex-wrap items-baseline gap-x-2">
                                <span class="text-lg font-bold text-[var(--texte)] tabular-nums">{{ formatNumber(searchClicks?.total) }}</span>
                                <Variation v-if="searchClicksChange !== null" :valeur="searchClicksChange" format="pourcent" locale="en-US" reference="vs the previous 28 days" class="text-xs font-semibold tabular-nums" />
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">Search clicks (Google + Bing)</div>
                            <div v-if="searchClicksDetailText" class="text-xs text-[var(--faible)] mt-0.5 tabular-nums">{{ searchClicksDetailText }}</div>
                        </div>

                        <!-- GA4 users -->
                        <div>
                            <div class="flex items-center gap-1 mb-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-orange-400"></span>
                            </div>
                            <div class="text-lg font-bold text-white tabular-nums">{{ formatNumber(seo.ga4?.users_28d) }}</div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">GA4 users</div>
                        </div>
                    </div>

                    <!-- Position + TTFB -->
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <div class="text-xl font-bold text-white tabular-nums">
                                {{ seo.position_avg != null ? seo.position_avg.toFixed(1) : '—' }}
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">Avg. position</div>
                        </div>
                        <div>
                            <div class="text-xl font-bold tabular-nums" :class="ttfbColor">
                                {{ formatMs(seo.ttfb_p75) }}
                            </div>
                            <div class="text-xs text-[var(--doux)] mt-0.5">TTFB p75</div>
                        </div>
                    </div>

                    <!-- Lighthouse mini scores — 4 inline score pills, no web vitals needed -->
                    <div class="pt-2 border-t border-white/5">
                        <div class="text-xs text-zinc-600 uppercase tracking-wider mb-2">Lighthouse</div>
                        <div v-if="lhScores" class="grid grid-cols-4 gap-1.5">
                            <div
                                v-for="s in lhScores"
                                :key="s.label"
                                class="flex flex-col items-center gap-1"
                            >
                                <span
                                    class="text-base font-bold font-mono tabular-nums leading-none"
                                    :style="{ color: lhColor(s.value) }"
                                >{{ s.value ?? '—' }}</span>
                                <span class="text-xs text-[var(--doux)] uppercase tracking-wide">{{ s.label }}</span>
                            </div>
                        </div>
                        <div v-else class="text-xs text-zinc-600">No Lighthouse data yet</div>
                        <div v-if="seo.lighthouse?.scored_at" class="mt-1.5 text-xs text-zinc-700">
                            {{ timeAgo(seo.lighthouse.scored_at) }}
                        </div>
                    </div>
                </div>

                <div v-else class="flex-1 flex items-center justify-center py-8">
                    <span class="text-sm text-zinc-600">No data yet</span>
                </div>

                <!-- Footer link -->
                <div class="mt-4 pt-4 border-t border-white/5">
                    <!-- Scoped KPI & Trends page: the previous target was a
                         "#kpi" anchor that exists nowhere, so the link
                         reloaded the page and scrolled nowhere. -->
                    <Link
                        :href="route('kpi-trends.index', { site: site.id })"
                        class="text-xs text-accent hover:underline transition-colors"
                    >
                        KPI details &rarr;
                    </Link>
                </div>
            </GlassCard>

            <!-- ── INFRASTRUCTURE ──────────────────────────────────────────── -->
            <GlassCard :padding="5" class="flex flex-col">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-zinc-400">Infrastructure</h2>
                    <span v-if="site.server" class="text-xs text-[var(--doux)]">{{ site.server.name }}</span>
                </div>

                <div v-if="infra" class="flex-1 space-y-4">
                    <!-- Metric gauges: CPU / RAM / Disk -->
                    <div v-if="infra.server_metric" class="space-y-3">
                        <MetricGauge
                            label="CPU"
                            :percent="infra.server_metric.cpu"
                            :warning="70"
                            :critical="90"
                        />
                        <MetricGauge
                            label="RAM"
                            :percent="infra.server_metric.ram"
                            :warning="80"
                            :critical="95"
                        />
                        <MetricGauge
                            label="Disk"
                            :percent="infra.server_metric.disk"
                            :warning="75"
                            :critical="90"
                        />

                        <!-- Load avg -->
                        <div v-if="infra.server_metric.load_1 != null" class="flex items-center justify-between text-xs pt-1">
                            <span class="text-[var(--doux)]">Load avg (1m)</span>
                            <span class="font-mono text-zinc-300 tabular-nums">{{ infra.server_metric.load_1.toFixed(2) }}</span>
                        </div>

                        <!-- Captured at -->
                        <div v-if="infra.server_metric.captured_at" class="text-xs text-zinc-700">
                            Updated {{ timeAgo(infra.server_metric.captured_at) }}
                        </div>
                    </div>

                    <div v-else class="py-4 text-center text-sm text-zinc-600">
                        No metrics received yet
                    </div>

                    <!-- Co-hosted sites -->
                    <div v-if="infra.cohosted_sites.length > 0" class="pt-2 border-t border-white/5">
                        <div class="text-xs text-zinc-600 uppercase tracking-wider mb-2">Also on this server</div>
                        <div class="flex flex-wrap gap-1.5">
                            <Link
                                v-for="s in infra.cohosted_sites"
                                :key="s.id"
                                :href="route('sites.show', s.id)"
                                class="puce-tactile text-xs px-2 py-0.5 rounded-md bg-white/5 text-zinc-400 border border-white/5 hover:bg-white/10 hover:text-zinc-200 transition-colors max-w-[120px]"
                                :title="s.name"
                            ><span class="truncate">{{ s.name }}</span></Link>
                        </div>
                    </div>
                </div>

                <div v-else class="flex-1 flex items-center justify-center py-8">
                    <span class="text-sm text-zinc-600">{{ site.server ? 'No metrics yet' : 'No server linked' }}</span>
                </div>

                <!-- Docker services serving this site (nothing when none is linked) -->
                <div v-if="containers.length > 0" class="mt-4 border-t border-white/5 pt-4">
                    <h3 class="mb-2 text-sm font-semibold text-texte">Containers</h3>
                    <ul class="m-0 flex list-none flex-col p-0">
                        <li v-for="row in containers" :key="row.id">
                            <Link
                                :href="route('servers.containers.show', { server: row.server_id, container: row.id })"
                                class="flex min-h-11 min-w-0 items-center gap-2.5 rounded-controle px-1 py-1.5 hover:bg-texte/5"
                            >
                                <StateDot
                                    :tone="containerState(row.status, row.state).tone"
                                    :label="`Status: ${containerState(row.status, row.state).label}`"
                                />
                                <span class="flex min-w-0 flex-1 flex-col">
                                    <span class="truncate font-mono text-[12.5px] text-texte">{{ row.name }}</span>
                                    <span class="truncate text-xs text-doux">{{ containerDetail(row) }}</span>
                                </span>
                                <span class="shrink-0 font-mono text-xs text-doux">{{ containerMemory(row) }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>

                <!-- Footer link (only when server linked) -->
                <div v-if="site.server" class="mt-4 pt-4 border-t border-white/5">
                    <Link
                        :href="route('servers.show', site.server.id)"
                        class="text-xs text-accent hover:underline transition-colors"
                    >
                        Server history &rarr;
                    </Link>
                </div>
            </GlassCard>
        </div>

        <!-- ─── Trends: rolling KPI totals, one scale per chart ──────────── -->
        <GlassCard :padding="5">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-text-primary">Trends</h2>
                    <p class="text-xs text-text-muted">Rolling totals recorded once a day, not per-day figures.</p>
                </div>
                <SegmentedControl :options="kpiOptions" :model-value="kpiSelected" @update:model-value="setKpiDays" />
            </div>

            <div
                class="grid grid-cols-1 gap-6 transition-opacity"
                :class="[kpiGridClass, kpiLoading ? 'opacity-60' : '']"
                :aria-busy="kpiLoading"
            >
                <KpiTrendChart
                    v-for="(family, i) in kpiFamilyList"
                    :key="family.id"
                    :label="family.title"
                    :note="family.note"
                    :sources="family.sources"
                    :format="family.format"
                    :series="family.series"
                    :days="kpiHistory?.days ?? kpiDays"
                    :engagement="family.engagement"
                    :reserve-engagement="kpiReserveEngagement[i]"
                    :milestones="confirmedMilestones"
                    :search-updates="searchUpdates"
                    :daily="family.daily"
                />
            </div>
        </GlassCard>

        <!-- ─── Milestones: the intervention log ─────────────────────────── -->
        <SiteRecommendations :recommendations="recommendations ?? []" :kanban-enabled="kanbanEnabled ?? false" :kanban-provider="kanbanProvider ?? null" :agent-enabled="agentEnabled ?? false" />

        <SiteMilestones :site-id="site.id" :milestones="milestones ?? []" />

        <!-- ─── Monitor reports ──────────────────────────────────────────── -->
        <GlassCard :padding="5">
            <div class="mb-4 flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-text-primary">Monitor reports</h2>
                    <p class="text-xs text-text-muted">Latest /monitor runs that mention this site. Counts are for this site only.</p>
                </div>
                <Link
                    :href="route('monitor-reports.index')"
                    class="text-xs text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                >
                    All reports &rarr;
                </Link>
            </div>

            <p v-if="!monitorReports || monitorReports.length === 0" class="py-6 text-center text-sm text-text-muted">
                No /monitor report mentions this site yet.
            </p>

            <ul v-else class="divide-y divide-border">
                <li
                    v-for="report in reportRows"
                    :key="report.id"
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0"
                >
                    <Link
                        :href="route('monitor-reports.show', report.id)"
                        class="w-44 shrink-0 font-mono text-xs tabular-nums text-text-secondary hover:text-text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                    >
                        <time :datetime="report.run_at ?? undefined">{{ formatReportDate(report.run_at) }}</time>
                    </Link>

                    <!-- Fixed column so the counters start at the same x on every row. -->
                    <span class="block w-28 shrink-0">
                        <ReportStatusBadge :status="report.site_status" :verdict="report.verdict" />
                    </span>

                    <span v-if="report.site_counts" class="flex items-center gap-3 font-mono text-xs tabular-nums text-text-secondary" title="Problems found on this site in this run">
                        <span class="sr-only">Problems found on this site in this run:</span>
                        <span :style="report.site_counts.crit > 0 ? { color: 'var(--danger)' } : undefined">crit {{ report.site_counts.crit }}</span>
                        <span :style="report.site_counts.high > 0 ? { color: 'var(--alerte)' } : undefined">high {{ report.site_counts.high }}</span>
                    </span>

                    <span v-if="report.clicks" class="flex items-baseline gap-x-2 font-mono text-xs tabular-nums text-text-secondary" :title="report.clicks.detail || undefined">
                        <span><span class="sr-only">Search clicks over 28 days: </span>clicks {{ formatNumber(report.clicks.total) }}</span>
                        <Variation v-if="report.clicks.change !== null" :valeur="report.clicks.change" format="pourcent" locale="en-US" reference="vs the previous 28 days" />
                    </span>

                    <a
                        v-if="isHttpsUrl(report.artifact_url)"
                        :href="report.artifact_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="ml-auto text-xs text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                    >
                        Open report<span class="sr-only"> from {{ formatReportDate(report.run_at) }} (opens in a new tab)</span> &rarr;
                    </a>
                </li>
            </ul>
        </GlassCard>

        <!-- ─── History & Incidents timeline ─────────────────────────────── -->
        <div id="timeline">
            <GlassCard :padding="5">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-sm font-semibold text-white">History &amp; Incidents</h2>
                    <span class="text-xs text-zinc-600 uppercase tracking-wide">30d</span>
                </div>

                <div v-if="sortedTimeline.length === 0" class="py-8 text-center text-sm text-zinc-600">
                    No incidents or insights in the last 30 days
                </div>

                <div v-else class="relative">
                    <!-- Vertical guide line -->
                    <div class="absolute left-[9px] top-2 bottom-2 w-px bg-white/5" aria-hidden="true" />

                    <ul class="space-y-0" role="list">
                        <li
                            v-for="(item, idx) in sortedTimeline"
                            :key="idx"
                            class="relative pl-7"
                        >
                            <!-- Timeline dot -->
                            <span class="absolute left-0 top-3 w-[18px] h-[18px] rounded-full flex items-center justify-center bg-survol">
                                <StateDot :tone="timelineState(item).tone" :label="timelineState(item).label" size="sm" />
                            </span>

                            <!-- Content row -->
                            <div class="flex items-start justify-between gap-3 py-2.5 border-b border-white/[0.03] last:border-0">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <!-- Kind badge -->
                                        <span
                                            class="shrink-0 text-xs font-bold uppercase px-1.5 py-0.5 rounded border"
                                            :class="item.kind === 'incident' ? 'bg-red-500/10 text-[var(--danger)] border-red-500/20' : 'bg-amber-500/10 text-amber-400 border-amber-500/20'"
                                        >{{ item.kind }}</span>
                                        <!-- Title -->
                                        <component
                                            :is="item.url ? Link : 'span'"
                                            v-bind="item.url ? { href: item.url } : {}"
                                            class="text-sm text-zinc-200 hover:text-white transition-colors truncate"
                                            :class="item.url ? 'hover:text-white' : ''"
                                        >{{ item.title }}</component>
                                    </div>
                                    <!-- Duration for incidents -->
                                    <div v-if="item.kind === 'incident'" class="text-xs text-zinc-600 mt-0.5">
                                        <span v-if="!item.resolved_at" class="text-[var(--danger)]">Ongoing</span>
                                        <span v-else>
                                            Resolved after {{ Math.round((new Date(item.resolved_at).getTime() - new Date(item.at).getTime()) / 60_000) }} min
                                        </span>
                                    </div>
                                </div>
                                <!-- Timestamp -->
                                <span class="shrink-0 text-xs text-zinc-600 tabular-nums">{{ formatDateTime(item.at) }}</span>
                            </div>
                        </li>
                    </ul>
                </div>
            </GlassCard>
        </div>

    </div>
</template>
