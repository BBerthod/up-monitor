<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { type ColonneTableau, Etiquette, Icone, ListeDeroulante, Tableau, type TriTableau } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import SkeletonIncidentList from '@/Components/SkeletonIncidentList.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import type { SiteScope } from '@/Types/page'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { usePersistentFilters } from '@/Composables/usePersistentFilters'
import { usePageLoading } from '@/Composables/usePageLoading'
import SeverityBadge from '@/Components/SeverityBadge.vue'
import GlassCard from '@/Components/GlassCard.vue'
import { incidentState, etiquetteTon } from '@/lib/state'
import { clearableLabels } from '@/lib/radiank-labels'

useRealtimeUpdates({
    onMonitorChecked: ['incidents', 'activeCount'],
})
import { formatElapsed } from '@/lib/format'

const { isLoading } = usePageLoading()

const props = defineProps<{
    incidents: any
    activeCount: number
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
        sort: props.filters.sort || 'started_at',
        dir: props.filters.dir || 'desc',
    },
    'incidents.index',
    undefined,
    // Filter changes only need the incident list + counter, not the full page.
    ['incidents', 'activeCount', 'filters']
)

const colonnes: ColonneTableau[] = [
    { cle: 'status', libelle: 'Status' },
    { cle: 'monitor_name', libelle: 'Monitor', triable: true, principale: true },
    { cle: 'cause', libelle: 'Cause', triable: true },
    { cle: 'severity', libelle: 'Severity' },
    { cle: 'started_at', libelle: 'Started', triable: true },
    { cle: 'duration', libelle: 'Duration', triable: true, alignement: 'droite' },
]

// Sorting stays on the server and keeps its old behaviour: a new column sorts descending first,
// the current column flips its direction. The table's own cycle (ascending, descending, none) is
// folded into that: its "none" step is the current column flipping from descending back to ascending.
const tri = computed((): TriTableau => ({ cle: filters.value.sort, sens: filters.value.dir === 'asc' ? 'asc' : 'desc' }))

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
const formatDuration = (startedAt: string, resolvedAt: string | null) => {
    const end = resolvedAt ? new Date(resolvedAt).getTime() : now.value
    const seconds = Math.max(0, Math.floor((end - new Date(startedAt).getTime()) / 1000))

    return formatElapsed(seconds)
}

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
</script>

<template>
    <Head title="Incidents" />

    <SkeletonIncidentList v-if="isLoading" />

    <div v-else class="space-y-8">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <PageHeader title="Incidents" description="History of downtime and alerts.">
            <template #actions>
                <a :href="exportUrl('csv')" class="px-3 py-2 rounded-lg text-xs font-medium bg-white/5 hover:bg-white/10 text-white transition-colors border border-white/5">
                    Export CSV
                </a>
            </template>
        </PageHeader>

        <!-- Linear Filters -->
        <GlassCard :padding="4" class="flex flex-wrap items-center gap-3">
            <div class="w-32 [&_.rk-champ-libelle]:sr-only">
                <ListeDeroulante v-model="filters.status" libelle="Status" indication="Status" :options="statusOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="w-40 [&_.rk-champ-libelle]:sr-only">
                <ListeDeroulante v-model="filters.cause" libelle="Cause" indication="Cause" :options="causeOptions" effacable v-bind="clearableLabels" />
            </div>
            <div class="w-48 [&_.rk-champ-libelle]:sr-only">
                <ListeDeroulante v-model="filters.monitor_id" libelle="Monitor" indication="Monitor" :options="monitorOptions" effacable v-bind="clearableLabels" />
            </div>

            <div class="h-4 w-px bg-white/10 mx-2 hidden md:block"></div>

            <div class="flex items-center gap-2 max-sm:w-full">
                <input v-model="filters.from" type="date" class="rk-saisie w-auto min-w-0 max-sm:flex-1" placeholder="From" />
                <span class="text-zinc-600" aria-hidden="true">-</span>
                <input v-model="filters.to" type="date" class="rk-saisie w-auto min-w-0 max-sm:flex-1" placeholder="To" />
            </div>
        </GlassCard>

        <GlassCard :padding="0" class="overflow-hidden">
            <Tableau
                v-if="incidents.data.length > 0"
                class="tableau-nu"
                :colonnes="colonnes"
                :lignes="incidents.data"
                cle-ligne="id"
                libelle="Incidents"
                :tri="tri"
                empiler-mobile
                @update:tri="onTri"
            >
                <!-- Status: text label at every breakpoint, colour is a reinforcement, not the only signal -->
                <template #cellule-status="{ ligne: incident }">
                    <Etiquette
                        :ton="etiquetteTon(incidentState(incident.resolved_at).tone)"
                        point
                    >{{ incident.resolved_at ? 'Resolved' : 'Active' }}</Etiquette>
                </template>

                <template #cellule-monitor_name="{ ligne: incident }">
                    <Link :href="route('monitors.show', incident.monitor_id)" class="block text-sm font-medium text-white hover:text-accent transition-colors truncate">
                        {{ incident.monitor_name }}
                    </Link>
                    <span class="text-xs text-zinc-600 font-mono">{{ typeLabels[incident.monitor_type] || incident.monitor_type }}</span>
                </template>

                <template #cellule-cause="{ ligne: incident }">
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-white/5 text-zinc-400 border border-white/5">
                        {{ incident.cause_label ?? incident.cause?.replace(/_/g, ' ') }}
                    </span>
                    <span v-if="incident.cause === 'functional' && incident.functional_check_name" class="block text-xs text-zinc-600 font-mono mt-0.5 truncate">
                        {{ incident.functional_check_name }}
                    </span>
                </template>

                <template #cellule-severity="{ ligne: incident }">
                    <SeverityBadge v-if="incident.severity" :severity="incident.severity" />
                    <span v-else class="text-xs text-zinc-600">-</span>
                </template>

                <template #cellule-started_at="{ ligne: incident }">
                    <span class="font-mono text-sm text-zinc-400">{{ formatDate(incident.started_at) }}</span>
                </template>

                <!-- Duration + Fix action -->
                <template #cellule-duration="{ ligne: incident }">
                    <div class="flex items-center justify-end gap-2">
                        <span
                            class="font-mono text-sm"
                            :class="incident.resolved_at ? 'text-[var(--doux)]' : 'text-[var(--danger)]'"
                            :title="incident.resolved_at ? 'Total downtime' : 'Still down — elapsed so far'"
                        >
                            {{ formatDuration(incident.started_at, incident.resolved_at) }}
                        </span>
                        <Link
                            :href="route('incidents.fix', incident.id)"
                            class="flex items-center justify-center w-7 h-7 rounded-lg bg-white/[0.04] hover:bg-accent-trait/15 border border-white/8 hover:border-accent-trait/20 text-[var(--doux)] hover:text-accent focus:outline-none focus-visible:ring-1 focus-visible:ring-accent-trait/30 flex-shrink-0"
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
            <div v-else class="py-12 text-center">
                <template v-if="isSiteScoped">
                    <p class="text-zinc-400 font-medium">No incidents for {{ siteScope?.site?.name }}</p>
                    <p class="text-zinc-600 text-sm mt-1">No incidents are linked to monitors scoped to this site.</p>
                    <Link :href="route('incidents.index') + '?site=all'" class="inline-block mt-4 text-sm text-accent hover:underline transition-colors">View all incidents</Link>
                </template>
                <template v-else>
                    <p class="text-[var(--doux)]">No incidents found matching current filters.</p>
                </template>
            </div>
        </GlassCard>

        <!-- Pagination -->
        <div v-if="incidents.last_page > 1" class="flex flex-wrap justify-center gap-2 pt-8">
             <template v-for="link in incidents.links" :key="link.label">
                <Link v-if="link.url" :href="link.url"
                    :class="['px-3 py-1.5 text-xs font-medium rounded-md transition-colors font-mono',
                        link.active ? 'bg-accent-fond text-accent border border-accent-trait/40' : 'text-[var(--doux)] hover:text-zinc-300 hover:bg-white/5']"
                    v-html="link.label" />
                <span v-else class="px-3 py-1.5 text-xs font-medium text-zinc-700 font-mono" v-html="link.label" />
            </template>
        </div>
    </div>
</template>
