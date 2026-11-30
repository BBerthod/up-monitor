<script setup lang="ts">
import { usePageTitle } from '@/Composables/usePageMeta'
import { Head, useForm, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { channelIcone, causeIcone } from '@/lib/icones'
import { Bouton, type ColonneTableau, Etiquette, Icone, Tableau, type TriTableau } from '../../../theme/src/vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { useFocusTrap } from '@/Composables/useFocusTrap'
import { usePageLoading } from '@/Composables/usePageLoading'
import LatencyHeatmap from '@/Components/LatencyHeatmap.vue'
import LighthouseHistory from '@/Components/LighthouseHistory.vue'
import LighthouseScores from '@/Components/LighthouseScores.vue'
import ResponseTimeChart from '@/Components/ResponseTimeChart.vue'
import BackLink from '@/Components/BackLink.vue'
import GlassCard from '@/Components/GlassCard.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import StateDot from '@/Components/StateDot.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CopyButton from '@/Components/CopyButton.vue'
import SkeletonMonitorShow from '@/Components/SkeletonMonitorShow.vue'
import PurgeDialog from '@/Components/PurgeDialog.vue'
import FunctionalChecks from '@/Components/FunctionalChecks.vue'
import SeverityBadge from '@/Components/SeverityBadge.vue'
import StrikingDistanceList from '@/Components/StrikingDistanceList.vue'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import UptimeTimelineStrip from '@/Components/UptimeTimelineStrip.vue'
import { formatDateTime } from '@/lib/format'
import { TONE_CARD, TONE_TEXT, incidentState, monitorState, etiquetteTon, uptimeTone } from '@/lib/state'


const { isLoading } = usePageLoading()

interface Check { id: number; status: 'up' | 'down'; response_time_ms: number; status_code: number; checked_at: string }
interface Incident { id: number; started_at: string; resolved_at: string | null; cause: string; severity?: string | null; notes?: string | null }
// LengthAwarePaginator serialised as-is: the page keys sit at the top level
// (there is no `meta` wrapper, that shape belongs to API resources).
interface PaginatedIncidents {
    data: Incident[]
    current_page: number
    last_page: number
    per_page: number
    from: number | null
    to: number | null
    total: number
}
interface IncidentStats {
    total: number
    active: number
    active_incident: { id: number; started_at: string; cause: string; cause_label: string } | null
    mttr_minutes: number
    downtime_30d_minutes: number
}
interface TimelineDay {
    date: string
    uptime: number | null
    status: 'up' | 'partial' | 'down' | 'no_data'
    incidents: Array<{ id: number; cause: string; cause_label: string; started_at: string; resolved_at: string | null; duration_seconds: number; ongoing: boolean }>
}
interface Timeline {
    days: TimelineDay[]
    uptime_30d: number | null
    uptime_90d: number | null
    measured_days: number
}
interface NotificationChannel { id: number; name: string; type: string }
interface StrikingOpportunity {
    id: number
    title: string
    impact_score: number
    query: string | null
    page: string | null
    position: number | null
    impressions: number | null
    ctr: number | null
    estimated_gain: number | null
}
interface Monitor {
    id: number
    name: string
    url: string
    type: 'http' | 'ping' | 'port' | 'dns'
    method?: string
    expected_status_code?: number | null
    keyword?: string | null
    is_active: boolean
    is_paused?: boolean
    interval_seconds: number
    timeout_seconds: number
    alert_after_failures: number
    badge_secret?: string | null
    notification_channels: NotificationChannel[]
    status_pages?: { id: number; name: string }[]
}

const props = defineProps<{
    monitor: Monitor
    checks: Check[]
    lastCheckedAt: string | null
    incidents: PaginatedIncidents
    incidentStats: IncidentStats
    incidentTimeline: Incident[]
    incidentSort: string
    incidentDir: string
    uptime: { day: number; week: number; month: number }
    timeline: Timeline | null
    heatmapData: Record<string, number>
    heatmapDays: number
    lighthouseScore: { performance: number; accessibility: number; best_practices: number; seo: number; lcp: number | null; fcp: number | null; cls: number | null; tbt: number | null; speed_index: number | null; scored_at: string } | null
    lighthouseHistory?: Array<any> | null
    chartData: Array<any>
    currentPeriod: string
    functionalChecks: Array<any>
    strikingDistance: StrikingOpportunity[]
    insights?: TriageItemData[] | null
}>()

useRealtimeUpdates({
    // Scoped to THIS monitor: the channel is team-wide, and without the
    // filter every sibling monitor's check reloaded these eight props.
    monitorId: props.monitor.id,
    onMonitorChecked: ['monitor', 'checks', 'lastCheckedAt', 'chartData', 'uptime', 'timeline', 'heatmapData', 'incidents', 'incidentStats', 'incidentTimeline'],
    onLighthouseCompleted: ['lighthouseScore', 'lighthouseHistory'],
    onInsightChanged: ['insights'],
})

const baseUrl = computed(() => typeof window !== 'undefined' ? window.location.origin : '')
const pauseForm = useForm({})

const showChannelModal = ref(false)
const channelModalRef = ref<HTMLElement | null>(null)
const selectedChannel = ref<{ id: number; name: string; type: string } | null>(null)
const showDeleteDialog = ref(false)
const showPurgeChecks = ref(false)
const showPurgeIncidents = ref(false)
const showPurgeLighthouse = ref(false)

// Incident notes
const editingNotesId = ref<number | null>(null)
const notesInput = ref('')

const openNotesEditor = (incident: Incident) => {
    editingNotesId.value = incident.id
    notesInput.value = incident.notes ?? ''
}

const cancelNotesEditor = () => {
    editingNotesId.value = null
    notesInput.value = ''
}

const savingNotesId = ref<number | null>(null)

const saveNotes = (incidentId: number) => {
    if (savingNotesId.value !== null) return
    savingNotesId.value = incidentId
    router.put(route('incidents.update', incidentId), { notes: notesInput.value }, {
        preserveScroll: true,
        onSuccess: () => {
            editingNotesId.value = null
            notesInput.value = ''
        },
        onFinish: () => {
            savingNotesId.value = null
        },
    })
}

useFocusTrap(channelModalRef, showChannelModal)

const monitorStatus = computed((): 'up' | 'down' | 'paused' => {
    if (!props.monitor.is_active) return 'paused'
    return props.checks[0]?.status === 'up' ? 'up' : 'down'
})

// "42s ago" precision: useTimeAgo's minute granularity is too coarse for a
// monitor that gets checked every 30-60s.
const timeAgoPrecise = (iso: string | null): string => {
    if (!iso) return 'never'
    const seconds = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000))
    if (seconds < 60) return `${seconds}s ago`
    const minutes = Math.floor(seconds / 60)
    if (minutes < 90) return `${minutes}m ago`
    const hours = Math.floor(minutes / 60)
    if (hours < 48) return `${hours}h ago`
    return `${Math.floor(hours / 24)}d ago`
}

// One-sentence status: the reason it's down when it's down, otherwise the
// reassurance that it's being watched and how well it's doing.
const statusSentence = computed(() => {
    const activeIncident = props.incidentStats.active_incident
    if (monitorStatus.value === 'paused') return 'Paused — not being checked.'
    if (monitorStatus.value === 'down' && activeIncident) {
        return `Down for ${duration(activeIncident.started_at, null)} · ${activeIncident.cause_label}`
    }
    if (monitorStatus.value === 'down') return 'Down.'
    return `Up · last checked ${timeAgoPrecise(props.lastCheckedAt)} · ${props.uptime.week.toFixed(1)}% over 7 days`
})

const togglePause = () => {
    if (props.monitor.is_active) {
        pauseForm.post(route('monitors.pause', props.monitor.id))
    } else {
        pauseForm.post(route('monitors.resume', props.monitor.id))
    }
}

const confirmDelete = () => {
    router.delete(route('monitors.destroy', props.monitor.id))
}

const duration = (start: string, end: string | null): string => {
    const ms = (end ? new Date(end).getTime() : Date.now()) - new Date(start).getTime()
    const h = Math.floor(ms / 3600000), m = Math.floor((ms % 3600000) / 60000)
    return h > 24 ? `${Math.floor(h / 24)}d ${h % 24}h` : `${h}h ${m}m`
}

const formatMttr = (minutes: number): string => {
    if (minutes === 0) return '-'
    if (minutes < 60) return `${minutes}m`
    const h = Math.floor(minutes / 60), m = minutes % 60
    return m > 0 ? `${h}h ${m}m` : `${h}h`
}

const formatDowntime = (minutes: number): string => {
    if (minutes === 0) return '0m'
    if (minutes < 60) return `${minutes}m`
    const h = Math.floor(minutes / 60), m = minutes % 60
    return m > 0 ? `${h}h ${m}m` : `${h}h`
}

const avgMs = computed(() => {
    if (!props.checks.length) return 0
    return Math.round(props.checks.reduce((s, c) => s + c.response_time_ms, 0) / props.checks.length)
})

// Colour signals a problem, not quality: a healthy figure stays calm, only
// degraded/bad readings get amber/red (the shared uptime rule).
const uptimeColor = (v: number) => TONE_TEXT[uptimeTone(v)]

const handlePeriodChange = (period: string) => {
    router.visit(route('monitors.show', props.monitor.id) + '?period=' + period, {
        only: ['chartData', 'currentPeriod'],
        preserveState: true,
        preserveScroll: true,
    })
}

const openChannelModal = (channel: { id: number; name: string; type: string }) => {
    selectedChannel.value = channel
    showChannelModal.value = true
}

const closeChannelModal = () => {
    showChannelModal.value = false
    selectedChannel.value = null
}

const badgeMarkdown = computed(() => `![Uptime](${baseUrl.value}/badge/${props.monitor.badge_secret}.svg)`)

// Incident cause: a neutral label + discreet icon. Colour is reserved for
// severity (SeverityBadge) — a cause isn't itself worse or better, it's just
// what happened, so a Timeout badge shouldn't compete visually with a
// Critical severity badge in the same row.
const causeLabels: Record<string, string> = {
    timeout: 'Timeout',
    status_code: 'Status Code',
    ssl: 'SSL Error',
    keyword: 'Keyword',
    error: 'Error',
}

const causeBadgeCls = 'text-zinc-300 bg-white/5 border border-white/10'
const causeLabel = (cause: string) => causeLabels[cause] ?? cause.replace(/_/g, ' ')

// Incident sorting
const handleIncidentSort = (column: string) => {
    const newDir = props.incidentSort === column && props.incidentDir === 'desc' ? 'asc' : 'desc'
    router.visit(route('monitors.show', props.monitor.id), {
        data: { incident_sort: column, incident_dir: newDir, period: props.currentPeriod },
        only: ['incidents', 'incidentSort', 'incidentDir'],
        preserveState: true,
        preserveScroll: true,
    })
}

const colonnesIncidents: ColonneTableau[] = [
    { cle: 'cause', libelle: 'Cause', triable: true },
    { cle: 'severity', libelle: 'Severity' },
    { cle: 'started_at', libelle: 'Started', triable: true },
    { cle: 'resolved_at', libelle: 'Resolved', triable: true },
    { cle: 'duration', libelle: 'Duration' },
    { cle: 'notes', libelle: 'Notes' },
]

const triIncidents = computed((): TriTableau => ({ cle: props.incidentSort, sens: props.incidentDir === 'asc' ? 'asc' : 'desc' }))

// The page keeps its own toggle (first click desc, then flips); the table only says which column was clicked.
// A null tri means the sorted column was clicked again: handleIncidentSort flips it, as before.
const handleIncidentTri = (tri: TriTableau | null) => handleIncidentSort(tri?.cle ?? props.incidentSort)

// Incident pagination
const handleIncidentPage = (page: number) => {
    router.visit(route('monitors.show', props.monitor.id), {
        data: { incident_page: page, incident_sort: props.incidentSort, incident_dir: props.incidentDir, period: props.currentPeriod },
        only: ['incidents'],
        preserveState: true,
        preserveScroll: true,
    })
}

// Visible page numbers with ellipsis markers (null = ellipsis)
const visiblePages = computed((): (number | null)[] => {
    const current = props.incidents.current_page
    const last = props.incidents.last_page
    if (last <= 7) return Array.from({ length: last }, (_, i) => i + 1)
    const pageSet = new Set([1, last, current, current - 1, current + 1].filter(p => p >= 1 && p <= last))
    const sorted = Array.from(pageSet).sort((a, b) => a - b)
    const result: (number | null)[] = []
    for (let i = 0; i < sorted.length; i++) {
        if (i > 0 && sorted[i] - sorted[i - 1] > 1) result.push(null)
        result.push(sorted[i])
    }
    return result
})

usePageTitle(() => props.monitor.name)
</script>

<template>
    <Head :title="monitor.name" />

    <SkeletonMonitorShow v-if="isLoading" />

    <div v-else class="space-y-6">
        <BackLink :href="route('monitors.index')" label="Back to Monitors" />

        <!-- Ongoing incident banner -->
        <Transition name="slide-down">
            <div v-if="incidentStats.active > 0 && incidentStats.active_incident" class="flex items-center gap-3 px-4 py-3 rounded-carte border" :class="[TONE_CARD.danger, TONE_TEXT.danger]">
                <StateDot tone="danger" label="Incident in progress" pulse decorative />
                <span class="font-medium">Incident in progress</span>
                <span class="text-sm">
                    {{ causeLabel(incidentStats.active_incident.cause) }} · since {{ formatDateTime(incidentStats.active_incident.started_at) }}
                </span>
            </div>
        </Transition>

        <!-- Copilot contextual insights (hidden when empty) -->
        <ContextualInsights
            :items="props.insights ?? []"
            :title="`Copilot — ${monitor.name}`"
            storage-key="ctx-insights.monitors"
            @changed="router.reload({ only: ['insights'] })"
        />

        <div class="carte flex flex-col lg:flex-row lg:items-center justify-between gap-4 p-4">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-3">
                    <StatusBadge :status="monitorStatus" size="md" />
                </div>
                <!-- One-sentence status: the answer before the evidence -->
                <p class="mt-1 text-sm" :class="monitorStatus === 'down' ? 'text-[var(--danger)]' : 'text-[var(--doux)]'">{{ statusSentence }}</p>
                <div class="flex items-center gap-2 mt-1">
                    <p class="text-[var(--doux)] text-sm truncate">{{ monitor.url }}</p>
                    <CopyButton :text="monitor.url" />
                </div>
                <div v-if="monitor.notification_channels?.length" class="flex flex-wrap items-center gap-2 mt-2">
                    <button v-for="ch in monitor.notification_channels" :key="ch.id" @click="openChannelModal(ch)" class="puce-tactile inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs border border-[var(--bord-champ)] text-[var(--doux)] hover:text-[var(--texte)] hover:bg-[var(--survol)] transition-colors cursor-pointer" :aria-label="`View ${ch.name} channel details`">
                        <Icone :nom="channelIcone(ch.type)" taille="xs" />
                        <span>{{ ch.name }}</span>
                    </button>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <Bouton :href="route('monitors.edit', monitor.id)" aria-label="Edit monitor settings">Edit</Bouton>
                <Bouton :desactive="pauseForm.processing" :aria-label="monitor.is_active ? 'Pause monitoring' : 'Resume monitoring'" @click="togglePause">{{ monitor.is_active ? 'Pause' : 'Resume' }}</Bouton>
                <Bouton variante="danger" aria-label="Delete this monitor" @click="showDeleteDialog = true">Delete</Bouton>
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
            <div class="glass p-4">
                <p class="text-slate-400 text-sm mb-1">Status</p>
                <div class="flex items-center gap-2">
                    <StateDot
                        :tone="monitorState(checks[0]?.status).tone"
                        :label="monitorState(checks[0]?.status).label"
                        :pulse="monitorState(checks[0]?.status).tone === 'danger'"
                        decorative
                    />
                    <span class="text-lg font-semibold text-white">{{ checks[0]?.status?.toUpperCase() || 'UNKNOWN' }}</span>
                </div>
            </div>
            <div class="glass p-4">
                <p class="text-slate-400 text-sm mb-1">Last Checked</p>
                <p class="text-lg font-semibold text-white font-mono">{{ timeAgoPrecise(lastCheckedAt) }}</p>
            </div>
            <div class="glass p-4 col-span-2 sm:col-span-1">
                <p class="text-slate-400 text-sm mb-1">Uptime</p>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 font-mono text-sm">
                    <span :class="uptimeColor(uptime.day)">24h {{ uptime.day.toFixed(1) }}%</span>
                    <span :class="uptimeColor(uptime.week)">7d {{ uptime.week.toFixed(1) }}%</span>
                    <span :class="uptimeColor(uptime.month)">30d {{ uptime.month.toFixed(1) }}%</span>
                </div>
            </div>
            <div class="glass p-4">
                <p class="text-slate-400 text-sm mb-1">Avg Response</p>
                <p class="text-lg font-semibold text-white font-mono">{{ avgMs }}<span class="text-sm text-slate-400">ms</span></p>
            </div>
            <div class="glass p-4">
                <p class="text-slate-400 text-sm mb-1">Active Incidents</p>
                <p class="text-lg font-semibold font-mono" :class="incidentStats.active > 0 ? 'text-[var(--danger)]' : 'text-slate-300'">{{ incidentStats.active }}</p>
            </div>
        </div>

        <!-- 90-day uptime timeline -->
        <GlassCard v-if="timeline" :title="`Uptime (last ${timeline.measured_days} of 90 days)`">
            <template #actions>
                <p class="text-xs text-slate-500 font-mono">
                    30d <span class="text-slate-300">{{ timeline.uptime_30d !== null ? timeline.uptime_30d.toFixed(2) + '%' : '—' }}</span>
                    <span class="mx-1.5">·</span>
                    90d <span class="text-slate-300">{{ timeline.uptime_90d !== null ? timeline.uptime_90d.toFixed(2) + '%' : '—' }}</span>
                </p>
            </template>
            <UptimeTimelineStrip :days="timeline.days" />
        </GlassCard>

        <!-- Incident History -->
        <GlassCard title="Incident History">
            <template #actions>
                <Bouton variante="danger" taille="petit" @click="showPurgeIncidents = true">
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Purge
                </Bouton>
            </template>
            <!-- Stats row (solution 3) -->
            <div class="grid grid-cols-3 gap-4 mb-6">
                <div class="text-center">
                    <p class="text-2xl font-bold font-mono text-white">{{ incidentStats.total }}</p>
                    <p class="text-xs text-slate-500 mt-0.5 uppercase tracking-wider">Total incidents</p>
                </div>
                <div class="text-center border-x border-[var(--bord)]">
                    <p class="text-2xl font-bold font-mono" :class="incidentStats.mttr_minutes > 0 ? 'text-yellow-400' : 'text-slate-300'">
                        {{ formatMttr(incidentStats.mttr_minutes) }}
                    </p>
                    <p class="text-xs text-slate-500 mt-0.5 uppercase tracking-wider">Avg resolution</p>
                </div>
                <div class="text-center">
                    <p class="text-2xl font-bold font-mono" :class="incidentStats.downtime_30d_minutes > 0 ? 'text-[var(--danger)]' : 'text-slate-300'">
                        {{ formatDowntime(incidentStats.downtime_30d_minutes) }}
                    </p>
                    <p class="text-xs text-slate-500 mt-0.5 uppercase tracking-wider">Downtime (30d)</p>
                </div>
            </div>

            <!-- Table -->
            <Tableau
                v-if="incidents.data.length > 0"
                class="tableau-nu"
                :colonnes="colonnesIncidents"
                :lignes="incidents.data"
                cle-ligne="id"
                libelle="Incident history"
                :tri="triIncidents"
                @update:tri="handleIncidentTri"
            >
                <template #cellule-cause="{ ligne: incident }">
                    <span :class="['inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium whitespace-nowrap', causeBadgeCls]">
                        <Icone :nom="causeIcone(incident.cause)" taille="xs" class="text-[var(--doux)]" />
                        {{ causeLabel(incident.cause) }}
                    </span>
                </template>
                <template #cellule-severity="{ ligne: incident }">
                    <SeverityBadge v-if="incident.severity" :severity="incident.severity" />
                    <span v-else class="text-xs text-slate-600">-</span>
                </template>
                <template #cellule-started_at="{ ligne: incident }"><span class="whitespace-nowrap">{{ formatDateTime(incident.started_at) }}</span></template>
                <template #cellule-resolved_at="{ ligne: incident }">
                    <span v-if="incident.resolved_at" class="whitespace-nowrap">{{ formatDateTime(incident.resolved_at) }}</span>
                    <Etiquette v-else :ton="etiquetteTon(incidentState(null).tone)" point>{{ incidentState(null).label }}</Etiquette>
                </template>
                <template #cellule-duration="{ ligne: incident }"><span class="font-mono whitespace-nowrap">{{ duration(incident.started_at, incident.resolved_at) }}</span></template>
                <!-- Notes cell (resolved incidents only) -->
                <template #cellule-notes="{ ligne: incident }">
                    <div class="w-[200px]">
                        <template v-if="incident.resolved_at">
                            <div v-if="editingNotesId !== incident.id">
                                <p v-if="incident.notes" class="text-xs text-slate-400 leading-relaxed mb-1 line-clamp-2">{{ incident.notes }}</p>
                                <Bouton variante="discret" taille="petit" @click="openNotesEditor(incident)">
                                    {{ incident.notes ? 'Edit notes' : '+ Add notes' }}
                                </Bouton>
                            </div>
                            <div v-else class="space-y-1.5">
                                <textarea
                                    v-model="notesInput"
                                    rows="3"
                                    placeholder="Post-mortem notes..."
                                    class="w-full text-xs bg-white/5 border border-white/10 rounded-lg px-2.5 py-2 text-white placeholder-zinc-600 focus:border-accent-trait/50 resize-none transition-colors"
                                    @keydown.escape="cancelNotesEditor"
                                />
                                <div class="flex items-center gap-2">
                                    <Bouton
                                        variante="primaire"
                                        taille="petit"
                                        :desactive="savingNotesId === incident.id"
                                        @click="saveNotes(incident.id)"
                                    >
                                        {{ savingNotesId === incident.id ? 'Saving…' : 'Save' }}
                                    </Bouton>
                                    <Bouton variante="discret" taille="petit" @click="cancelNotesEditor">
                                        Cancel
                                    </Bouton>
                                </div>
                            </div>
                        </template>
                        <span v-else class="text-xs text-zinc-700">-</span>
                    </div>
                </template>

                <!-- Pagination (solution 4) -->
                <template v-if="incidents.last_page > 1" #pied>
                    <p class="text-sm text-slate-500">
                        {{ incidents.from }}–{{ incidents.to }} of {{ incidents.total }} incident{{ incidents.total === 1 ? '' : 's' }}
                    </p>
                    <div class="flex items-center gap-1">
                        <button
                            @click="handleIncidentPage(incidents.current_page - 1)"
                            :disabled="incidents.current_page === 1"
                            class="inline-flex items-center justify-center p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-white/10 disabled:opacity-30 disabled:cursor-not-allowed transition-colors max-sm:h-11 max-sm:w-11"
                            aria-label="Previous page"
                        >
                            <Icone nom="chevron-gauche" taille="xs" />
                        </button>

                        <template v-for="(page, i) in visiblePages" :key="page ?? `ellipsis-${i}`">
                            <span v-if="page === null" class="text-slate-600 px-1">…</span>
                            <button
                                v-else
                                @click="handleIncidentPage(page)"
                                :class="['w-8 h-8 max-sm:h-11 max-sm:w-11 rounded-lg text-sm transition-colors', page === incidents.current_page ? 'bg-white/10 text-white font-medium' : 'text-slate-400 hover:text-white hover:bg-white/5']"
                            >
                                {{ page }}
                            </button>
                        </template>

                        <button
                            @click="handleIncidentPage(incidents.current_page + 1)"
                            :disabled="incidents.current_page === incidents.last_page"
                            class="inline-flex items-center justify-center p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-white/10 disabled:opacity-30 disabled:cursor-not-allowed transition-colors max-sm:h-11 max-sm:w-11"
                            aria-label="Next page"
                        >
                            <Icone nom="chevron-droite" taille="xs" />
                        </button>
                    </div>
                </template>
            </Tableau>
            <p v-else class="text-slate-500 text-center py-8">No incidents recorded</p>
        </GlassCard>

        <ResponseTimeChart :chart-data="chartData" :current-period="currentPeriod" :monitor-id="monitor.id" @period-change="handlePeriodChange">
            <template #actions>
                <Bouton variante="danger" taille="petit" @click="showPurgeChecks = true">
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Purge
                </Bouton>
            </template>
        </ResponseTimeChart>

        <GlassCard :title="`Latency Heatmap (last ${heatmapDays} days)`">
            <div class="overflow-x-auto">
                <LatencyHeatmap :data="heatmapData" :days="heatmapDays" />
            </div>
        </GlassCard>

        <GlassCard title="Lighthouse Scores">
            <template #actions>
                <Bouton variante="danger" taille="petit" @click="showPurgeLighthouse = true">
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Purge
                </Bouton>
            </template>
            <LighthouseScores :scores="lighthouseScore" :monitor-id="monitor.id" :monitor-type="monitor.type" />
        </GlassCard>

        <GlassCard v-if="monitor.type === 'http'">
            <LighthouseHistory :history="lighthouseHistory ?? null" :monitor-id="monitor.id" />
        </GlassCard>

        <StrikingDistanceList v-if="monitor.type === 'http'" :opportunities="strikingDistance" />


        <!-- Functional Checks Section -->
        <GlassCard title="Functional Checks">
            <FunctionalChecks :monitor-id="monitor.id" :checks="functionalChecks" />
        </GlassCard>

        <GlassCard v-if="monitor.badge_secret" title="Status Badge">
            <div class="flex flex-wrap items-center gap-4">
                <img :src="`/badge/${monitor.badge_secret}.svg`" :alt="`${monitor.name} uptime badge`" />
                <div class="flex min-w-0 flex-1 items-center gap-2">
                    <code class="min-w-0 flex-1 break-all sm:overflow-x-auto sm:whitespace-nowrap sm:break-normal text-sm text-slate-400 font-mono bg-white/5 px-3 py-2 rounded">{{ badgeMarkdown }}</code>
                    <CopyButton :text="badgeMarkdown" />
                </div>
            </div>
        </GlassCard>
    </div>

    <PurgeDialog
        v-model:show="showPurgeChecks"
        :monitor-id="monitor.id"
        :monitor-name="monitor.name"
        target="checks"
    />
    <PurgeDialog
        v-model:show="showPurgeIncidents"
        :monitor-id="monitor.id"
        :monitor-name="monitor.name"
        target="incidents"
    />
    <PurgeDialog
        v-model:show="showPurgeLighthouse"
        :monitor-id="monitor.id"
        :monitor-name="monitor.name"
        target="lighthouse"
    />

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Monitor"
        :message="`Are you sure you want to delete '${monitor.name}'? This action cannot be undone.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="confirmDelete"
    />

    <Teleport to="body">
        <Transition name="fade">
            <div v-if="showChannelModal" class="fixed inset-0 z-50 flex items-center justify-center p-4" @click.self="closeChannelModal">
                <div class="absolute inset-0 bg-black/60" @click="closeChannelModal" />
                <div ref="channelModalRef" class="relative verre-flottant border border-bord-verre rounded-carte p-6 w-full max-w-sm" role="dialog" aria-modal="true" aria-labelledby="channel-modal-title">
                    <button @click="closeChannelModal" aria-label="Close dialog" class="absolute top-4 right-4 inline-flex items-center justify-center text-slate-400 hover:text-white transition-colors max-sm:min-h-11 max-sm:min-w-11">
                        <Icone nom="fermer" taille="md" />
                    </button>
                    <div v-if="selectedChannel" class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-white/5 border border-white/10 flex items-center justify-center">
                            <Icone :nom="channelIcone(selectedChannel.type)" taille="md" class="text-slate-300" />
                        </div>
                        <div>
                            <h3 id="channel-modal-title" class="text-lg font-semibold text-white">{{ selectedChannel.name }}</h3>
                            <p class="text-sm text-slate-400 uppercase">{{ selectedChannel.type }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.slide-down-enter-active,
.slide-down-leave-active {
    transition: opacity 0.2s ease, transform 0.2s ease;
}
.slide-down-enter-from,
.slide-down-leave-to {
    opacity: 0;
    transform: translateY(-8px);
}
</style>
