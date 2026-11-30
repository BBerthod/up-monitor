<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { ref, computed } from 'vue'
import { Bouton, Icone } from '../../../theme/src/vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import PageHeader from '@/Components/PageHeader.vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import SeverityBadge from '@/Components/SeverityBadge.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import ServerTabs from '@/Components/Servers/ServerTabs.vue'
import { mbToGb, timeAgoSeconds } from '@/lib/format'
import { activeState } from '@/lib/state'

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
    { label: '30d', value: '30d' },
    { label: '7d', value: '7d' },
    { label: '24h', value: '24h' },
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

const VIEW_W = 800
const VIEW_H = 180
const PAD_L = 40
const PAD_R = 10
const PAD_T = 12
const PAD_B = 28
const CHART_W = VIEW_W - PAD_L - PAD_R
const CHART_H = VIEW_H - PAD_T - PAD_B

type MetricKey = 'cpu' | 'ram' | 'disk' | 'load1'

function buildChartData(points: HistoryPoint[], key: MetricKey): { x: number; y: number }[] {
    const valid = points.filter((p) => key !== 'load1' || p.load1 !== null)
    if (valid.length === 0) return []

    const timestamps = valid.map((p) => new Date(p.t).getTime())
    const values = valid.map((p) => (key === 'load1' ? (p.load1 as number) : p[key as 'cpu' | 'ram' | 'disk']))
    const minTs = Math.min(...timestamps)
    const maxTs = Math.max(...timestamps)
    const maxVal = Math.max(...values, 0.01)

    return valid.map((_, i) => {
        const ts = timestamps[i]
        const val = values[i]
        const x = maxTs === minTs ? PAD_L + CHART_W / 2 : PAD_L + ((ts - minTs) / (maxTs - minTs)) * CHART_W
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

// x-axis labels for chart
const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

function xLabels(points: HistoryPoint[]): { x: number; label: string }[] {
    if (points.length === 0) return []
    const timestamps = points.map((p) => new Date(p.t).getTime())
    const minTs = Math.min(...timestamps)
    const maxTs = Math.max(...timestamps)
    const count = Math.min(6, points.length)
    const result: { x: number; label: string }[] = []
    for (let i = 0; i < count; i++) {
        const ratio = count > 1 ? i / (count - 1) : 0.5
        const ts = minTs + (maxTs - minTs) * ratio
        const d = new Date(ts)
        const label = activePeriod.value === '24h'
            ? `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
            : `${months[d.getMonth()]} ${d.getDate()}`
        result.push({ x: PAD_L + CHART_W * ratio, label })
    }
    return result
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function alertDate(iso: string): string {
    return new Date(iso).toLocaleString('en-US', { dateStyle: 'short', timeStyle: 'short' })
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
        <PageHeader :title="server.name" description="Server health & metrics overview">
            <template #actions>
                <Link
                    :href="route('servers.index')"
                    class="flex items-center gap-1.5 text-sm text-[var(--doux)] hover:text-white transition-colors px-3 py-2 rounded-lg hover:bg-white/5"
                >
                    <Icone nom="chevron-gauche" taille="sm" />
                    Servers
                </Link>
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

        <!-- Copilot contextual insights (hidden when empty) -->
        <ContextualInsights
            :items="props.insights ?? []"
            :title="`Copilot — ${server.name}`"
            storage-key="ctx-insights.servers"
            @changed="router.reload({ only: ['insights', 'recentAlerts'] })"
        />

        <section class="p-5 carte">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)]">Recent alerts</h2>
                <span class="text-xs text-zinc-600 font-mono">Last 30 days</span>
            </div>
            <p v-if="recentAlerts.length === 0" class="text-sm text-[var(--doux)]">No recent alerts.</p>
            <ul v-else class="divide-y divide-white/5 max-h-80 overflow-y-auto">
                <li v-for="alert in recentAlerts" :key="alert.id" class="py-3 first:pt-0 last:pb-0 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <SeverityBadge :severity="alert.severity" />
                        <span class="text-sm text-zinc-300">{{ alert.title }}</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--doux)] font-mono">
                        <span>Started: <time :datetime="alert.detected_at">{{ alertDate(alert.detected_at) }}</time></span>
                        <span v-if="alert.acknowledged_at">Ended: <time :datetime="alert.acknowledged_at">{{ alertDate(alert.acknowledged_at) }}</time></span>
                        <span v-else class="text-amber-400">ongoing</span>
                        <span>Duration: {{ alertDuration(alert) }}</span>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Status row -->
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-2 px-3 py-2 rounded-lg carte">
                <StateDot :tone="activeState(server.is_active).tone" :label="activeState(server.is_active).label" decorative />
                <span class="text-sm font-medium" :class="server.is_active ? 'text-zinc-300' : 'text-[var(--doux)]'">
                    {{ server.is_active ? 'Active' : 'Inactive' }}
                </span>
            </div>

            <div class="flex items-center gap-2 px-3 py-2 rounded-lg carte">
                <StateDot :tone="server.has_monitoring ? 'ok' : 'muted'" :label="server.has_monitoring ? 'Agent connected' : 'No agent'" decorative />
                <span class="text-sm font-medium" :class="server.has_monitoring ? 'text-zinc-300' : 'text-[var(--doux)]'">
                    {{ server.has_monitoring ? 'Agent connected' : 'No agent' }}
                </span>
            </div>

            <div v-if="latest?.captured_at" class="flex items-center gap-2 px-3 py-2 rounded-lg carte">
                <Icone nom="horloge" taille="xs" class="text-zinc-600" />
                <span class="text-sm text-[var(--doux)] font-mono">{{ timeAgoSeconds(latest.captured_at) }}</span>
            </div>

            <div v-if="server.dokploy_server_id" class="flex items-center gap-2 px-3 py-2 rounded-lg carte">
                <span class="text-xs text-zinc-600 font-mono">Dokploy:</span>
                <span class="text-sm font-mono text-[var(--doux)]">{{ server.dokploy_server_id }}</span>
            </div>
        </div>

        <!-- Current metrics gauges -->
        <div v-if="latest" class="p-5 carte space-y-5">
            <div class="flex items-center justify-between">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)]">Current metrics</h2>
                <span class="text-xs text-zinc-700 font-mono">{{ timeAgoSeconds(latest.captured_at) }}</span>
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
                    :detail="`${mbToGb(latest.ram_used_mb)}/${mbToGb(latest.ram_total_mb)} GB`"
                />
                <MetricGauge
                    label="Disk"
                    :percent="latest.disk"
                    :warning="server.thresholds.disk_warning"
                    :critical="server.thresholds.disk_critical"
                    :detail="`${latest.disk_used_gb}/${latest.disk_total_gb} GB`"
                />
            </div>

            <!-- Load average -->
            <div v-if="latest.load_avg_1 !== null" class="flex items-center justify-between pt-1 text-xs border-t border-white/5">
                <span class="text-[var(--doux)] uppercase tracking-wider text-xs font-semibold">Load avg (1/5/15 min)</span>
                <span class="font-mono text-zinc-300">
                    {{ latest.load_avg_1?.toFixed(2) }}
                    <span class="text-zinc-600">·</span>
                    {{ latest.load_avg_5?.toFixed(2) }}
                    <span class="text-zinc-600">·</span>
                    {{ latest.load_avg_15?.toFixed(2) }}
                </span>
            </div>
        </div>

        <!-- No metrics yet -->
        <div
            v-else-if="server.has_monitoring"
            class="p-8 carte text-center text-[var(--doux)]"
        >
            Waiting for first metrics…
        </div>
        <!-- No agent configured: without this branch a fresh server showed no
             metrics section at all, with nothing explaining why. -->
        <div
            v-else
            class="p-8 carte text-center"
        >
            <p class="text-zinc-400 font-medium">No monitoring agent configured</p>
            <p class="text-[var(--doux)] text-sm mt-1">
                Generate an ingest token below and install the agent on this server to start collecting CPU, RAM and disk metrics.
            </p>
        </div>


        <!-- History charts.
             The wrapper is NOT gated on history.length: the period is resolved
             server-side now, so an empty window (a server that stopped
             reporting more than 24 h ago, say) would otherwise hide the period
             selector itself and leave no way to widen the range. -->
        <div v-if="server.has_monitoring || history.length > 0" class="space-y-4">
            <!-- Period selector -->
            <div class="surface-pleine flex items-center justify-between px-4 py-2.5">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)]">History</h2>
                <div class="flex gap-1">
                    <button
                        v-for="p in periods"
                        :key="p.value"
                        @click="switchPeriod(p.value)"
                        :class="[
                            'puce-tactile px-3 py-1.5 text-xs font-medium rounded border transition-colors',
                            activePeriod === p.value
                                ? 'bg-accent-fond text-accent border-accent-trait/40'
                                : 'bg-white/5 text-zinc-400 border-white/10 hover:bg-white/10 hover:text-white',
                        ]"
                    >
                        {{ p.label }}
                    </button>
                </div>
            </div>

            <!-- Empty window: the selector above stays reachable so the user
                 can widen the range instead of facing a blank section. -->
            <div
                v-if="history.length === 0"
                class="p-8 carte text-center text-[var(--doux)]"
            >
                No metrics in the last {{ activePeriod === '24h' ? '24 hours' : activePeriod === '7d' ? '7 days' : '30 days' }}.
                <span v-if="activePeriod !== '30d'">Try a wider period.</span>
            </div>

            <!-- CPU chart -->
            <div v-if="history.length > 0" class="p-5 carte">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-xs font-semibold text-blue-400 uppercase tracking-wider">CPU %</span>
                    <div class="flex items-center gap-3">
                        <span class="flex items-center gap-1 text-xs text-amber-400/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-amber-400/50"></span>
                            warn {{ server.thresholds.cpu_warning }}%
                        </span>
                        <span class="flex items-center gap-1 text-xs text-[var(--danger)]/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-red-400/50"></span>
                            crit {{ server.thresholds.cpu_critical }}%
                        </span>
                    </div>
                </div>
                <template v-if="filteredHistory.length > 0">
                    <svg :viewBox="`0 0 ${VIEW_W} ${VIEW_H}`" class="w-full h-auto">
                        <defs>
                            <linearGradient id="cpu-grad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="var(--categorie-3)" stop-opacity="0.25" />
                                <stop offset="100%" stop-color="var(--categorie-3)" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <!-- Grid lines -->
                        <line v-for="v in [25, 50, 75, 100]" :key="`cpu-g-${v}`"
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (v / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (v / 100) * CHART_H"
                            stroke="var(--texte)" stroke-opacity="0.08" stroke-dasharray="3 3"
                        />
                        <!-- Y labels -->
                        <text v-for="v in [0, 50, 100]" :key="`cpu-y-${v}`"
                            :x="PAD_L - 5" :y="PAD_T + CHART_H - (v / 100) * CHART_H + 4"
                            text-anchor="end" style="font-size: 10px; fill: var(--faible)"
                        >{{ v }}%</text>
                        <!-- Threshold lines (warn / critical) - only within chart range -->
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.cpu_warning / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.cpu_warning / 100) * CHART_H"
                            stroke="var(--etat-avert)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.cpu_critical / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.cpu_critical / 100) * CHART_H"
                            stroke="var(--etat-erreur)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <!-- Area + line -->
                        <path :d="areaPath(buildChartData(filteredHistory, 'cpu'))" fill="url(#cpu-grad)" />
                        <path :d="smoothPath(buildChartData(filteredHistory, 'cpu'))" stroke="var(--categorie-3)" stroke-width="1.5" fill="none" stroke-linecap="round" />
                        <!-- X labels -->
                        <text v-for="(lbl, i) in xLabels(filteredHistory)" :key="`cpu-x-${i}`"
                            :x="lbl.x" :y="VIEW_H - 6"
                            text-anchor="middle" style="font-size: 10px; fill: var(--faible)"
                        >{{ lbl.label }}</text>
                    </svg>
                </template>
                <div v-else class="flex items-center justify-center h-20 text-xs text-zinc-700">No data for this period</div>
            </div>

            <!-- RAM chart -->
            <div v-if="history.length > 0" class="p-5 carte">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-xs font-semibold text-purple-400 uppercase tracking-wider">RAM %</span>
                    <div class="flex items-center gap-3">
                        <span class="flex items-center gap-1 text-xs text-amber-400/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-amber-400/50"></span>
                            warn {{ server.thresholds.ram_warning }}%
                        </span>
                        <span class="flex items-center gap-1 text-xs text-[var(--danger)]/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-red-400/50"></span>
                            crit {{ server.thresholds.ram_critical }}%
                        </span>
                    </div>
                </div>
                <template v-if="filteredHistory.length > 0">
                    <svg :viewBox="`0 0 ${VIEW_W} ${VIEW_H}`" class="w-full h-auto">
                        <defs>
                            <linearGradient id="ram-grad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="var(--categorie-4)" stop-opacity="0.25" />
                                <stop offset="100%" stop-color="var(--categorie-4)" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <line v-for="v in [25, 50, 75, 100]" :key="`ram-g-${v}`"
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (v / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (v / 100) * CHART_H"
                            stroke="var(--texte)" stroke-opacity="0.08" stroke-dasharray="3 3"
                        />
                        <text v-for="v in [0, 50, 100]" :key="`ram-y-${v}`"
                            :x="PAD_L - 5" :y="PAD_T + CHART_H - (v / 100) * CHART_H + 4"
                            text-anchor="end" style="font-size: 10px; fill: var(--faible)"
                        >{{ v }}%</text>
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.ram_warning / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.ram_warning / 100) * CHART_H"
                            stroke="var(--etat-avert)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.ram_critical / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.ram_critical / 100) * CHART_H"
                            stroke="var(--etat-erreur)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <path :d="areaPath(buildChartData(filteredHistory, 'ram'))" fill="url(#ram-grad)" />
                        <path :d="smoothPath(buildChartData(filteredHistory, 'ram'))" stroke="var(--categorie-4)" stroke-width="1.5" fill="none" stroke-linecap="round" />
                        <text v-for="(lbl, i) in xLabels(filteredHistory)" :key="`ram-x-${i}`"
                            :x="lbl.x" :y="VIEW_H - 6"
                            text-anchor="middle" style="font-size: 10px; fill: var(--faible)"
                        >{{ lbl.label }}</text>
                    </svg>
                </template>
                <div v-else class="flex items-center justify-center h-20 text-xs text-zinc-700">No data for this period</div>
            </div>

            <!-- Disk chart -->
            <div v-if="history.length > 0" class="p-5 carte">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-xs font-semibold text-amber-400 uppercase tracking-wider">Disk %</span>
                    <div class="flex items-center gap-3">
                        <span class="flex items-center gap-1 text-xs text-amber-400/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-amber-400/50"></span>
                            warn {{ server.thresholds.disk_warning }}%
                        </span>
                        <span class="flex items-center gap-1 text-xs text-[var(--danger)]/70">
                            <span class="inline-block w-4 h-px border-t border-dashed border-red-400/50"></span>
                            crit {{ server.thresholds.disk_critical }}%
                        </span>
                    </div>
                </div>
                <template v-if="filteredHistory.length > 0">
                    <svg :viewBox="`0 0 ${VIEW_W} ${VIEW_H}`" class="w-full h-auto">
                        <defs>
                            <linearGradient id="disk-grad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="var(--etat-avert)" stop-opacity="0.2" />
                                <stop offset="100%" stop-color="var(--etat-avert)" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <line v-for="v in [25, 50, 75, 100]" :key="`disk-g-${v}`"
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (v / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (v / 100) * CHART_H"
                            stroke="var(--texte)" stroke-opacity="0.08" stroke-dasharray="3 3"
                        />
                        <text v-for="v in [0, 50, 100]" :key="`disk-y-${v}`"
                            :x="PAD_L - 5" :y="PAD_T + CHART_H - (v / 100) * CHART_H + 4"
                            text-anchor="end" style="font-size: 10px; fill: var(--faible)"
                        >{{ v }}%</text>
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.disk_warning / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.disk_warning / 100) * CHART_H"
                            stroke="var(--etat-avert)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <line
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H - (server.thresholds.disk_critical / 100) * CHART_H"
                            :y2="PAD_T + CHART_H - (server.thresholds.disk_critical / 100) * CHART_H"
                            stroke="var(--etat-erreur)" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="4 3"
                        />
                        <path :d="areaPath(buildChartData(filteredHistory, 'disk'))" fill="url(#disk-grad)" />
                        <path :d="smoothPath(buildChartData(filteredHistory, 'disk'))" stroke="var(--etat-avert)" stroke-width="1.5" fill="none" stroke-linecap="round" />
                        <text v-for="(lbl, i) in xLabels(filteredHistory)" :key="`disk-x-${i}`"
                            :x="lbl.x" :y="VIEW_H - 6"
                            text-anchor="middle" style="font-size: 10px; fill: var(--faible)"
                        >{{ lbl.label }}</text>
                    </svg>
                </template>
                <div v-else class="flex items-center justify-center h-20 text-xs text-zinc-700">No data for this period</div>
            </div>

            <!-- Load avg chart (if any load1 data exists) -->
            <div v-if="history.some(p => p.load1 !== null)" class="p-5 carte">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-xs font-semibold text-emerald-300 uppercase tracking-wider">Load avg (1 min)</span>
                </div>
                <template v-if="filteredHistory.some(p => p.load1 !== null)">
                    <svg :viewBox="`0 0 ${VIEW_W} ${VIEW_H}`" class="w-full h-auto">
                        <defs>
                            <linearGradient id="load-grad" x1="0%" y1="0%" x2="0%" y2="100%">
                                <stop offset="0%" stop-color="var(--categorie-1)" stop-opacity="0.2" />
                                <stop offset="100%" stop-color="var(--categorie-1)" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <line v-for="v in [1, 2, 3, 4]" :key="`load-g-${v}`"
                            :x1="PAD_L" :x2="VIEW_W - PAD_R"
                            :y1="PAD_T + CHART_H / 4 * (4 - v)"
                            :y2="PAD_T + CHART_H / 4 * (4 - v)"
                            stroke="var(--texte)" stroke-opacity="0.08" stroke-dasharray="3 3"
                        />
                        <path :d="areaPath(buildChartData(filteredHistory, 'load1'))" fill="url(#load-grad)" />
                        <path :d="smoothPath(buildChartData(filteredHistory, 'load1'))" stroke="var(--categorie-1)" stroke-width="1.5" fill="none" stroke-linecap="round" />
                        <text v-for="(lbl, i) in xLabels(filteredHistory)" :key="`load-x-${i}`"
                            :x="lbl.x" :y="VIEW_H - 6"
                            text-anchor="middle" style="font-size: 10px; fill: var(--faible)"
                        >{{ lbl.label }}</text>
                    </svg>
                </template>
                <div v-else class="flex items-center justify-center h-20 text-xs text-zinc-700">No data for this period</div>
            </div>
        </div>

        <!-- Agent token section -->
        <div class="p-5 carte space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)]">Metrics agent token</h2>
                <span
                    v-if="server.has_ingest_token"
                    class="px-2 py-0.5 rounded text-xs font-bold uppercase border bg-emerald-500/10 text-[var(--succes)] border-emerald-500/20"
                >
                    Configured
                </span>
                <span
                    v-else
                    class="px-2 py-0.5 rounded text-xs font-bold uppercase border bg-alerte-fond text-alerte border-alerte/30"
                >
                    Not configured
                </span>
            </div>

            <!-- One-time token display after generate/rotate -->
            <div
                v-if="serverToken"
                class="rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-4 space-y-3"
            >
                <div class="flex items-center gap-2">
                    <Icone nom="exclamation" taille="sm" class="text-[var(--succes)] shrink-0" />
                    <span class="text-sm font-semibold text-[var(--succes)]">Copy this token — it will not be shown again</span>
                </div>

                <div class="flex items-center gap-2">
                    <code class="flex-1 text-sm font-mono text-emerald-300 bg-zinc-900 border border-emerald-500/20 px-3 py-2 rounded-lg overflow-x-auto whitespace-nowrap">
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
                    <pre class="text-xs font-mono text-zinc-400 bg-zinc-900 border border-white/5 rounded-lg p-3 overflow-x-auto whitespace-pre-wrap break-all">sudo bash /path/to/infra/server-agent/install.sh
# Then edit the config:
sudo editor /etc/up-server-agent.env
# Set:
UP_METRICS_URL=https://&lt;your-up-host&gt;/api/servers/metrics
UP_SERVER_TOKEN={{ serverToken }}</pre>
                </div>
            </div>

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
                <p class="text-xs text-zinc-600">
                    {{ server.has_ingest_token ? 'Generate a new token to replace the current one.' : 'Generate a bearer token for the metrics agent.' }}
                </p>
            </div>
        </div>

        <!-- Thresholds (effective) -->
        <div class="p-5 carte">
            <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)] mb-4">Effective alert thresholds</h2>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <div v-for="(item) in [
                    { label: 'CPU warning', value: server.thresholds.cpu_warning, color: 'amber' },
                    { label: 'CPU critical', value: server.thresholds.cpu_critical, color: 'red' },
                    { label: 'RAM warning', value: server.thresholds.ram_warning, color: 'amber' },
                    { label: 'RAM critical', value: server.thresholds.ram_critical, color: 'red' },
                    { label: 'Disk warning', value: server.thresholds.disk_warning, color: 'amber' },
                    { label: 'Disk critical', value: server.thresholds.disk_critical, color: 'red' },
                ]" :key="item.label"
                    class="flex items-center justify-between py-2 px-3 rounded-lg bg-white/[0.02] border border-white/5"
                >
                    <span class="text-xs text-[var(--doux)]">{{ item.label }}</span>
                    <span :class="['text-sm font-mono font-semibold', item.color === 'amber' ? 'text-amber-400' : 'text-[var(--danger)]']">
                        {{ item.value }}%
                    </span>
                </div>
                <div class="flex items-center justify-between py-2 px-3 rounded-lg bg-white/[0.02] border border-white/5">
                    <span class="text-xs text-[var(--doux)]">CPU sustained pts</span>
                    <span class="text-sm font-mono font-semibold text-zinc-300">{{ server.thresholds.cpu_sustained_points }}</span>
                </div>
                <div class="flex items-center justify-between py-2 px-3 rounded-lg bg-white/[0.02] border border-white/5">
                    <span class="text-xs text-[var(--doux)]">Load warning ratio</span>
                    <span class="text-sm font-mono font-semibold text-amber-400">
                        {{ server.thresholds.load_warning }}
                        <span v-if="server.thresholds.load_cores" class="text-zinc-600 text-xs">({{ server.thresholds.load_cores }} core{{ server.thresholds.load_cores === 1 ? '' : 's' }})</span>
                    </span>
                </div>
                <div class="flex items-center justify-between py-2 px-3 rounded-lg bg-white/[0.02] border border-white/5">
                    <span class="text-xs text-[var(--doux)]">Load critical ratio</span>
                    <span :class="['text-sm font-mono font-semibold', server.thresholds.load_cores ? 'text-[var(--danger)]' : 'text-zinc-600']">
                        {{ server.thresholds.load_cores ? server.thresholds.load_critical : '—' }}
                    </span>
                </div>
            </div>
            <p class="mt-3 text-xs text-zinc-700">
                These are the resolved values (global defaults merged with any per-server overrides).
                <Link :href="route('servers.edit', server.id)" class="text-[var(--doux)] hover:text-white underline ml-1">Edit overrides</Link>
            </p>
        </div>

        <!-- Hosted sites -->
        <div v-if="sites.length > 0">
            <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)] mb-3">Hosted sites</h2>
            <div class="flex flex-col gap-2">
                <Link
                    v-for="site in sites"
                    :key="site.id"
                    :href="route('sites.show', site.id)"
                    class="group flex items-center justify-between py-3 px-4 carte"
                >
                    <span class="text-sm font-mono text-zinc-300 group-hover:text-white transition-colors">{{ site.primary_domain }}</span>
                    <Icone nom="chevron-droite" taille="sm" class="text-zinc-600 group-hover:text-zinc-400 transition-colors" />
                </Link>
            </div>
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
