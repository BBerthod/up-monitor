<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { Bouton, type ColonneTableau, EtatVide, Icone, ListeDeroulante, Pagination, Tableau, type TriTableau } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import SkeletonIncidentList from '@/Components/SkeletonIncidentList.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import type { SiteScope } from '@/Types/page'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { usePersistentFilters } from '@/Composables/usePersistentFilters'
import { usePageLoading } from '@/Composables/usePageLoading'
import GlassCard from '@/Components/GlassCard.vue'
import BrokeTogether from '@/Components/Incidents/BrokeTogether.vue'
import IncidentDrawer, { type IncidentRow } from '@/Components/Incidents/IncidentDrawer.vue'
import StateDot from '@/Components/StateDot.vue'
import type { Together } from '@/lib/brokeTogether'
import { pageUrl } from '@/lib/pageUrl'
import { TONE_TEXT, incidentState, severityState } from '@/lib/state'
import { clearableLabels, paginationLabels } from '@/lib/radiank-labels'

useRealtimeUpdates({
    onMonitorChecked: ['incidents', 'activeCount', 'together'],
})
import { formatDuration } from '@/lib/format'

const { isLoading } = usePageLoading()

const props = defineProps<{
    incidents: any
    activeCount: number
    /** What else happened around the outages in progress; null when nothing is down. */
    together?: Together | null
    monitors: Array<{ id: number; name: string }>
    causes: Array<{ value: string; label: string }>
    filters: Record<string, string>
}>()

type IncidentFilters = {
    status: string
    cause: string
    monitor_id: string
    from: string
    to: string
    sort: string
    dir: string
}

const { filters } = usePersistentFilters<IncidentFilters>(
    'incidents',
    {
        status: props.filters.status || '',
        cause: props.filters.cause || '',
        monitor_id: props.filters.monitor_id || '',
        from: props.filters.from || '',
        to: props.filters.to || '',
        // Empty: the server's own order, ongoing incidents first, then the most recent.
        sort: props.filters.sort || '',
        dir: props.filters.dir || '',
    },
    'incidents.index',
    undefined,
    // Filter changes only need the incident list + counter, not the full page.
    ['incidents', 'activeCount', 'filters']
)

const colonnes: ColonneTableau[] = [
    { cle: 'monitor_name', libelle: 'Monitor', triable: true, principale: true },
    { cle: 'cause', libelle: 'Cause' },
    { cle: 'severity', libelle: 'Severity' },
    { cle: 'started_at', libelle: 'Started', triable: true },
    { cle: 'duration', libelle: 'Duration', alignement: 'droite' },
]

// Only the columns IncidentController can sort on are sortable.
// Sorting stays on the server and keeps its old behaviour: a new column sorts descending first,
// the current column flips its direction. The table's own cycle (ascending, descending, none) is
// folded into that: its "none" step is the current column flipping from descending back to ascending.
const tri = computed((): TriTableau | null =>
    filters.value.sort ? { cle: filters.value.sort, sens: filters.value.dir === 'asc' ? 'asc' : 'desc' } : null,
)

const onTri = (next: TriTableau | null) => {
    if (next === null) {
        filters.value.dir = 'asc'
    } else if (next.cle === filters.value.sort) {
        filters.value.dir = next.sens
    } else {
        filters.value.sort = next.cle
        filters.value.dir = 'desc'
    }
}

const statusOptions = [
    { libelle: 'Active', valeur: 'active' },
    { libelle: 'Resolved', valeur: 'resolved' },
]

const causeOptions = computed(() => props.causes.map(c => ({ libelle: c.label, valeur: c.value })))

const monitorOptions = computed(() =>
    props.monitors.map(m => ({ libelle: m.name, valeur: String(m.id) }))
)

// Ticks so an ongoing incident's elapsed time stays honest without a reload.
const now = ref(Date.now())
let nowTimer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
    nowTimer = setInterval(() => { now.value = Date.now() }, 1000)
})

onUnmounted(() => {
    if (nowTimer) clearInterval(nowTimer)
})

// An unresolved incident used to render "-", hiding the number the operator
// most wants while it is happening: how long it has been down.
const incidentDuration = (startedAt: string, resolvedAt: string | null) => {
    const end = resolvedAt ? new Date(resolvedAt).getTime() : now.value
    const seconds = Math.max(0, Math.floor((end - new Date(startedAt).getTime()) / 1000))

    return formatDuration(seconds)
}

// One preview drawer for the page, following the selected row by id: a reload that drops it closes the drawer.
// A link can open one incident directly: /incidents?incident=12.
const selectedId = ref<number | null>(Number(new URLSearchParams(usePage().url.split('?')[1]).get('incident')) || null)
const selectedIncident = computed(() => (props.incidents.data as IncidentRow[]).find(i => i.id === selectedId.value) ?? null)
const drawerOpen = computed({
    get: () => selectedIncident.value !== null,
    set: (open: boolean) => { if (!open) selectedId.value = null },
})

const formatDate = (date: string) => {
    return new Date(date).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false })
}

const exportUrl = (format: string) => {
    const params = new URLSearchParams()
    params.set('format', format)
    Object.entries(filters.value).forEach(([k, v]) => { if (v && k !== 'sort' && k !== 'dir') params.set(k, v) })
    return route('incidents.export') + '?' + params.toString()
}

const typeLabels: Record<string, string> = {
    http: 'HTTP',
    ping: 'Ping',
    port: 'Port',
    dns: 'DNS',
}

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isSiteScoped = computed(() => siteScope.value?.mode === 'site')
const hasActiveFilters = computed(() =>
    Boolean(filters.value.status || filters.value.cause || filters.value.monitor_id || filters.value.from || filters.value.to)
)

const incidentPageUrl = (pageNumber: number) =>
    pageUrl(props.incidents.links, pageNumber, route('incidents.index'))

const subtitle = computed(() => {
    if (props.activeCount === 0) return 'Nothing is down right now'
    return `${props.activeCount} ongoing, listed first`
})

const clearFilters = () => {
    Object.assign(filters.value, { status: '', cause: '', monitor_id: '', from: '', to: '' })
}

const durationLabel = (incident: IncidentRow) => {
    const duration = incidentDuration(incident.started_at, incident.resolved_at)
    return incident.resolved_at ? duration : `Ongoing, ${duration}`
}
const causeLabel = (incident: IncidentRow) => incident.cause_label ?? incident.cause?.replace(/_/g, ' ')
const typeLabel = (incident: IncidentRow) => typeLabels[incident.monitor_type ?? ''] ?? incident.monitor_type
</script>

<template>
    <Head title="Incidents" />

    <SkeletonIncidentList v-if="isLoading" />

    <div v-else class="space-y-6">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <PageHeader title="Incidents" :description="subtitle">
            <template #actions>
                <!-- Native link on purpose: Bouton :href would go through Inertia and break the file download. -->
                <a :href="exportUrl('csv')" class="rk-bouton rk-bouton-secondaire">
                    <span class="rk-bouton-contenu">Export CSV</span>
                </a>
            </template>
        </PageHeader>

        <BrokeTogether v-if="together" :together="together" />

        <div class="grid grid-cols-2 items-end gap-2 xl:grid-cols-[1fr_1.4fr_1.8fr_auto]">
            <div class="min-w-0">
                <ListeDeroulante v-model="filters.status" libelle="Status" libelle-integre indication="All" :options="statusOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="min-w-0">
                <ListeDeroulante v-model="filters.cause" libelle="Cause" libelle-integre indication="All" :options="causeOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="min-w-0 max-sm:col-span-2">
                <ListeDeroulante v-model="filters.monitor_id" libelle="Monitor" libelle-integre indication="All" :options="monitorOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="surface-pleine flex min-w-0 items-center gap-2 px-3 max-sm:col-span-2">
                <label for="incidents-from" class="text-sm text-[var(--doux)]">From</label>
                <input id="incidents-from" v-model="filters.from" type="date" class="date-nue min-w-0 max-xl:flex-1" />
                <label for="incidents-to" class="text-sm text-[var(--doux)]">to</label>
                <input id="incidents-to" v-model="filters.to" type="date" class="date-nue min-w-0 max-xl:flex-1" />
            </div>
            <Bouton v-if="hasActiveFilters" variante="discret" class="justify-self-start" @click="clearFilters">Clear filters</Bouton>
        </div>

        <GlassCard :padding="0" class="overflow-hidden">
            <!-- Below 1024px: two lines per incident. The table would stack six labelled rows for each of them. -->
            <ul v-if="incidents.data.length > 0" class="divide-y divide-[var(--bord)] lg:hidden" aria-label="Incidents">
                <li v-for="incident in incidents.data" :key="incident.id">
                    <button
                        type="button"
                        class="flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-[var(--surface-2)] focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-[var(--focus)]"
                        @click="selectedId = incident.id"
                    >
                        <StateDot :tone="incidentState(incident.resolved_at).tone" :label="incidentState(incident.resolved_at).label" class="mt-1.5" />
                        <span class="min-w-0 flex-1">
                            <span class="flex items-start justify-between gap-3 text-sm leading-snug">
                                <span class="min-w-0 font-medium text-[var(--texte)] [overflow-wrap:anywhere]">{{ incident.monitor_name }}</span>
                                <span class="shrink-0 tabular-nums" :class="incident.resolved_at ? 'text-[var(--doux)]' : 'font-medium text-[var(--danger)]'">{{ durationLabel(incident) }}</span>
                            </span>
                            <span class="mt-0.5 block text-[13px] leading-snug text-[var(--doux)]">
                                {{ causeLabel(incident) }}<template v-if="incident.severity">&nbsp;· {{ severityState(incident.severity).label }}</template>&nbsp;·
                                <span class="whitespace-nowrap">{{ formatDate(incident.started_at) }}</span>
                            </span>
                        </span>
                    </button>
                </li>
            </ul>

            <Tableau
                v-if="incidents.data.length > 0"
                class="tableau-nu max-lg:hidden"
                :colonnes="colonnes"
                :lignes="incidents.data"
                cle-ligne="id"
                libelle="Incidents"
                :tri="tri"
                ligne-cliquable
                @update:tri="onTri"
                @ligne="selectedId = $event.id"
            >
                <template #cellule-monitor_name="{ ligne: incident }">
                    <span class="flex min-w-0 items-center gap-3">
                        <StateDot :tone="incidentState(incident.resolved_at).tone" :label="incidentState(incident.resolved_at).label" />
                        <Link :href="route('monitors.show', incident.monitor_id)" class="min-w-0 truncate text-sm font-medium text-[var(--texte)] transition-colors hover:text-accent" :title="incident.monitor_name">
                            {{ incident.monitor_name }}
                        </Link>
                        <span class="shrink-0 text-xs text-[var(--doux)]">{{ typeLabel(incident) }}</span>
                    </span>
                </template>

                <template #cellule-cause="{ ligne: incident }">
                    <span class="text-sm text-[var(--texte)]">{{ causeLabel(incident) }}</span>
                    <span v-if="incident.cause === 'functional' && incident.functional_check_name" class="mt-0.5 block truncate text-xs text-[var(--doux)]">
                        {{ incident.functional_check_name }}
                    </span>
                </template>

                <!-- A resolved incident keeps its severity in plain text: colour is for what is still open. -->
                <template #cellule-severity="{ ligne: incident }">
                    <span v-if="incident.severity" class="text-sm" :class="incident.resolved_at ? 'text-[var(--doux)]' : ['font-medium', TONE_TEXT[severityState(incident.severity).tone]]">{{ severityState(incident.severity).label }}</span>
                    <span v-else class="text-sm text-[var(--doux)]">Not set</span>
                </template>

                <template #cellule-started_at="{ ligne: incident }">
                    <span class="whitespace-nowrap text-sm tabular-nums text-[var(--doux)]">{{ formatDate(incident.started_at) }}</span>
                </template>

                <!-- Duration + Fix action -->
                <template #cellule-duration="{ ligne: incident }">
                    <div class="flex items-center justify-end gap-2">
                        <span
                            class="whitespace-nowrap text-sm tabular-nums"
                            :class="incident.resolved_at ? 'text-[var(--texte)]' : 'font-medium text-[var(--danger)]'"
                            :title="incident.resolved_at ? 'Total downtime' : 'Still down, elapsed so far'"
                        >
                            {{ durationLabel(incident) }}
                        </span>
                        <Link
                            :href="route('incidents.fix', incident.id)"
                            class="puce-tactile flex items-center justify-center w-7 h-7 rounded-controle bg-[var(--surface-2)] hover:bg-accent-fond border border-[var(--bord)] hover:border-accent-trait/40 text-[var(--doux)] hover:text-accent focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)] shrink-0"
                            title="Fix with Claude"
                            :aria-label="`Fix with Claude: incident on ${incident.monitor_name}`"
                        >
                            <!-- Sparkle / wand icon -->
                            <Icone nom="baguette" taille="xs" />
                        </Link>
                    </div>
                </template>
            </Tableau>

            <!-- Empty State -->
            <EtatVide
                v-else-if="isSiteScoped"
                :titre="`No incidents for ${siteScope?.site?.name}`"
                texte="No incidents are linked to monitors scoped to this site."
            >
                <template #action>
                    <Bouton :href="route('incidents.index') + '?site=all'">View all incidents</Bouton>
                </template>
            </EtatVide>
            <EtatVide v-else-if="hasActiveFilters" titre="No matching incidents" texte="No incident matches the current filters.">
                <template #icone><Icone nom="filtre" /></template>
                <template #action><Bouton @click="clearFilters">Clear filters</Bouton></template>
            </EtatVide>
            <EtatVide v-else titre="No incidents yet" texte="Downtime will be listed here as soon as a monitor fails.">
                <template #icone><Icone nom="succes" /></template>
            </EtatVide>
        </GlassCard>

        <IncidentDrawer
            v-model:ouvert="drawerOpen"
            :incident="selectedIncident"
            :duration="selectedIncident ? incidentDuration(selectedIncident.started_at, selectedIncident.resolved_at) : ''"
        />

        <!-- Pagination -->
        <div v-if="incidents.last_page > 1" class="flex justify-center pt-4">
            <Pagination
                :page="incidents.current_page"
                :nombre-pages="incidents.last_page"
                :lien="incidentPageUrl"
                libelle="Incidents pages"
                v-bind="paginationLabels"
            />
        </div>
    </div>
</template>
