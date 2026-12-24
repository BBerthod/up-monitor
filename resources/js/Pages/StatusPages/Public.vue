<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { Bouton, EtatVide, Icone } from '../../../theme/src/vue'
import StatusPageLayout from '@/Layouts/StatusPageLayout.vue'
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { formatDuration } from '@/lib/format'

defineOptions({ layout: StatusPageLayout })

type DayState = 'up' | 'partial' | 'down' | 'no_data'
type OverallStatus = 'operational' | 'degraded' | 'partial_outage' | 'major_outage'

interface DayIncident {
    cause_label: string
    started_at: string
    resolved_at: string | null
    duration_seconds: number
    ongoing: boolean
}

interface Day {
    date: string
    uptime: number | null
    status: DayState
    incidents: DayIncident[]
}

interface Monitor {
    id: number
    name: string
    current_status: 'up' | 'down' | 'unknown'
    response_time_ms: number | null
    uptime_30d: number | null
    uptime_90d: number | null
    measured_days: number
    daily_breakdown: Day[]
}

interface Incident {
    id: number
    monitor_name: string | null
    cause: string
    cause_label: string
    started_at: string
    resolved_at: string | null
    duration_seconds: number
}

const props = defineProps<{
    statusPage: { name: string; description: string | null; theme: 'dark' | 'light' }
    monitors: Monitor[]
    activeIncidents: Incident[]
    pastIncidents: Incident[]
    past_incident_days: number
    overall_status: OverallStatus
    summary: { total: number; down: number }
    days_since_last_incident: number | null
    generated_at: string
    meta: { canonical: string; description: string }
}>()

// ─── Theme ──────────────────────────────────────────────────────────────────
// The page follows the design system tokens. Light or dark comes from <html>
// (set before first paint from the page setting, or the visitor's system when
// the setting is "auto"), so the classes below never branch on the theme.

const t = {
    panel: 'carte',
    divide: 'divide-bord',
    text: 'text-texte',
    muted: 'text-doux',
    faint: 'text-faible',
    label: 'text-doux',
    onRelief: 'text-doux',
    tip: 'surface-flottante border border-[var(--bord)] text-texte',
    ring: 'focus-visible:ring-accent',
}

// ─── Banner: one sentence, coloured only when something is wrong ────────────

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

const banner = computed(() => {
    const { total, down } = props.summary
    if (total === 0) return { tone: 'none' as const, title: 'No service is monitored here yet', detail: null }
    switch (props.overall_status) {
        case 'major_outage':
            return {
                tone: 'down' as const,
                title: 'Major outage',
                detail: total === 1 ? 'The service is down' : `All ${plural(total, 'service')} are down`,
            }
        case 'partial_outage':
            return {
                tone: 'down' as const,
                title: 'Partial outage',
                detail: `${down} of ${plural(total, 'service')} down`,
            }
        case 'degraded':
            return {
                tone: 'warn' as const,
                title: 'Degraded service',
                detail: `${plural(props.activeIncidents.length, 'incident')} under investigation`,
            }
        default:
            return { tone: 'ok' as const, title: 'All systems operational', detail: null }
    }
})

const bannerClass = computed(() => {
    if (banner.value.tone === 'down') return 'bg-danger-fond'
    if (banner.value.tone === 'warn') return 'bg-alerte-fond'
    // Healthy or empty stays plain: the tint signals a problem.
    return ''
})

const bannerIconClass = computed(() => {
    if (banner.value.tone === 'down') return 'text-danger'
    if (banner.value.tone === 'warn') return 'text-alerte'
    if (banner.value.tone === 'none') return t.muted
    return 'text-succes'
})

// ─── Formatting ─────────────────────────────────────────────────────────────

const timeFmt = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC' })
const dayFmt = new Intl.DateTimeFormat('en-US', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
const shortDayFmt = new Intl.DateTimeFormat('en-US', { day: 'numeric', month: 'short', timeZone: 'UTC' })

const formatTime = (iso: string) => timeFmt.format(new Date(iso))
const formatDay = (date: string) => dayFmt.format(new Date(`${date}T00:00:00Z`))
const formatShortDay = (iso: string) => shortDayFmt.format(new Date(iso))

// The hour alone would mislead for an incident that started before today.
const formatSince = (iso: string) =>
    iso.slice(0, 10) === props.generated_at.slice(0, 10) ? formatTime(iso) : `${formatShortDay(iso)}, ${formatTime(iso)}`

const formatUptime = (value: number | null, digits = 2) => (value === null ? '—' : `${value.toFixed(digits)}%`)

// ─── Service status word ────────────────────────────────────────────────────

function statusWord(monitor: Monitor) {
    if (monitor.current_status === 'down') return { label: 'Down', cls: 'text-danger' }
    if (monitor.current_status === 'unknown') return { label: 'No data', cls: t.faint }
    return { label: 'Operational', cls: t.muted }
}

// ─── Service list ───────────────────────────────────────────────────────────
// What is down comes first, the rest keeps the order chosen by the owner. A long list turns compact
// and stops at a first page: a visitor looks for what is broken, not for the 130th green row.

const COMPACT_FROM = 13
const FIRST_PAGE = 24
const showAll = ref(false)

const isCompact = computed(() => props.monitors.length >= COMPACT_FROM)
const ordered = computed(() => [
    ...props.monitors.filter((m) => m.current_status === 'down'),
    ...props.monitors.filter((m) => m.current_status !== 'down'),
])
const visibleMonitors = computed(() => {
    if (showAll.value || ordered.value.length <= FIRST_PAGE + 6) return ordered.value
    const downCount = ordered.value.filter((m) => m.current_status === 'down').length
    return ordered.value.slice(0, Math.max(FIRST_PAGE, downCount))
})

// ─── 90-day strip ───────────────────────────────────────────────────────────
// Mobile shows the last 30 days (cells stay usable by touch), sm+ shows 90.

const MOBILE_DAYS = 30
const isWide = ref(true)
let mql: MediaQueryList | null = null
const syncWidth = () => { isWide.value = mql?.matches ?? true }

onMounted(() => {
    mql = window.matchMedia('(min-width: 640px)')
    syncWidth()
    mql.addEventListener('change', syncWidth)
    document.addEventListener('pointerdown', onOutsidePointer)
})
onBeforeUnmount(() => {
    mql?.removeEventListener('change', syncWidth)
    document.removeEventListener('pointerdown', onOutsidePointer)
})

const firstVisible = (m: Monitor) => (isWide.value ? 0 : Math.max(0, m.daily_breakdown.length - MOBILE_DAYS))

function cellClass(day: Day): string {
    switch (day.status) {
        case 'up':
            return 'bg-etat-ok/60'
        case 'partial':
            return 'bg-etat-avert'
        case 'down':
            return 'bg-etat-erreur'
        default:
            return 'cell-no-data'
    }
}

function dayLabel(day: Day): string {
    const parts = [formatDay(day.date)]
    parts.push(day.uptime === null ? 'no data' : `${day.uptime.toFixed(2)}% uptime`)
    if (day.incidents.length === 0) {
        if (day.uptime !== null) parts.push('no incidents')
    } else {
        for (const i of day.incidents) {
            parts.push(`${i.cause_label}, ${formatDuration(i.duration_seconds)}${i.ongoing ? ' (ongoing)' : ''}`)
        }
    }
    return parts.join(' — ')
}

// One tooltip at a time. Hover, keyboard focus and tap all drive the same state.
const active = ref<{ monitorId: number; index: number; pinned: boolean } | null>(null)
// Roving tabindex: each strip is a single tab stop, arrows move inside it (default: today).
const focusIndex = reactive<Record<number, number>>({})

const tabIndexFor = (m: Monitor, i: number) => {
    const current = focusIndex[m.id] ?? m.daily_breakdown.length - 1
    return current === i ? 0 : -1
}

function show(m: Monitor, i: number, pinned = false) {
    active.value = { monitorId: m.id, index: i, pinned }
}

function hide(m: Monitor) {
    if (active.value?.monitorId === m.id && !active.value.pinned) active.value = null
}

function toggle(m: Monitor, i: number) {
    const a = active.value
    if (a && a.monitorId === m.id && a.index === i && a.pinned) active.value = null
    else show(m, i, true)
}

function onOutsidePointer(e: PointerEvent) {
    if (!(e.target as HTMLElement | null)?.closest('[data-strip]')) active.value = null
}

function onKey(e: KeyboardEvent, m: Monitor, i: number) {
    const last = m.daily_breakdown.length - 1
    const first = firstVisible(m)
    let next = i
    if (e.key === 'ArrowRight') next = Math.min(last, i + 1)
    else if (e.key === 'ArrowLeft') next = Math.max(first, i - 1)
    else if (e.key === 'Home') next = first
    else if (e.key === 'End') next = last
    else if (e.key === 'Escape') {
        active.value = null
        return
    } else return

    e.preventDefault()
    focusIndex[m.id] = next
    const strip = (e.currentTarget as HTMLElement).parentElement
    ;(strip?.children[next] as HTMLElement | undefined)?.focus()
}

function onFocus(m: Monitor, i: number) {
    focusIndex[m.id] = i
    show(m, i)
}

const activeDay = (m: Monitor): Day | null =>
    active.value?.monitorId === m.id ? m.daily_breakdown[active.value.index] ?? null : null

// Tooltip anchored above the cell, clamped so it never leaves the strip.
function tipStyle(m: Monitor) {
    if (!active.value || active.value.monitorId !== m.id) return {}
    const first = firstVisible(m)
    const count = m.daily_breakdown.length - first
    const pct = ((active.value.index - first + 0.5) / count) * 100
    return { left: `clamp(8rem, ${pct}%, calc(100% - 8rem))` }
}

// ─── Incident summary line ──────────────────────────────────────────────────

// Absence of incidents stated as a fact, over the longest window we can vouch for.
const quietSentence = computed(() => {
    const days = props.days_since_last_incident
    const window = days !== null && days > props.past_incident_days ? days : props.past_incident_days
    return `No incidents reported in the past ${window} days.`
})

// ─── SEO ────────────────────────────────────────────────────────────────────

const pageTitle = computed(() => `${props.statusPage.name} status`)
</script>

<template>
    <Head :title="pageTitle">
        <meta head-key="description" name="description" :content="meta.description" />
        <link head-key="canonical" rel="canonical" :href="meta.canonical" />
        <meta head-key="og:title" property="og:title" :content="pageTitle" />
        <meta head-key="og:description" property="og:description" :content="meta.description" />
        <meta head-key="og:type" property="og:type" content="website" />
        <meta head-key="og:url" property="og:url" :content="meta.canonical" />
    </Head>

    <div class="space-y-8">
        <header>
            <h1 class="text-2xl font-semibold sm:text-[32px] sm:leading-tight" :class="t.text">{{ statusPage.name }}</h1>
            <p v-if="statusPage.description" class="mt-2 text-[15px]" :class="t.onRelief">{{ statusPage.description }}</p>
        </header>

        <!-- Overall state: one sentence -->
        <section
            aria-live="polite"
            class="carte flex items-start gap-3 px-4 py-4 sm:items-center sm:px-5"
            :class="bannerClass"
        >
            <Icone :nom="monitors.length === 0 ? 'info' : banner.tone === 'ok' ? 'succes' : 'alerte'" taille="md" class="mt-0.5 sm:mt-0" :class="bannerIconClass" />
            <p class="text-base font-medium sm:text-lg" :class="t.text">
                {{ banner.title }}<template v-if="banner.detail"><span :class="t.muted"> — {{ banner.detail }}</span></template>
            </p>
        </section>

        <!-- Active incidents first -->
        <section v-if="activeIncidents.length > 0" aria-labelledby="active-incidents">
            <h2 id="active-incidents" class="mb-3 text-base font-medium" :class="t.text">Active incidents</h2>
            <ul class="carte divide-y p-0" :class="t.divide">
                <li v-for="incident in activeIncidents" :key="incident.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                    <div class="min-w-0">
                        <p class="font-medium" :class="t.text">
                            <span class="mr-2 inline-block h-2 w-2 rounded-[2px] bg-etat-erreur align-middle" aria-hidden="true" />{{ incident.monitor_name }}
                        </p>
                        <p class="mt-0.5 text-sm" :class="t.muted">{{ incident.cause_label }}</p>
                    </div>
                    <p class="shrink-0 font-mono text-[13px] tabular-nums" :class="t.muted">
                        since {{ formatSince(incident.started_at) }} UTC · <span :class="t.text">{{ formatDuration(incident.duration_seconds) }}</span>
                    </p>
                </li>
            </ul>
        </section>

        <!-- Services -->
        <section aria-labelledby="services">
            <div class="mb-3 flex items-baseline justify-between gap-4">
                <h2 id="services" class="text-base font-medium" :class="t.text">Services</h2>
                <p v-if="monitors.length" class="text-[13px]" :class="t.onRelief">Uptime over the last {{ isWide ? 90 : MOBILE_DAYS }} days</p>
            </div>

            <div v-if="monitors.length === 0" class="carte">
                <EtatVide titre="No services listed" texte="The services followed on this page will appear here." />
            </div>

            <ul v-else class="carte divide-y p-0" :class="t.divide">
                <li
                    v-for="monitor in visibleMonitors"
                    :key="monitor.id"
                    data-testid="service"
                    class="px-4 sm:px-5"
                    :class="isCompact ? 'py-3 sm:grid sm:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] sm:items-center sm:gap-6' : 'py-4'"
                >
                    <div class="flex items-baseline justify-between gap-4" :class="isCompact ? 'sm:items-center' : ''">
                        <h3 class="min-w-0 font-medium [overflow-wrap:anywhere]" :class="t.text">{{ monitor.name }}</h3>
                        <span class="shrink-0 text-sm" :class="statusWord(monitor).cls">{{ statusWord(monitor).label }}</span>
                    </div>

                    <div class="relative" :class="isCompact ? 'mt-2 sm:mt-0' : 'mt-3'" data-strip>
                        <div
                            role="group"
                            :aria-label="`Daily uptime of ${monitor.name}. Use arrow keys to move between days.`"
                            class="flex gap-[2px]"
                            :class="isCompact ? 'h-5' : 'h-8'"
                            @mouseleave="hide(monitor)"
                        >
                            <button
                                v-for="(day, i) in monitor.daily_breakdown"
                                :key="day.date"
                                type="button"
                                :tabindex="tabIndexFor(monitor, i)"
                                :aria-label="dayLabel(day)"
                                :aria-describedby="activeDay(monitor) === day ? `tip-${monitor.id}` : undefined"
                                class="h-full min-w-0 flex-1 rounded-[1px] transition-opacity focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-0"
                                :class="[
                                    cellClass(day),
                                    t.ring,
                                    i < monitor.daily_breakdown.length - MOBILE_DAYS ? 'hidden sm:block' : '',
                                    activeDay(monitor) && activeDay(monitor) !== day ? 'opacity-60' : '',
                                ]"
                                @mouseenter="show(monitor, i)"
                                @focus="onFocus(monitor, i)"
                                @blur="hide(monitor)"
                                @click="toggle(monitor, i)"
                                @keydown="onKey($event, monitor, i)"
                            />
                        </div>

                        <div
                            v-if="activeDay(monitor)"
                            :id="`tip-${monitor.id}`"
                            role="tooltip"
                            class="pointer-events-none absolute bottom-full z-10 mb-2 w-64 -translate-x-1/2 rounded-carte px-3 py-2.5 text-[13px]"
                            :class="t.tip"
                            :style="tipStyle(monitor)"
                        >
                            <p class="font-medium">{{ formatDay(activeDay(monitor)!.date) }}</p>
                            <p class="mt-0.5 font-mono tabular-nums" :class="t.muted">
                                {{ activeDay(monitor)!.uptime === null ? 'No data recorded' : `${activeDay(monitor)!.uptime!.toFixed(2)}% uptime` }}
                            </p>
                            <ul v-if="activeDay(monitor)!.incidents.length" class="mt-2 space-y-1 border-t border-bord pt-2">
                                <li v-for="(incident, k) in activeDay(monitor)!.incidents" :key="k" class="flex items-baseline justify-between gap-3">
                                    <span class="min-w-0">
                                        <span
                                            class="mr-1.5 inline-block h-1.5 w-1.5 rounded-[1px] align-middle"
                                            :class="incident.ongoing ? 'bg-etat-erreur' : 'bg-etat-avert'"
                                            aria-hidden="true"
                                        />{{ incident.cause_label }}
                                    </span>
                                    <span class="shrink-0 font-mono tabular-nums" :class="t.muted"><template v-if="incident.ongoing">ongoing · </template>{{ formatDuration(incident.duration_seconds) }}</span>
                                </li>
                            </ul>
                            <p v-else-if="activeDay(monitor)!.uptime !== null" class="mt-1" :class="t.faint">No incidents</p>
                        </div>
                    </div>

                    <div v-if="!isCompact" class="mt-2 flex items-center justify-between gap-3 text-xs" :class="t.muted">
                        <span>{{ isWide ? 90 : MOBILE_DAYS }} days ago</span>
                        <span class="flex gap-3 tabular-nums">
                            <span title="Uptime over the last 30 days">30d <span :class="t.muted">{{ formatUptime(monitor.uptime_30d) }}</span></span>
                            <span :title="monitor.measured_days < 90 ? `Measured over ${monitor.measured_days} days of data` : 'Uptime over the last 90 days'">
                                90d <span :class="t.muted">{{ formatUptime(monitor.uptime_90d) }}</span>
                            </span>
                        </span>
                        <span>Today</span>
                    </div>
                </li>
            </ul>

            <div v-if="visibleMonitors.length < monitors.length" class="mt-3 flex justify-center">
                <Bouton @click="showAll = true">Show all {{ monitors.length }} services</Bouton>
            </div>

            <div v-if="monitors.length" class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs" :class="t.onRelief" aria-hidden="true">
                <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-[1px] bg-etat-ok/60" />No issues</span>
                <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-[1px] bg-etat-avert" />Incident</span>
                <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-[1px] bg-etat-erreur" />Outage</span>
                <span class="inline-flex items-center gap-1.5"><span class="cell-no-data h-2.5 w-2.5 rounded-[1px]" />No data</span>
            </div>
        </section>

        <!-- Past incidents -->
        <section aria-labelledby="past-incidents">
            <div class="mb-3 flex items-baseline justify-between gap-4">
                <h2 id="past-incidents" class="text-base font-medium" :class="t.text">Past incidents</h2>
                <p v-if="pastIncidents.length" class="text-[13px]" :class="t.onRelief">Last {{ past_incident_days }} days</p>
            </div>

            <ul v-if="pastIncidents.length" class="carte divide-y p-0" :class="t.divide">
                <li v-for="incident in pastIncidents" :key="incident.id" class="grid gap-1 px-4 py-3 sm:grid-cols-[5.5rem_1fr_auto] sm:items-baseline sm:gap-4">
                    <time :datetime="incident.started_at" class="font-mono text-[13px] tabular-nums" :class="t.muted">{{ formatShortDay(incident.started_at) }}</time>
                    <p class="min-w-0">
                        <span class="font-medium" :class="t.text">{{ incident.monitor_name }}</span>
                        <span :class="t.muted"> — {{ incident.cause_label }}</span>
                    </p>
                    <p class="font-mono text-[13px] tabular-nums" :class="t.muted">
                        {{ formatTime(incident.started_at) }}–{{ formatTime(incident.resolved_at!) }} UTC · <span :class="t.text">{{ formatDuration(incident.duration_seconds) }}</span>
                    </p>
                </li>
            </ul>
            <p v-else class="carte px-4 py-4 text-sm" :class="t.muted">
                {{ activeIncidents.length ? `No resolved incidents in the past ${past_incident_days} days.` : quietSentence }}
            </p>
        </section>
    </div>
</template>

<style>
/* Days without any check (monitor not created yet, pruned data): a faint hatch,
   clearly different from a measured day. */
.status-page .cell-no-data {
    background-color: var(--surface-2);
    background-image: repeating-linear-gradient(135deg, color-mix(in srgb, var(--faible) 40%, transparent) 0 1px, transparent 1px 4px);
}
</style>
