<script setup lang="ts">
import { Carte, Etiquette, Icone, Variation } from '../../../theme/src/vue'
import { usePageTitle } from '@/Composables/usePageMeta'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import KpiTrendChart from '@/Components/Charts/KpiTrendChart.vue'
import TrendEventsLegend from '@/Components/Charts/TrendEventsLegend.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import SiteBand from '@/Components/Sites/SiteBand.vue'
import SiteContainersCard from '@/Components/Sites/SiteContainersCard.vue'
import SiteHeaderStats from '@/Components/Sites/SiteHeaderStats.vue'
import type { OpenAlertCounts } from '@/Components/Sites/SiteHeaderStats.vue'
import SiteMilestones from '@/Components/Sites/SiteMilestones.vue'
import SiteMonitorsCard from '@/Components/Sites/SiteMonitorsCard.vue'
import SiteRecommendations from '@/Components/Sites/SiteRecommendations.vue'
import SiteSearchCard from '@/Components/Sites/SiteSearchCard.vue'
import SiteServerCard from '@/Components/Sites/SiteServerCard.vue'
import ReportStatusBadge from '@/Components/ReportStatusBadge.vue'
import StateDot from '@/Components/StateDot.vue'
import { TONE_TEXT, incidentState, severityState, trackingState, etiquetteTon } from '@/lib/state'
import { hasTrend, isHttpsUrl, kpiFamilies, KPI_DAYS, runSearchClicks, searchClicksDetail } from '@/Types/kpiHistory'
import type { KpiHistory, MonitorReportRow, SearchClicksDay } from '@/Types/kpiHistory'
import type { Availability, InfrastructureData, SeoData, TimelineItem } from '@/Types/siteCockpit'
import type { SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'
import type { Recommendation } from '@/Types/recommendations'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'
import type { ContainerRow } from '@/Types/containers'
import { formatDateTime, formatDateTimeYear, formatDuration, formatNumber, timeAgo } from '@/lib/format'
import { domainLabel } from '@/lib/insightDomains'
import { shortenUrls } from '@/lib/urlBreaks'

// ─── Types ────────────────────────────────────────────────────────────────────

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

const props = defineProps<{
    site: Site
    cockpit: Cockpit | null
    insights: TriageItemData[]
    openAlertCounts: OpenAlertCounts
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
    // The channel is team-wide: only this site's monitors and server matter.
    monitorIds: () => props.cockpit?.availability.monitors.map((m) => m.id) ?? [],
    serverId: props.site.server?.id,
    onMonitorChecked: ['site', 'cockpit', 'insights', 'openAlertCounts', 'timeline'],
    onServerMetricReceived: props.site.server ? ['site', 'cockpit', 'insights', 'openAlertCounts', 'timeline'] : [],
    onInsightChanged: ['site', 'cockpit', 'insights', 'openAlertCounts', 'timeline'],
    onIncidentCreated: ['site', 'cockpit', 'insights', 'openAlertCounts', 'timeline'],
    onIncidentResolved: ['site', 'cockpit', 'insights', 'openAlertCounts', 'timeline'],
})

// ─── Derived ──────────────────────────────────────────────────────────────────

const availability = computed(() => props.cockpit?.availability ?? null)
const seo = computed(() => props.cockpit?.seo ?? null)
const infra = computed(() => props.cockpit?.infrastructure ?? null)

// Four cards reading "No data" say less than the line of the band that invites to add a monitor.
const hasKeyFigures = computed(() => (availability.value?.monitors.length ?? 0) > 0 || seo.value?.lighthouse?.seo != null)

// An incident is ongoing or resolved; an insight carries its own severity.
const timelineState = (item: TimelineItem) =>
    item.kind === 'incident' ? incidentState(item.resolved_at) : severityState(item.severity)

// Timeline sorted newest first (defensive: sort if backend sends unsorted)
const sortedTimeline = computed(() =>
    [...props.timeline].sort((a, b) => new Date(b.at).getTime() - new Date(a.at).getTime()),
)

const openAlertsPreview = computed(() => props.insights.slice(0, 5))

const alertMeta = (item: TriageItemData): string => [domainLabel(item.domain), timeAgo(item.detected_at)].filter(Boolean).join(' · ')

/** Time an incident lasted, or what it still is. */
function incidentSpan(item: TimelineItem): string {
    if (!item.resolved_at) return 'still open'
    return `lasted ${formatDuration((new Date(item.resolved_at).getTime() - new Date(item.at).getTime()) / 1000)}`
}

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

// Days covered by the curves, for the legend of their events. Null when no chart has anything to draw.
const kpiPeriod = computed(() => {
    if (!kpiFamilyList.value.some((f) => hasTrend(f.series))) return null
    const days = kpiFamilyList.value.flatMap((f) => f.series.flatMap((serie) => serie.points.map((point) => point.date))).sort()
    return days.length ? { from: days[0]!, to: days[days.length - 1]! } : null
})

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

        <SiteBand
            :site="site"
            :monitors="availability?.monitors ?? []"
            :critical-alerts="openAlertCounts.critical"
            :warnings="openAlertCounts.warning"
            :timeline="timeline"
        />

        <!-- ─── Open alerts ─────────────────────────────────────────────────── -->
        <Carte v-if="openAlertsPreview.length > 0" titre="Open alerts" class="min-w-0">
            <template #entete-droite>
                <Etiquette :ton="openAlertCounts.critical > 0 ? 'danger' : 'neutre'" class="tabular-nums">{{ openAlertCounts.total }}</Etiquette>
            </template>

            <ul class="m-0 list-none divide-y divide-[var(--bord)] p-0">
                <li v-for="item in openAlertsPreview" :key="item.id">
                    <Link :href="route('inbox.index', { alert: item.id })" class="group flex min-h-11 items-start gap-3 py-2.5">
                        <StateDot :tone="severityState(item.severity).tone" :label="severityState(item.severity).label" decorative class="mt-1.5" />
                        <span class="min-w-0 flex-1">
                            <span class="line-clamp-2 text-sm font-medium leading-snug text-[var(--texte)] [overflow-wrap:anywhere] group-hover:underline" :title="item.display_title ?? item.title">{{ shortenUrls(item.display_title ?? item.title ?? '') }}</span>
                            <span class="mt-0.5 block text-[13px] text-[var(--doux)]"><span class="font-medium" :class="TONE_TEXT[severityState(item.severity).tone]">{{ severityState(item.severity).label }}</span> · {{ alertMeta(item) }}</span>
                        </span>
                        <Icone nom="chevron-droite" taille="sm" class="mt-1 shrink-0 text-[var(--doux)]" />
                    </Link>
                </li>
            </ul>
            <p v-if="openAlertCounts.total > openAlertsPreview.length" class="m-0 border-t border-[var(--bord)] pt-3 text-sm">
                <Link :href="route('inbox.index', { site: site.id })" class="lien-discret">All {{ openAlertCounts.total }} alerts of this site</Link>
            </p>
        </Carte>

        <!-- ─── Key figures ─────────────────────────────────────────────────── -->
        <SiteHeaderStats
            v-if="hasKeyFigures"
            :uptime-30d="availability?.uptime_30d ?? null"
            :days="availability?.days ?? []"
            :response="availability?.response_24h ?? null"
            :seo-score="seo?.lighthouse?.seo ?? null"
            :incidents-30d="availability && availability.monitors.length > 0 ? availability.incidents_30d : null"
            :incidents-open="availability?.incidents_open ?? 0"
            :mttr-minutes="availability?.mttr_minutes ?? null"
        />

        <!-- Two columns until xl: three would squeeze the figures of the search and server cards. -->
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
            <SiteMonitorsCard :availability="availability" class="md:max-xl:col-span-2" />
            <SiteSearchCard :site-id="site.id" :seo="seo" />
            <SiteServerCard :server="site.server" :infra="infra" />
        </div>

        <SiteContainersCard :containers="containers" />

        <!-- ─── Trends: rolling KPI totals, one scale per chart ──────────── -->
        <Carte titre="Trends" class="min-w-0">
            <template v-if="kpiPeriod" #entete-droite>
                <SegmentedControl :options="kpiOptions" :model-value="kpiSelected" @update:model-value="setKpiDays" />
            </template>
            <p v-if="!kpiPeriod" class="m-0 text-sm text-[var(--doux)]">No curve yet. Search clicks, users and revenue appear here once two days of figures are recorded.</p>
            <p v-else class="m-0 mb-4 text-sm text-[var(--doux)]">Rolling totals recorded once a day, not per-day figures.</p>

            <div
                v-if="kpiPeriod"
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
            <TrendEventsLegend v-if="kpiPeriod" class="mt-6" :from="kpiPeriod.from" :to="kpiPeriod.to" :search-updates="searchUpdates" :milestones="confirmedMilestones" />
        </Carte>

        <!-- ─── Milestones: the intervention log ─────────────────────────── -->
        <SiteRecommendations :recommendations="recommendations ?? []" :kanban-enabled="kanbanEnabled ?? false" :kanban-provider="kanbanProvider ?? null" :agent-enabled="agentEnabled ?? false" />

        <SiteMilestones :site-id="site.id" :milestones="milestones ?? []" />

        <!-- ─── Monitor reports ──────────────────────────────────────────── -->
        <Carte titre="Monitor reports" class="min-w-0">
            <template #entete-droite>
                <Link :href="route('monitor-reports.index')" class="lien-discret text-sm font-normal">All reports</Link>
            </template>

            <p v-if="!monitorReports || monitorReports.length === 0" class="m-0 text-sm text-[var(--doux)]">
                No report mentions this site yet.
            </p>

            <ul v-else class="divide-y divide-border">
                <li
                    v-for="report in reportRows"
                    :key="report.id"
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0"
                >
                    <Link
                        :href="route('monitor-reports.show', report.id)"
                        class="w-44 shrink-0 text-sm tabular-nums text-[var(--texte)] hover:text-text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                    >
                        <time :datetime="report.run_at ?? undefined">{{ formatReportDate(report.run_at) }}</time>
                    </Link>

                    <!-- Fixed column so the counters start at the same x on every row. -->
                    <span class="block w-28 shrink-0">
                        <ReportStatusBadge :status="report.site_status" :verdict="report.verdict" />
                    </span>

                    <span v-if="report.site_counts" class="flex items-center gap-3 text-sm tabular-nums text-[var(--doux)] sm:w-40" title="Problems found on this site in this run">
                        <span class="sr-only">Problems found on this site in this run:</span>
                        <span :style="report.site_counts.crit > 0 ? { color: 'var(--danger)' } : undefined">{{ report.site_counts.crit }} critical</span>
                        <span :style="report.site_counts.high > 0 ? { color: 'var(--alerte)' } : undefined">{{ report.site_counts.high }} high</span>
                    </span>

                    <span v-if="report.clicks" class="flex items-baseline gap-x-2 text-sm tabular-nums text-[var(--doux)]" :title="report.clicks.detail || undefined">
                        <span>{{ formatNumber(report.clicks.total) }} search clicks<span class="sr-only"> over 28 days</span></span>
                        <Variation v-if="report.clicks.change !== null" :valeur="report.clicks.change" format="pourcent" locale="en-US" reference="vs the previous 28 days" />
                    </span>

                    <a
                        v-if="isHttpsUrl(report.artifact_url)"
                        :href="report.artifact_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="lien-discret text-sm sm:ml-auto"
                    >
                        Open report<span class="sr-only"> from {{ formatReportDate(report.run_at) }} (opens in a new tab)</span>
                    </a>
                </li>
            </ul>
        </Carte>

        <!-- ─── History: incidents and alerts, newest first ──────────────── -->
        <Carte id="timeline" titre="History" class="min-w-0">
            <template #entete-droite><span class="text-[13px] font-normal text-[var(--doux)]">30 d</span></template>

            <p v-if="sortedTimeline.length === 0" class="m-0 text-sm text-[var(--doux)]">No incident and no alert in the last 30 days.</p>

            <ul v-else class="m-0 list-none divide-y divide-[var(--bord)] p-0">
                <li v-for="(item, idx) in sortedTimeline" :key="idx" class="flex items-start gap-3 py-2.5">
                    <StateDot :tone="timelineState(item).tone" :label="timelineState(item).label" class="mt-1.5" />
                    <div class="flex min-w-0 flex-1 flex-col gap-x-6 sm:flex-row sm:items-baseline">
                        <div class="min-w-0 flex-1">
                            <component
                                :is="item.url ? Link : 'span'"
                                v-bind="item.url ? { href: item.url } : {}"
                                class="block text-sm text-[var(--texte)] [overflow-wrap:anywhere]"
                                :class="item.url ? 'hover:underline' : ''"
                            >{{ shortenUrls(item.title) }}</component>
                            <p class="m-0 text-[13px] text-[var(--doux)]">
                                <template v-if="item.kind === 'incident'">Incident, <span :class="item.resolved_at ? '' : 'font-medium text-[var(--danger)]'">{{ incidentSpan(item) }}</span></template>
                                <template v-else>{{ timelineState(item).label }} alert</template>
                            </p>
                        </div>
                        <time :datetime="item.at" class="shrink-0 text-[13px] tabular-nums text-[var(--doux)]">{{ formatDateTime(item.at) }}</time>
                    </div>
                </li>
            </ul>
        </Carte>

    </div>
</template>
