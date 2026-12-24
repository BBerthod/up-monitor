<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { ref, computed } from 'vue'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'
import { Alerte, Bouton, EtatVide, Etiquette, Icone, Puce } from '../../../theme/src/vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import PageHeader from '@/Components/PageHeader.vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import ServerTabs from '@/Components/Servers/ServerTabs.vue'
import { mbToGb, timeAgoSeconds } from '@/lib/format'
import { serverState } from '@/lib/servers'
import { severityState, TONE_TEXT } from '@/lib/state'
import { buildXLabels, formatLoadTick, loadScale, metricScaleMax } from '@/lib/serverHistoryAxis'
import type { MetricKey } from '@/lib/serverHistoryAxis'

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

interface Thresholds {
    disk_warning: number
    disk_critical: number
    ram_warning: number
    ram_critical: number
    cpu_warning: number
    cpu_critical: number
    cpu_sustained_points: number
    load_cores: number | null
    load_warning: number
    load_critical: number
}

interface Server {
    id: number
    name: string
    dokploy_server_id: string | null
    is_active: boolean
    has_monitoring: boolean
    has_ingest_token: boolean
    thresholds: Thresholds
}

interface LatestMetric {
    cpu: number
    ram: number
    disk: number
    ram_used_mb: number
    ram_total_mb: number
    disk_used_gb: number
    disk_total_gb: number
    load_avg_1: number | null
    load_avg_5: number | null
    load_avg_15: number | null
    captured_at: string | null
}

interface HistoryPoint {
    t: string
    cpu: number
    ram: number
    disk: number
    load1: number | null
}

interface SiteRef {
    id: number
    primary_domain: string
}

interface RecentAlert {
    id: number
    severity: string
    title: string
    detected_at: string
    acknowledged_at: string | null
}

// ---------------------------------------------------------------------------
// Props
// ---------------------------------------------------------------------------

const props = defineProps<{
    server: Server
    latest: LatestMetric | null
    history: HistoryPoint[]
    sites: SiteRef[]
    insights?: TriageItemData[] | null
    recentAlerts: RecentAlert[]
    period: '24h' | '7d' | '30d'
}>()

useRealtimeUpdates({
    // Scoped to THIS server, and `history` is deliberately NOT refreshed: a
    // metric lands every five minutes, and each refresh used to re-transfer
    // the whole series. The gauges (`latest`) update live; the charts refresh
    // when the period selector triggers its own partial reload.
    serverId: props.server.id,
    onServerMetricReceived: ['server', 'latest', 'insights', 'recentAlerts'],
    onInsightChanged: ['insights', 'recentAlerts'],
})

// ---------------------------------------------------------------------------
// Flash: serverToken is outside the typed Flash interface, read directly
// ---------------------------------------------------------------------------

const page = usePage()
const serverToken = computed(() => (page.props as any).flash?.serverToken as string | undefined)

// ---------------------------------------------------------------------------
// State and hosted sites
// ---------------------------------------------------------------------------

const state = computed(() => serverState({ ...props.server, latest: props.latest }))
const subtitle = computed(() => {
    const count = props.sites.length
    return [
        count === 0 ? 'No site hosted' : `${count} ${count === 1 ? 'site' : 'sites'} hosted`,
        props.server.dokploy_server_id ? `Dokploy ${props.server.dokploy_server_id}` : '',
    ].filter(Boolean).join(' · ')
})

const SITES_SHOWN = 12
const allSites = ref(false)
const shownSites = computed(() => (allSites.value ? props.sites : props.sites.slice(0, SITES_SHOWN)))

// ---------------------------------------------------------------------------
// Delete dialog
// ---------------------------------------------------------------------------

const showDeleteDialog = ref(false)

const handleDelete = () => {
    router.delete(route('servers.destroy', props.server.id))
}

// ---------------------------------------------------------------------------
// Token UI
// ---------------------------------------------------------------------------

const tokenVisible = ref(false)
const tokenCopied = ref(false)
const rotatingToken = ref(false)

const copyToken = async () => {
    if (!serverToken.value) return
    await navigator.clipboard.writeText(serverToken.value)
    tokenCopied.value = true
    setTimeout(() => { tokenCopied.value = false }, 2000)
}

const maskToken = (token: string) => token.slice(0, 8) + '•'.repeat(20) + token.slice(-8)

const rotateToken = () => {
    rotatingToken.value = true
    router.post(route('servers.rotate-token', props.server.id), {}, {
        onFinish: () => { rotatingToken.value = false },
    })
}

// ---------------------------------------------------------------------------
// History chart
// ---------------------------------------------------------------------------

type Period = '30d' | '7d' | '24h'

// The period is resolved server-side: raw 5-minute points for 24h, hourly /
// 6-hourly SQL averages for 7d/30d. Switching only reloads the `history`
// prop instead of shipping 30 raw days and filtering in the browser.
const activePeriod = computed<Period>(() => props.period)

const periods: { label: string; value: Period }[] = [
    { label: '24h', value: '24h' },
    { label: '7d', value: '7d' },
    { label: '30d', value: '30d' },
]

const switchPeriod = (value: Period) => {
    if (value === props.period) return
    router.get(route('servers.show', props.server.id), { period: value }, {
        only: ['history', 'period'],
        preserveState: true,
        preserveScroll: true,
    })
}

const filteredHistory = computed<HistoryPoint[]>(() => props.history)

// ---------------------------------------------------------------------------
// SVG chart helpers
// ---------------------------------------------------------------------------

// The charts are drawn at their real width (1 user unit = 1 px, fixed height), so axis text keeps its
// 12 px size on a phone and on a wide screen. The card around each chart has 1 px borders and 20 px padding.
// Two charts per row once each keeps a readable width.
const { el: historyEl, width: historyW } = useMeasuredWidth(800)
const CHART_GAP = 12
const chartCols = computed(() => (historyW.value >= 860 ? 2 : 1))
const CARD_CHROME = 42
const VIEW_H = 180
const PAD_L = 40
const PAD_R = 10
const PAD_T = 12
const PAD_B = 28
const CHART_H = VIEW_H - PAD_T - PAD_B
const viewW = computed(() => Math.max(240, (historyW.value - CHART_GAP * (chartCols.value - 1)) / chartCols.value - CARD_CHROME))
const chartW = computed(() => viewW.value - PAD_L - PAD_R)

function buildChartData(points: HistoryPoint[], key: MetricKey): { x: number; y: number }[] {
    const valid = points.filter((p) => key !== 'load1' || p.load1 !== null)
    if (valid.length === 0) return []

    const timestamps = valid.map((p) => new Date(p.t).getTime())
    const values = valid.map((p) => (key === 'load1' ? (p.load1 as number) : p[key as 'cpu' | 'ram' | 'disk']))
    const minTs = Math.min(...timestamps)
    const maxTs = Math.max(...timestamps)
    const maxVal = metricScaleMax(key, values)

    return valid.map((_, i) => {
        const ts = timestamps[i]
        const val = values[i]
        const x = maxTs === minTs ? PAD_L + chartW.value / 2 : PAD_L + ((ts - minTs) / (maxTs - minTs)) * chartW.value
        const y = PAD_T + CHART_H - (val / maxVal) * CHART_H
        return { x, y }
    })
}

function smoothPath(pts: { x: number; y: number }[]): string {
    if (pts.length === 0) return ''
    if (pts.length === 1) return `M ${pts[0].x.toFixed(1)},${pts[0].y.toFixed(1)}`
    let d = `M ${pts[0].x.toFixed(1)},${pts[0].y.toFixed(1)}`
    for (let i = 1; i < pts.length; i++) {
        const cp = (pts[i - 1].x + pts[i].x) / 2
        d += ` C ${cp.toFixed(1)},${pts[i - 1].y.toFixed(1)} ${cp.toFixed(1)},${pts[i].y.toFixed(1)} ${pts[i].x.toFixed(1)},${pts[i].y.toFixed(1)}`
    }
    return d
}

function areaPath(pts: { x: number; y: number }[]): string {
    if (pts.length === 0) return ''
    const bottom = PAD_T + CHART_H
    const curve = smoothPath(pts)
    return `${curve} L ${pts[pts.length - 1].x.toFixed(1)},${bottom} L ${pts[0].x.toFixed(1)},${bottom} Z`
}

const xLabels = computed(() => buildXLabels(
    filteredHistory.value.map((p) => new Date(p.t).getTime()),
    activePeriod.value,
    chartW.value,
    PAD_L,
))

interface HistoryChart {
    key: MetricKey
    title: string
    color: string
    warning: number | null
    critical: number | null
    scaleMax: number
    gridValues: number[]
    yTicks: { value: number; label: string }[]
}

const PERCENT_TICKS = [0, 50, 100].map((value) => ({ value, label: `${value}%` }))

const charts = computed<HistoryChart[]>(() => {
    const t = props.server.thresholds
    const list: HistoryChart[] = [
        { key: 'cpu', title: 'CPU', color: 'var(--teinte-or)', warning: t.cpu_warning, critical: t.cpu_critical, scaleMax: 100, gridValues: [25, 50, 75, 100], yTicks: PERCENT_TICKS },
        { key: 'ram', title: 'RAM', color: 'var(--teinte-lilas)', warning: t.ram_warning, critical: t.ram_critical, scaleMax: 100, gridValues: [25, 50, 75, 100], yTicks: PERCENT_TICKS },
        { key: 'disk', title: 'Disk', color: 'var(--teinte-ciel)', warning: t.disk_warning, critical: t.disk_critical, scaleMax: 100, gridValues: [25, 50, 75, 100], yTicks: PERCENT_TICKS },
    ]
    if (props.history.some((p) => p.load1 !== null)) {
        const scale = loadScale(props.history.flatMap((p) => (p.load1 === null ? [] : [p.load1])))
        list.push({
            key: 'load1',
            title: 'Load average, 1 min',
            color: 'var(--teinte-sauge)',
            warning: null,
            critical: null,
            scaleMax: scale.max,
            gridValues: scale.ticks.filter((tick) => tick > 0),
            yTicks: scale.ticks.map((value) => ({ value, label: formatLoadTick(value) })),
        })
    }
    return list
})

function thresholdY(value: number, max = 100): number {
    return PAD_T + CHART_H - (value / max) * CHART_H
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

// Global defaults merged with the overrides of this server.
const levels = computed(() => {
    const t = props.server.thresholds
    const cores = t.load_cores
    return [
        { name: 'CPU', warning: `${t.cpu_warning}%`, critical: `${t.cpu_critical}%`, note: `after ${t.cpu_sustained_points} readings in a row` },
        { name: 'RAM', warning: `${t.ram_warning}%`, critical: `${t.ram_critical}%` },
        { name: 'Disk', warning: `${t.disk_warning}%`, critical: `${t.disk_critical}%` },
        cores
            ? { name: 'Load per core', warning: String(t.load_warning), critical: String(t.load_critical), note: `${cores} ${cores === 1 ? 'core' : 'cores'}` }
            : { name: 'Load per core', note: 'Not watched: set the number of cores first' },
    ]
})

function alertDate(iso: string): string {
    return new Date(iso).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false })
}

function alertDuration(alert: RecentAlert): string {
    const end = alert.acknowledged_at ? new Date(alert.acknowledged_at).getTime() : Date.now()
    const minutes = Math.max(0, Math.floor((end - new Date(alert.detected_at).getTime()) / 60000))
    const hours = Math.floor(minutes / 60)
    if (hours >= 24) return `${Math.floor(hours / 24)} d ${hours % 24} h`
    return hours > 0 ? `${hours} h` : `${minutes} min`
}
</script>

<template>
    <Head :title="server.name" />

    <div class="space-y-8">
        <!-- Header -->
        <PageHeader :title="server.name" :description="subtitle">
            <template #actions>
                <Bouton :href="route('servers.edit', server.id)">
                    <template #icone-avant>
                        <Icone nom="modifier" taille="sm" />
                    </template>
                    Edit
                </Bouton>
                <Bouton variante="danger" @click="showDeleteDialog = true">
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Delete
                </Bouton>
            </template>
        </PageHeader>

        <ServerTabs :server-id="server.id" current="overview" />

        <!-- Current metrics gauges -->
        <div v-if="latest" class="p-5 carte space-y-5">
            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                <StateDot :tone="state.tone" :label="state.label" decorative />
                <h2 class="text-base font-medium" :class="state.tone === 'danger' || state.tone === 'warning' ? TONE_TEXT[state.tone] : 'text-[var(--texte)]'">{{ state.label }}</h2>
                <span class="ml-auto text-sm tabular-nums text-[var(--doux)]">Measured {{ timeAgoSeconds(latest.captured_at) }}</span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-6">
                <MetricGauge
                    label="CPU"
                    :percent="latest.cpu"
                    :warning="server.thresholds.cpu_warning"
                    :critical="server.thresholds.cpu_critical"
                />
                <MetricGauge
                    label="RAM"
                    :percent="latest.ram"
                    :warning="server.thresholds.ram_warning"
                    :critical="server.thresholds.ram_critical"
                    :detail="`${mbToGb(latest.ram_used_mb)} of ${mbToGb(latest.ram_total_mb)} GB`"
                />
                <MetricGauge
                    label="Disk"
                    :percent="latest.disk"
                    :warning="server.thresholds.disk_warning"
                    :critical="server.thresholds.disk_critical"
                    :detail="`${latest.disk_used_gb} of ${latest.disk_total_gb} GB`"
                />
            </div>

            <!-- Load average -->
            <dl v-if="latest.load_avg_1 !== null" class="flex flex-wrap items-baseline gap-x-4 gap-y-1 border-t sm:gap-x-6 border-[var(--bord)] pt-3 text-sm">
                <dt class="text-[var(--doux)] max-sm:w-full">Load average</dt>
                <dd v-for="load in [
                    { span: '1 min', value: latest.load_avg_1 },
                    { span: '5 min', value: latest.load_avg_5 },
                    { span: '15 min', value: latest.load_avg_15 },
                ]" :key="load.span" class="tabular-nums">
                    {{ load.value?.toFixed(2) ?? '—' }} <span class="text-xs text-[var(--doux)]">{{ load.span }}</span>
                </dd>
            </dl>
        </div>

        <!-- No metrics yet -->
        <div
            v-else-if="server.has_monitoring"
            class="carte"
        >
            <EtatVide titre="Waiting for the first measures" texte="The agent is configured. Figures appear here with its first report.">
                <template #icone><Icone nom="horloge" /></template>
            </EtatVide>
        </div>
        <!-- No agent configured: without this branch a fresh server showed no
             metrics section at all, with nothing explaining why. -->
        <div v-else class="carte">
            <EtatVide
                titre="No monitoring agent configured"
                texte="Generate an ingest token below and install the agent on this server to start collecting CPU, RAM and disk metrics."
            >
                <template #icone><Icone nom="serveur" /></template>
            </EtatVide>
        </div>

        <!-- Open alerts (hidden when empty) -->
        <ContextualInsights
            :items="props.insights ?? []"
            title="Open alerts"
            storage-key="ctx-insights.servers"
            @changed="router.reload({ only: ['insights', 'recentAlerts'] })"
        />

        <!-- History charts.
             The wrapper is NOT gated on history.length: the period is resolved
             server-side now, so an empty window (a server that stopped
             reporting more than 24 h ago, say) would otherwise hide the period
             selector itself and leave no way to widen the range. -->
        <div v-if="server.has_monitoring || history.length > 0" ref="historyEl" class="space-y-3">
            <!-- Period selector -->
            <div class="surface-pleine flex items-center justify-between px-4 py-2.5">
                <h2 class="text-base font-medium">History</h2>
                <div class="flex gap-1">
                    <Puce
                        v-for="p in periods"
                        :key="p.value"
                        :presse="activePeriod === p.value"
                        @click="switchPeriod(p.value)"
                    >
                        {{ p.label }}
                    </Puce>
                </div>
            </div>

            <!-- Empty window: the selector above stays reachable so the user
                 can widen the range instead of facing a blank section. -->
            <div v-if="history.length === 0" class="carte">
                <EtatVide
                    :titre="`No metrics in the last ${activePeriod === '24h' ? '24 hours' : activePeriod === '7d' ? '7 days' : '30 days'}.`"
                    :texte="activePeriod !== '30d' ? 'Try a wider period.' : undefined"
                />
            </div>

            <!-- One card per metric: CPU, RAM, Disk and (when reported) Load avg. -->
            <div v-if="history.length > 0" class="grid gap-3" :class="chartCols === 2 ? 'grid-cols-2' : ''">
            <div v-for="chart in charts" :key="chart.key" class="min-w-0 p-5 carte">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-sm font-medium">
                        {{ chart.title }}
                    </span>
                    <div v-if="chart.warning !== null && chart.critical !== null" class="flex items-center gap-3">
                        <span class="flex items-center gap-1 text-xs text-[var(--alerte)]">
                            <span class="inline-block w-4 h-px border-t-2 border-dashed border-[var(--etat-avert)]"></span>
                            warning {{ chart.warning }}%
                        </span>
                        <span class="flex items-center gap-1 text-xs text-[var(--danger)]">
                            <span class="inline-block w-4 h-px border-t-2 border-dashed border-[var(--etat-erreur)]"></span>
                            critical {{ chart.critical }}%
                        </span>
                    </div>
                </div>
                <svg
                    :viewBox="`0 0 ${viewW} ${VIEW_H}`"
                    :width="viewW"
                    :height="VIEW_H"
                    class="block max-w-full"
                    :data-chart="chart.key"
                >
                    <defs>
                        <linearGradient :id="`${chart.key}-grad`" x1="0%" y1="0%" x2="0%" y2="100%">
                            <stop offset="0%" :stop-color="chart.color" stop-opacity="0.25" />
                            <stop offset="100%" :stop-color="chart.color" stop-opacity="0" />
                        </linearGradient>
                    </defs>
                    <!-- Grid lines -->
                    <line v-for="v in chart.gridValues" :key="`${chart.key}-g-${v}`"
                        :x1="PAD_L" :x2="viewW - PAD_R"
                        :y1="thresholdY(v, chart.scaleMax)" :y2="thresholdY(v, chart.scaleMax)"
                        stroke="var(--bord-champ)" stroke-dasharray="2 4"
                    />
                    <!-- Y labels -->
                    <text v-for="tick in chart.yTicks" :key="`${chart.key}-y-${tick.value}`"
                        :x="PAD_L - 5" :y="thresholdY(tick.value, chart.scaleMax) + 4"
                        text-anchor="end" style="font-size: var(--taille-xs); fill: var(--faible)"
                    >{{ tick.label }}</text>
                    <!-- Threshold lines (warn / critical) -->
                    <template v-if="chart.warning !== null && chart.critical !== null">
                        <line
                            :x1="PAD_L" :x2="viewW - PAD_R"
                            :y1="thresholdY(chart.warning)" :y2="thresholdY(chart.warning)"
                            stroke="var(--etat-avert)" stroke-opacity="0.8" stroke-width="1.5" stroke-dasharray="6 4"
                        />
                        <line
                            :x1="PAD_L" :x2="viewW - PAD_R"
                            :y1="thresholdY(chart.critical)" :y2="thresholdY(chart.critical)"
                            stroke="var(--etat-erreur)" stroke-opacity="0.8" stroke-width="1.5" stroke-dasharray="6 4"
                        />
                    </template>
                    <!-- Area + line -->
                    <path :d="areaPath(buildChartData(filteredHistory, chart.key))" :fill="`url(#${chart.key}-grad)`" />
                    <path :d="smoothPath(buildChartData(filteredHistory, chart.key))" :stroke="chart.color" stroke-width="1.5" fill="none" stroke-linecap="round" />
                    <!-- X labels -->
                    <text v-for="(lbl, i) in xLabels" :key="`${chart.key}-x-${i}`"
                        :x="lbl.x" :y="VIEW_H - 6"
                        :text-anchor="lbl.anchor" style="font-size: var(--taille-xs); fill: var(--faible)"
                    >{{ lbl.label }}</text>
                </svg>
            </div>
            </div>
        </div>

        <!-- Hosted sites -->
        <section v-if="sites.length > 0" class="p-5 carte" aria-labelledby="server-sites">
            <h2 id="server-sites" class="mb-3 text-base font-medium">Hosted sites <span class="ml-1 text-sm tabular-nums text-[var(--doux)]">{{ sites.length }}</span></h2>
            <ul class="grid gap-x-6 sm:grid-cols-2 lg:grid-cols-3">
                <li v-for="site in shownSites" :key="site.id" class="min-w-0">
                    <Link
                        :href="route('sites.show', site.id)"
                        class="flex min-h-9 items-center py-1 text-sm text-[var(--texte)] underline-offset-4 [overflow-wrap:anywhere] hover:underline max-sm:min-h-11"
                    >{{ site.primary_domain }}</Link>
                </li>
            </ul>
            <Bouton v-if="sites.length > SITES_SHOWN" variante="discret" taille="petit" class="-ml-3.5 mt-3" @click="allSites = !allSites">
                {{ allSites ? 'Show fewer' : `Show all ${sites.length} sites` }}
            </Bouton>
        </section>

        <!-- Alerts of the last 30 days -->
        <section class="carte p-5" aria-labelledby="server-alerts">
            <div class="mb-3 flex items-baseline justify-between gap-3">
                <h2 id="server-alerts" class="text-base font-medium">Past alerts</h2>
                <span class="text-sm text-[var(--doux)]">Last 30 days</span>
            </div>
            <p v-if="recentAlerts.length === 0" class="text-sm text-[var(--doux)]">No resource crossed its warning level.</p>
            <ul v-else class="divide-y divide-[var(--bord)]">
                <li v-for="alert in recentAlerts" :key="alert.id" class="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
                    <StateDot :tone="alert.acknowledged_at ? 'muted' : severityState(alert.severity).tone" :label="severityState(alert.severity).label" decorative class="mt-1.5" />
                    <div class="min-w-0">
                        <p class="text-sm font-medium leading-snug text-[var(--texte)] [overflow-wrap:anywhere]">{{ alert.title }}</p>
                        <p class="mt-1 text-[13px] text-[var(--doux)]">
                            <span class="font-medium" :class="alert.acknowledged_at ? '' : TONE_TEXT[severityState(alert.severity).tone]">{{ severityState(alert.severity).label }}</span>
                            · <time :datetime="alert.detected_at" class="inline-block">{{ alertDate(alert.detected_at) }}</time>
                            · <span class="inline-block">{{ alert.acknowledged_at ? `lasted ${alertDuration(alert)}` : `ongoing for ${alertDuration(alert)}` }}</span>
                        </p>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Agent token section -->
        <div class="p-5 carte space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-medium">Metrics agent token</h2>
                <Etiquette v-if="server.has_ingest_token" ton="succes">Configured</Etiquette>
                <Etiquette v-else ton="alerte">Not configured</Etiquette>
            </div>

            <!-- One-time token display after generate/rotate -->
            <Alerte
                v-if="serverToken"
                ton="alerte"
                titre="Copy this token — it will not be shown again"
            >
                <div class="flex items-center gap-2">
                    <code class="flex-1 text-sm font-mono text-[var(--texte)] bg-[var(--surface-2)] border border-[var(--bord)] px-3 py-2 rounded-controle overflow-x-auto whitespace-nowrap">
                        {{ tokenVisible ? serverToken : maskToken(serverToken) }}
                    </code>
                    <Bouton taille="petit" class="shrink-0" @click="tokenVisible = !tokenVisible">
                        {{ tokenVisible ? 'Hide' : 'Show' }}
                    </Bouton>
                    <Bouton taille="petit" class="shrink-0" @click="copyToken">
                        {{ tokenCopied ? 'Copied!' : 'Copy' }}
                    </Bouton>
                </div>

                <!-- Installation snippet -->
                <div class="mt-1 space-y-2">
                    <p class="text-xs text-[var(--doux)]">Install snippet — run on the monitored server:</p>
                    <pre class="text-xs font-mono text-[var(--doux)] bg-[var(--surface-2)] border border-[var(--bord)] rounded-controle p-3 overflow-x-auto whitespace-pre-wrap break-all">sudo bash /path/to/infra/server-agent/install.sh
# Then edit the config:
sudo editor /etc/up-server-agent.env
# Set:
UP_METRICS_URL=https://&lt;your-up-host&gt;/api/servers/metrics
UP_SERVER_TOKEN={{ serverToken }}</pre>
                </div>
            </Alerte>

            <!-- Existing token actions (token already set, no flash) -->
            <div v-else class="flex flex-wrap items-center gap-3">
                <Bouton
                    v-if="server.has_ingest_token"
                    :charge="rotatingToken"
                    @click="rotateToken"
                >
                    <template #icone-avant>
                        <Icone nom="actualiser" taille="sm" />
                    </template>
                    Regenerate token
                </Bouton>
                <Bouton
                    v-else
                    variante="primaire"
                    :charge="rotatingToken"
                    @click="rotateToken"
                >
                    Generate token
                </Bouton>
                <p class="text-sm text-[var(--doux)]">
                    {{ server.has_ingest_token ? 'Generate a new token to replace the current one.' : 'Generate a bearer token for the metrics agent.' }}
                </p>
            </div>
        </div>

        <!-- Thresholds (effective) -->
        <div class="p-5 carte">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <h2 class="text-base font-medium">Alert levels</h2>
                <Link :href="route('servers.edit', server.id)" class="text-sm text-[var(--accent)] underline-offset-4 hover:underline">Edit levels</Link>
            </div>
            <dl class="mt-3 grid grid-cols-1 gap-x-8 gap-y-4 sm:grid-cols-2 lg:grid-cols-4">
                <div v-for="level in levels" :key="level.name">
                    <dt class="text-sm text-[var(--doux)]">{{ level.name }}</dt>
                    <dd class="mt-0.5 text-sm tabular-nums">
                        <template v-if="level.warning">Warning {{ level.warning }}, critical {{ level.critical }}</template>
                        <span v-if="level.note" class="block text-xs text-[var(--doux)]">{{ level.note }}</span>
                    </dd>
                </div>
            </dl>
        </div>

    </div>

    <!-- Delete confirmation -->
    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Server"
        :message="`Are you sure you want to delete '${server.name}'? All metrics history will be deleted.`"
        confirm-label="Delete Server"
        variant="danger"
        @confirm="handleDelete"
    />
</template>
