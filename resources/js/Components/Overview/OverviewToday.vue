<script setup lang="ts">
// Overview, "Today" tab, from the most urgent down: the global state and what is down, what to address,
// four figure tiles, two charts, then the monitors to watch.
// Pure display: the page owns the data, the clock and the partial reloads.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Bouton, Carte, Etiquette } from '../../../theme/src/vue'
import {
    GraphAire,
    GraphBeignet,
    Sparkline,
    type Donnee,
    type Serie,
} from '../../../theme/src/vue/graphiques'
import MonitorsToWatch from '@/Components/Overview/MonitorsToWatch.vue'
import OverviewState from '@/Components/Overview/OverviewState.vue'
import TriageItem from '@/Components/Triage/TriageItem.vue'
import TickGauge from '@/Components/Overview/TickGauge.vue'
import TileHead from '@/Components/Overview/TileHead.vue'
import WeekBars from '@/Components/Overview/WeekBars.vue'
import { ensureUniqueLabels } from '@/lib/chartBuckets'
import { CHART_TEXTS } from '@/lib/chartTexts'
import { formatNumber, timeAgo } from '@/lib/format'
import { TONE_TEXT } from '@/lib/state'
import type {
    DomainHealth,
    OverviewSeries,
    SiteHealth,
    StatusSummary,
    TriageData,
} from '@/Components/Overview/overviewTypes'

const props = defineProps<{
    triageFeed?: TriageData | null
    statusSummary?: StatusSummary | null
    domainHealth?: DomainHealth | null
    healthPortfolio?: { sites: SiteHealth[] } | null
    slaTarget?: number | null
    slaCurrent?: number | null
    slaPrevious?: number | null
    overviewSeries?: OverviewSeries | null
    /** "12s ago", computed by the page clock. */
    updatedAgo?: string | null
}>()

const emit = defineEmits<{ acknowledged: [id: number] }>()

// ─── To address ───────────────────────────────────────────────────────────────

const items = computed(() => (props.triageFeed?.items ?? []).slice(0, 3))
const totalToAddress = computed(() => props.triageFeed?.counts?.total ?? 0)
const openCounts = computed(() => ({
    critical: props.triageFeed?.counts?.critical ?? 0,
    warning: props.triageFeed?.breakdown?.warnings ?? 0,
    info: props.triageFeed?.breakdown?.info_opportunity ?? 0,
}))
// What the list above leaves out: the open alerts of a severity, minus the ones it shows.
const hiddenCount = (severity: 'critical' | 'warning') =>
    Math.max(0, openCounts.value[severity] - items.value.filter((item) => item.severity === severity).length)
const overflowText = computed(() => {
    const critical = hiddenCount('critical')
    const warnings = hiddenCount('warning')
    const parts: string[] = []
    if (critical > 0) parts.push(`${critical} more critical`)
    if (warnings > 0) parts.push(`${warnings} more ${warnings === 1 ? 'warning' : 'warnings'}`)
    if (openCounts.value.info > 0) parts.push(`${openCounts.value.info} info`)
    return parts.join(' · ')
})

// ─── Availability tile ────────────────────────────────────────────────────────

const availability = computed(() => props.domainHealth?.availability ?? null)
const hasSla = computed(() => props.slaCurrent != null)
const belowTarget = computed(
    () => props.slaCurrent != null && props.slaTarget != null && props.slaTarget > 0 && props.slaCurrent < props.slaTarget,
)
const slaText = computed(() => (props.slaCurrent == null ? '—' : props.slaCurrent.toFixed(2)))
const slaDelta = computed(() => {
    if (props.slaCurrent == null || props.slaPrevious == null) return null
    const delta = Math.round((props.slaCurrent - props.slaPrevious) * 100) / 100
    return { text: `${delta > 0 ? '+' : delta < 0 ? '−' : ''}${Math.abs(delta).toFixed(2)} pt`, ton: delta > 0 ? 'succes' : delta < 0 ? 'danger' : 'neutre' } as const
})

const targetLine = computed(() =>
    props.slaCurrent == null ? 'No check recorded this month' : props.slaTarget == null || props.slaTarget <= 0 ? '' : `${belowTarget.value ? 'Below the' : 'Above the'} ${props.slaTarget.toFixed(2)}% target`,
)

// The count of active monitors by state, from the same summary as the headline so the two always agree.
const monitorCounts = computed(() => {
    const s = props.statusSummary
    if (!s || s.monitors_total === 0) return []
    return [
        { key: 'up', label: 'Up', n: s.monitors_up, color: 'var(--etat-ok)' },
        { key: 'down', label: 'Down', n: s.monitors_down, color: 'var(--etat-erreur)' },
        { key: 'pending', label: 'Awaiting a check', n: s.monitors_pending, color: 'var(--teinte-ardoise)' },
    ].filter((c) => c.key !== 'pending' || c.n > 0)
})

// ─── SEO tile ─────────────────────────────────────────────────────────────────

const seo = computed(() => props.domainHealth?.seo_business ?? null)
const seoBadge = computed(() => props.triageFeed?.counts?.domains?.seo_business ?? 0)
const TREND_LEVELS: Array<{ key: string; arrow: string; label: string; tone: 'up' | 'down' | 'flat' }> = [
    { key: 'strong_up', arrow: '↑↑', label: 'Strong rise', tone: 'up' },
    { key: 'up', arrow: '↑', label: 'Rise', tone: 'up' },
    { key: 'stable', arrow: '→', label: 'Stable', tone: 'flat' },
    { key: 'down', arrow: '↓', label: 'Drop', tone: 'down' },
    { key: 'strong_down', arrow: '↓↓', label: 'Strong drop', tone: 'down' },
    { key: 'insufficient_data', arrow: '', label: 'Insufficient data', tone: 'flat' },
]
const TREND_TONE_CLASS = { up: 'text-[var(--succes)]', down: 'text-[var(--danger)]', flat: 'text-[var(--doux)]' }
const trendCount = (key: string) => seo.value?.seo_trend_counts?.[key] ?? 0
const quickWins = computed(() => seo.value?.quick_wins ?? 0)

// ─── Infrastructure tile ──────────────────────────────────────────────────────

const infra = computed(() => props.domainHealth?.infrastructure ?? null)
const server = computed(() => infra.value?.worst_server ?? null)
// An hour without a measure stays null: the line breaks there instead of joining its neighbours.
const cpuPoints = computed(() => props.overviewSeries?.server_cpu_24h ?? [])
const cpuDonnees = computed<Donnee[]>(() =>
    ensureUniqueLabels(cpuPoints.value.map((p) => hourLabel(p.hour))).map((nom, i) => ({ nom, valeurs: { cpu: cpuPoints.value[i]!.avg } })),
)
const cpuSeries: Serie[] = [{ cle: 'cpu', nom: 'CPU', couleur: 'var(--teinte-ciel)' }]
const cpuValues = computed(() => cpuPoints.value.flatMap((p) => (p.avg === null ? [] : [p.avg])))
const cpuLabel = computed(() => {
    const values = cpuValues.value
    return values.length ? `CPU load over 24 hours, between ${Math.round(Math.min(...values))} and ${Math.round(Math.max(...values))}%` : 'CPU load over 24 hours'
})

// ─── Alerts tile ──────────────────────────────────────────────────────────────

const alerting = computed(() => props.domainHealth?.alerting ?? null)
const armed = computed(() => (alerting.value?.channels_active ?? 0) > 0)
const CHANNEL_LABELS: Record<string, string> = {
    email: 'Email',
    webhook: 'Webhook',
    slack: 'Slack',
    discord: 'Discord',
    push: 'Push',
    telegram: 'Telegram',
    ntfy: 'ntfy',
    claude: 'Claude',
}
const channelLabel = (type: string) => CHANNEL_LABELS[type] ?? type.charAt(0).toUpperCase() + type.slice(1)
const channels = computed(() => {
    const names = (props.overviewSeries?.channel_types ?? []).map(channelLabel)
    return names.length ? `Sent by ${names.join(', ')}` : ''
})
const lastNotification = computed(() => {
    const at = alerting.value?.last_notification_at
    return at ? `Last notification ${timeAgo(at)}` : 'No notification yet'
})

// ─── Charts ───────────────────────────────────────────────────────────────────

function hourLabel(iso: string): string {
    return `${String(new Date(iso).getHours()).padStart(2, '0')}:00`
}

// An hour without a check stays null: the area breaks there rather than dropping to 0 ms.
const responsePoints = computed(() => props.overviewSeries?.response_time_24h ?? [])
const responseDonnees = computed<Donnee[]>(() =>
    ensureUniqueLabels(responsePoints.value.map((p) => hourLabel(p.hour))).map((nom, i) => ({ nom, valeurs: { ms: responsePoints.value[i]!.avg_ms } })),
)
const hasResponse = computed(() => responsePoints.value.some((p) => p.avg_ms !== null))
const responseSeries: Serie[] = [{ cle: 'ms', nom: 'Response time (ms)', couleur: 'var(--teinte-ciel)' }]

// Each category carries its colour: critical, warning, then a neutral slate for info.
const severityDonnees = computed<Donnee[]>(() => [
    { nom: 'Critical', valeurs: { n: openCounts.value.critical }, couleur: 'var(--etat-erreur)' },
    { nom: 'Warnings', valeurs: { n: openCounts.value.warning }, couleur: 'var(--etat-avert)' },
    { nom: 'Info', valeurs: { n: openCounts.value.info }, couleur: 'var(--teinte-ardoise)' },
])
const severitySeries: Serie[] = [{ cle: 'n', nom: 'Alerts' }]

const sites = computed(() => props.healthPortfolio?.sites ?? [])
</script>

<template>
    <div class="space-y-3" data-testid="overview-today">
        <OverviewState v-if="statusSummary" :summary="statusSummary" :sites="sites" :updated-ago="updatedAgo" />

        <!-- To address -->
        <Carte v-if="items.length" as="section" aria-label="To address" class="p-0!">
                <div class="flex items-center gap-2 border-b border-[var(--bord)] px-4 py-3">
                    <h2 class="text-base font-medium">To address</h2>
                    <Etiquette ton="neutre">{{ totalToAddress }}</Etiquette>
                </div>
                <div class="divide-y divide-[var(--bord)]">
                    <TriageItem
                        v-for="item in items"
                        :key="item.id"
                        :item="item"
                        @acknowledged="emit('acknowledged', $event)"
                    />
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--bord)] px-4 py-3">
                    <span class="text-sm text-[var(--doux)]">{{ overflowText }}</span>
                    <Bouton href="/inbox" taille="petit" class="ml-auto">Open inbox</Bouton>
                </div>
        </Carte>

        <!-- Four tiles -->
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <Carte
                class="min-w-0"
                aria-labelledby="ov-tile-availability"
                data-testid="tile-availability"
            >
                <TileHead id="ov-tile-availability" titre="Availability" icone="activite" teinte="or">
                    <span class="truncate text-sm text-[var(--doux)]">this month</span>
                </TileHead>
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="text-4xl tracking-tight" data-testid="sla-current">{{ slaText }}</span>
                    <span v-if="hasSla" class="text-[var(--doux)]">%</span>
                    <Etiquette v-if="slaDelta" :ton="slaDelta.ton" data-testid="sla-delta">{{ slaDelta.text }}</Etiquette>
                </div>
                <p v-if="targetLine" class="mt-2 text-sm" :class="belowTarget ? TONE_TEXT.warning : 'text-[var(--doux)]'" data-testid="sla-line">{{ targetLine }}</p>
                <template v-if="monitorCounts.length">
                    <div class="mt-4 flex h-2 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
                        <span
                            v-for="c in monitorCounts"
                            v-show="c.n > 0"
                            :key="c.key"
                            class="min-w-1.5"
                            :style="{ flexGrow: c.n, background: c.color }"
                        />
                    </div>
                    <dl class="mt-3 grid gap-1 text-sm" data-testid="monitor-counts">
                        <div v-for="c in monitorCounts" :key="c.key" class="flex items-center gap-2">
                            <span class="h-2 w-2 rounded-full" :style="{ background: c.color }" aria-hidden="true" />
                            <dt>{{ c.label }}</dt>
                            <dd class="ml-auto tabular-nums">{{ formatNumber(c.n) }}</dd>
                        </div>
                    </dl>
                </template>
            </Carte>

            <Carte class="min-w-0" aria-labelledby="ov-tile-seo" data-testid="tile-seo">
                <TileHead id="ov-tile-seo" titre="SEO" icone="graphique" teinte="lilas">
                    <Link v-if="seoBadge > 0" href="/inbox?domain=seo_business" class="truncate text-sm text-[var(--accent)] underline-offset-2 hover:underline">
                        {{ seoBadge }} {{ seoBadge === 1 ? 'alert' : 'alerts' }}
                    </Link>
                </TileHead>
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="text-4xl tracking-tight">{{ seo?.health_avg ?? '—' }}</span>
                    <span class="text-[var(--doux)]">{{ seo?.health_avg == null ? 'no score yet' : '/ 100 average health' }}</span>
                </div>
                <ul class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm xl:grid-cols-1 min-[1536px]:grid-cols-2">
                    <li
                        v-for="level in TREND_LEVELS"
                        :key="level.key"
                        class="flex items-baseline gap-1.5 whitespace-nowrap"
                        :class="level.key === 'insufficient_data' ? 'col-span-full text-[var(--doux)]' : ''"
                    >
                        <span v-if="level.arrow" :class="TREND_TONE_CLASS[level.tone]" aria-hidden="true">{{ level.arrow }}</span>
                        {{ level.label }}
                        <span class="ml-auto pl-3 tabular-nums">{{ formatNumber(trendCount(level.key)) }}</span>
                    </li>
                </ul>
                <Link v-if="quickWins > 0" href="/striking-distance" class="mt-3 inline-block text-sm text-[var(--accent)] underline-offset-2 hover:underline">
                    {{ quickWins }} quick {{ quickWins === 1 ? 'win' : 'wins' }}
                </Link>
            </Carte>

            <Carte class="min-w-0" aria-labelledby="ov-tile-infrastructure" data-testid="tile-infrastructure">
                <TileHead id="ov-tile-infrastructure" titre="Infrastructure" icone="serveur" teinte="ciel">
                    <span v-if="server" class="truncate text-sm text-[var(--doux)]">fullest disk</span>
                </TileHead>
                <div v-if="server" class="space-y-3">
                    <p class="text-sm font-medium [overflow-wrap:anywhere]">{{ server.name }}</p>
                    <TickGauge label="CPU" :percent="server.cpu ?? 0" :warning="server.thresholds.cpu_warning" :critical="server.thresholds.cpu_critical" />
                    <TickGauge label="RAM" :percent="server.ram ?? 0" :warning="server.thresholds.ram_warning" :critical="server.thresholds.ram_critical" />
                    <TickGauge label="Disk" :percent="server.disk ?? 0" :warning="server.thresholds.disk_warning" :critical="server.thresholds.disk_critical" />
                    <Sparkline v-if="cpuValues.length > 1" :donnees="cpuDonnees" :series="cpuSeries" :hauteur="36" :libelle="cpuLabel" :format-valeur="(n: number) => `${Math.round(n)}%`" :textes="CHART_TEXTS" />
                    <p class="text-sm text-[var(--doux)]">Load average {{ (server.load_1 ?? 0).toFixed(2) }}</p>
                    <p v-if="(infra?.servers_silent ?? 0) > 0" class="text-sm" :class="TONE_TEXT.warning">
                        {{ infra?.servers_silent }} {{ infra?.servers_silent === 1 ? 'server' : 'servers' }} without recent data
                    </p>
                </div>
                <p v-else class="text-sm text-[var(--doux)]">
                    No server reporting yet.
                    <Link href="/servers" class="whitespace-nowrap text-[var(--accent)] underline-offset-2 hover:underline">Open servers</Link>
                </p>
            </Carte>

            <Carte class="min-w-0" aria-labelledby="ov-tile-alerts" data-testid="tile-alerts">
                <TileHead id="ov-tile-alerts" titre="Incidents" icone="cloche" teinte="corail">
                    <Etiquette :ton="armed ? 'succes' : 'alerte'">{{ armed ? 'Notifying' : 'No channel' }}</Etiquette>
                </TileHead>
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="text-4xl tracking-tight">{{ availability?.incidents_open ?? 0 }}</span>
                    <span class="text-[var(--doux)]">open now</span>
                </div>
                <WeekBars v-if="overviewSeries?.incidents_7d?.length" class="mt-3" :days="overviewSeries.incidents_7d" teinte="corail" />
                <p class="mt-3 text-sm text-[var(--doux)]">{{ lastNotification }}</p>
                <p v-if="channels" class="text-sm text-[var(--doux)]">{{ channels }}</p>
                <p v-if="(alerting?.failures_24h ?? 0) > 0" class="text-sm" :class="TONE_TEXT.danger">
                    {{ alerting?.failures_24h }} failed {{ alerting?.failures_24h === 1 ? 'notification' : 'notifications' }} in 24 h
                </p>
            </Carte>
        </div>

        <!-- Charts -->
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-6">
            <Carte class="min-w-0 lg:col-span-4" aria-labelledby="ov-chart-response" data-testid="chart-response">
                <div class="mb-1 flex min-w-0 items-baseline gap-2">
                    <h2 id="ov-chart-response" class="shrink-0 whitespace-nowrap text-sm font-medium">Response time</h2>
                    <span class="ml-auto truncate text-sm text-[var(--doux)]">ms, 24 h average</span>
                </div>
                <p v-if="!hasResponse" class="flex h-40 items-center justify-center text-sm text-[var(--doux)]">No response time recorded in the last 24 hours.</p>
                <GraphAire
                    v-else
                    :donnees="responseDonnees"
                    :series="responseSeries"
                    :hauteur="160"
                    :min-y="0"
                    :legende="false"
                    :format-valeur="(n: number) => String(Math.round(n))"
                    libelle="Average response time per hour over the last 24 hours, in milliseconds"
                    :textes="CHART_TEXTS"
                />
            </Carte>

            <Carte class="min-w-0 lg:col-span-2" aria-labelledby="ov-chart-severity" data-testid="chart-severity">
                <h2 id="ov-chart-severity" class="mb-1 text-sm font-medium">Alerts by severity</h2>
                <GraphBeignet
                    :donnees="severityDonnees"
                    :series="severitySeries"
                    :hauteur="140"
                    libelle-total="alerts"
                    libelle="Alerts by severity"
                    :textes="CHART_TEXTS"
                />
            </Carte>
        </div>

        <MonitorsToWatch :sites="sites" />
    </div>
</template>
