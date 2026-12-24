<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { EtatVide, Etiquette, Icone, ListeDeroulante } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import StateDot from '@/Components/StateDot.vue'
import IssueList, { type IssueItem, type IssueOverride } from '@/Components/Events/IssueList.vue'
import { eventLevelState, etiquetteTon } from '@/lib/state'
import { clearableLabels } from '@/lib/radiank-labels'
import { usePersistentFilters } from '@/Composables/usePersistentFilters'

interface IngestSource {
    id: number
    name: string
}

interface IngestEventItem {
    id: number
    source_id: number
    source_name: string
    type: string
    level: string
    message: string
    context: Record<string, unknown> | null
    occurred_at: string
}

interface LevelOption {
    value: string
    label: string
}

interface TypeOption {
    value: string
    label: string
}

interface CursorPage<T> {
    data: T[]
    next_cursor: string | null
    prev_cursor: string | null
    next_page_url: string | null
    prev_page_url: string | null
}

const props = defineProps<{
    events: CursorPage<IngestEventItem>
    issues: CursorPage<IssueItem>
    sources: IngestSource[]
    alertCount: number
    levels: LevelOption[]
    types: TypeOption[]
    statuses: LevelOption[]
    filters: Record<string, string | null>
}>()

type EventFilters = {
    view: string
    status: string
    source_id: string
    level: string
    type: string
    from: string
    to: string
    issue_id: string
}

const { filters } = usePersistentFilters<EventFilters>(
    'ingest-events',
    {
        view: props.filters.view || 'issues',
        status: props.filters.status || 'open',
        source_id: props.filters.source_id || '',
        level: props.filters.level || '',
        type: props.filters.type || '',
        from: props.filters.from || '',
        to: props.filters.to || '',
        issue_id: props.filters.issue_id || '',
    },
    'events.index',
    undefined,
    // Filter changes only need the lists + counters, not the full page.
    ['events', 'issues', 'alertCount', 'filters'],
    // A drill-down on one issue is a link, not a preference to restore.
    ['issue_id']
)

// View switch: issues grouped by fingerprint, or the raw event stream.
const VIEW_OPTIONS = [
    { key: 'issues', label: 'Issues' },
    { key: 'raw', label: 'Raw stream' },
]
const viewLabels = VIEW_OPTIONS.map(o => o.label)
const viewModel = computed({
    get: () => VIEW_OPTIONS.find(o => o.key === filters.value.view)?.label ?? viewLabels[0],
    set: (label: string) => {
        const option = VIEW_OPTIONS.find(o => o.label === label)
        if (!option) return
        filters.value.view = option.key
        // Leaving the raw stream drops its one-issue drill-down.
        if (option.key === 'issues') filters.value.issue_id = ''
    },
})

const isRawView = computed(() => filters.value.view === 'raw')
const hasActiveRawFilters = computed(() =>
    Boolean(filters.value.source_id || filters.value.level || filters.value.type || filters.value.from || filters.value.to || filters.value.issue_id)
)

const STATUS_LABELS: Record<string, string> = {
    open: 'Open',
    resolved: 'Resolved',
    ignored: 'Ignored',
    all: 'All',
}
const statusKeys = computed(() => [...props.statuses.map(s => s.value), 'all'])
const statusLabels = computed(() => statusKeys.value.map(k => STATUS_LABELS[k] ?? k))
const statusModel = computed({
    get: () => STATUS_LABELS[filters.value.status] ?? statusLabels.value[0],
    set: (label: string) => {
        const key = statusKeys.value.find(k => (STATUS_LABELS[k] ?? k) === label)
        if (key) filters.value.status = key
    },
})

const EMPTY_ISSUES: Record<string, string> = {
    open: 'No open issues',
    resolved: 'No resolved issues',
    ignored: 'No ignored issues',
    all: 'No issues',
}

const emptyIssuesText = computed(() =>
    filters.value.status === 'open'
        ? 'Errors reported by your ingest sources are grouped here as issues.'
        : 'Try another status filter to see more issues.',
)

// Row click: the raw stream of that one issue, every other filter cleared.
const openIssue = (issue: IssueItem) => {
    filters.value.view = 'raw'
    filters.value.issue_id = String(issue.id)
    filters.value.source_id = ''
    filters.value.level = ''
    filters.value.type = ''
    filters.value.from = ''
    filters.value.to = ''
}

const pager = computed(() => (isRawView.value ? props.events : props.issues))

// Real-time updates via Reverb
const page = usePage()
const Echo = (window as any).Echo
const teamId = (page.props as any).auth?.team?.id

let echoChannel: any = null

// One reload per event turns a burst (a chatty source, serial job failures)
// into a request storm and constant re-renders. Throttle trailing-edge: the
// first event of a quiet period refreshes promptly, then at most one refresh
// per window regardless of how many land.
const RELOAD_THROTTLE_MS = 5000
let reloadTimer: ReturnType<typeof setTimeout> | null = null
let lastReloadAt = 0

const scheduleReload = () => {
    if (reloadTimer) return

    const wait = Math.max(0, lastReloadAt + RELOAD_THROTTLE_MS - Date.now())

    reloadTimer = setTimeout(() => {
        reloadTimer = null
        lastReloadAt = Date.now()
        router.reload({ only: [isRawView.value ? 'events' : 'issues', 'alertCount'] })
    }, wait)
}

// Counts and dates pushed over the websocket for a row already on screen;
// cleared as soon as the server sends a fresh `issues` payload.
const liveOverrides = ref<Record<number, IssueOverride>>({})

watch(() => props.issues, () => {
    liveOverrides.value = {}
})

interface IngestEventPayload {
    issue_id?: number | null
    occurrences?: number | null
    level?: string
    occurred_at?: string
}

const onIngestEvent = (payload: IngestEventPayload = {}) => {
    if (isRawView.value) {
        scheduleReload()
        return
    }

    const row = props.issues.data.find(i => i.id === payload.issue_id)
    if (row && row.status === 'open' && typeof payload.occurrences === 'number' && payload.occurred_at) {
        liveOverrides.value = {
            ...liveOverrides.value,
            [row.id]: { occurrences: payload.occurrences, last_seen_at: payload.occurred_at },
        }
        // Critical events also move the 24h alert counter.
        if (!isUrgent(payload.level ?? '')) return
    }

    scheduleReload()
}

onMounted(() => {
    if (!Echo || !teamId) return
    echoChannel = Echo.private(`team.${teamId}`)
        .listen('.ingest.event.received', onIngestEvent)
})

onUnmounted(() => {
    if (reloadTimer) clearTimeout(reloadTimer)
    if (echoChannel) {
        // Detach only this page's listener — the team channel is shared with
        // useRealtimeUpdates subscribers; leaving it would drop theirs too.
        echoChannel.stopListening('.ingest.event.received')
    }
})

// Expanded context rows
const expandedEvents = ref<Set<number>>(new Set())

const toggleExpand = (id: number) => {
    if (expandedEvents.value.has(id)) {
        expandedEvents.value.delete(id)
    } else {
        expandedEvents.value.add(id)
    }
}

// Level styles
// critical and emergency are the two levels that call for attention at once: they pulse.
const isUrgent = (level: string): boolean => level === 'critical' || level === 'emergency'

const sourceOptions = computed(() =>
    props.sources.map(s => ({ libelle: s.name, valeur: String(s.id) }))
)
const levelOptions = computed(() => props.levels.map(l => ({ libelle: l.label, valeur: l.value })))
const typeOptions = computed(() => props.types.map(t => ({ libelle: t.label, valeur: t.value })))

const formatDate = (iso: string) => {
    return new Date(iso).toLocaleString('en-US', {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    })
}
</script>

<template>
    <Head title="Events" />

    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <PageHeader title="Events" description="Application logs, job failures, and health checks.">
            </PageHeader>
            <Etiquette v-if="alertCount > 0" ton="danger" point class="shrink-0 w-fit">{{ alertCount }} critical in 24h</Etiquette>
        </div>

        <!-- Filters -->
        <GlassCard :padding="4" class="flex flex-wrap items-center gap-3">
            <SegmentedControl v-model="viewModel" :options="viewLabels" class="max-w-full" />
            <SegmentedControl v-if="!isRawView" v-model="statusModel" :options="statusLabels" class="max-w-full" />
            <button
                v-if="isRawView && filters.issue_id"
                type="button"
                class="puce-tactile inline-flex h-9 items-center gap-1.5 rounded-controle border border-[var(--bord)] px-2.5 text-sm text-[var(--texte)] hover:bg-[var(--surface-2)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
                :aria-label="`Remove the filter on issue #${filters.issue_id}`"
                @click="filters.issue_id = ''"
            >
                Issue #{{ filters.issue_id }}
                <Icone nom="fermer" taille="xs" />
            </button>
            <div class="w-full sm:w-auto sm:max-w-xs min-w-0">
                <ListeDeroulante v-model="filters.source_id" libelle="Source" libelle-integre indication="All" :options="sourceOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="w-full sm:w-auto sm:max-w-xs min-w-0">
                <ListeDeroulante v-model="filters.level" libelle="Level" libelle-integre indication="All" :options="levelOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="w-full sm:w-auto sm:max-w-xs min-w-0">
                <ListeDeroulante v-model="filters.type" libelle="Type" libelle-integre indication="All" :options="typeOptions" effacable v-bind="clearableLabels" />
            </div>
            <template v-if="isRawView">
                <div class="h-4 w-px bg-[var(--bord)] mx-2 hidden md:block"></div>
                <div class="flex items-center gap-2 max-sm:w-full">
                    <input
                        v-model="filters.from"
                        type="date"
                        class="rk-saisie w-auto min-w-0 max-sm:flex-1"
                    />
                    <span class="text-[var(--faible)]" aria-hidden="true">-</span>
                    <input
                        v-model="filters.to"
                        type="date"
                        class="rk-saisie w-auto min-w-0 max-sm:flex-1"
                    />
                </div>
            </template>
        </GlassCard>

        <!-- Issues list -->
        <GlassCard v-if="!isRawView" :padding="0" class="overflow-hidden">
            <IssueList v-if="issues.data.length > 0" :issues="issues.data" :overrides="liveOverrides" @open="openIssue" />
            <EtatVide
                v-else
                :titre="EMPTY_ISSUES[filters.status] ?? 'No issues'"
                :texte="emptyIssuesText"
            />
        </GlassCard>

        <!-- Events List -->
        <GlassCard v-else :padding="0" class="overflow-hidden">
            <div
                v-for="event in events.data"
                :key="event.id"
                class="group border-b border-[var(--bord)] last:border-b-0 hover:bg-[var(--surface-2)] transition-colors"
                :class="{
                    'bg-[var(--danger-fond)]': event.level === 'critical' || event.level === 'emergency',
                    'bg-transparent': event.level !== 'critical' && event.level !== 'emergency',
                }"
            >
                <div
                    class="flex items-start gap-3 px-4 py-3 cursor-pointer"
                    @click="toggleExpand(event.id)"
                >
                    <!-- Level dot -->
                    <div class="shrink-0 mt-1.5">
                        <StateDot :tone="eventLevelState(event.level).tone" :label="eventLevelState(event.level).label" :pulse="isUrgent(event.level)" decorative />
                    </div>

                    <!-- Content -->
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap mb-1">
                            <Etiquette :ton="etiquetteTon(eventLevelState(event.level).tone)" class="w-fit">{{ eventLevelState(event.level).label }}</Etiquette>
                            <Etiquette ton="attenue" class="w-fit">{{ event.type.replace('_', ' ') }}</Etiquette>
                            <span class="text-xs text-[var(--faible)] font-medium">{{ event.source_name }}</span>
                        </div>
                        <p class="text-sm text-[var(--texte)] truncate">{{ event.message }}</p>
                    </div>

                    <!-- Time + expand icon -->
                    <div class="shrink-0 flex items-center gap-3">
                        <span class="text-xs text-[var(--doux)] font-mono whitespace-nowrap">{{ formatDate(event.occurred_at) }}</span>
                        <Icone nom="chevron-bas" taille="xs" :class="['text-[var(--faible)] transition-transform', expandedEvents.has(event.id) ? 'rotate-180' : '']" />
                    </div>
                </div>

                <!-- Expanded context -->
                <div v-if="expandedEvents.has(event.id)" class="px-4 pb-4 border-t border-[var(--bord)] mt-0">
                    <div class="mt-3 space-y-2">
                        <p class="text-sm text-[var(--texte)] break-words">{{ event.message }}</p>
                        <div v-if="event.context" class="mt-2">
                            <p class="text-xs text-[var(--doux)] mb-1">Context</p>
                            <pre class="text-xs text-[var(--texte)] bg-[var(--surface-2)] border border-[var(--bord)] p-3 rounded-controle overflow-x-auto rk-defilement-discret font-mono">{{ JSON.stringify(event.context, null, 2) }}</pre>
                        </div>
                    </div>
                </div>
            </div>

            <EtatVide
                v-if="events.data.length === 0"
                titre="No events found matching current filters."
                :texte="hasActiveRawFilters ? 'Try widening the date range or clearing active filters.' : 'No event has been recorded yet.'"
            />
        </GlassCard>

        <!-- Cursor Pagination -->
        <div v-if="pager.next_page_url || pager.prev_page_url" class="flex justify-between items-center pt-4">
            <!-- Native links on purpose: Bouton :href would go through Inertia instead of keeping the original full-page load. -->
            <a v-if="pager.prev_page_url" :href="pager.prev_page_url" class="rk-bouton rk-bouton-secondaire">
                <span class="rk-bouton-contenu">&larr; Newer</span>
            </a>
            <span v-else class="px-4 py-2 text-sm text-[var(--faible)]">Newest</span>

            <a v-if="pager.next_page_url" :href="pager.next_page_url" class="rk-bouton rk-bouton-secondaire">
                <span class="rk-bouton-contenu">Older &rarr;</span>
            </a>
            <span v-else class="px-4 py-2 text-sm text-[var(--faible)]">Oldest</span>
        </div>
    </div>
</template>
