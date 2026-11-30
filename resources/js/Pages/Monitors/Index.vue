<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { Bouton, CaseACocher, Etiquette, Icone, Modale, Pagination } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import SkeletonMonitorList from '@/Components/SkeletonMonitorList.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import { computed, reactive, ref, watch } from 'vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { usePageLoading } from '@/Composables/usePageLoading'
import { useSimplePersistentFilter } from '@/Composables/usePersistentFilters'
import type { SiteScope } from '@/Types/page'

useRealtimeUpdates({
    onMonitorChecked: ['monitors'],
})
import SegmentedControl from '@/Components/SegmentedControl.vue'
import StateDot from '@/Components/StateDot.vue'
import { TONE_TEXT, monitorState, etiquetteTon, uptimeTone } from '@/lib/state'
import { urlSegments } from '@/lib/urlBreaks'
import { closeLabel, paginationLabels } from '@/lib/radiank-labels'

interface LatestCheck {
    status: 'up' | 'down'
    response_time_ms: number
    checked_at: string
}

interface Monitor {
    id: number
    name: string
    url: string
    is_active: boolean
    latest_check: LatestCheck | null
    uptime_24h: number | null
    active_incidents_count: number
}

const props = defineProps<{
    monitors: Monitor[]
    filters: { status: string | null }
}>()

// A paused monitor is paused whatever its last check says; one never checked is pending.
const rowState = (monitor: Monitor) =>
    monitorState(!monitor.is_active ? 'paused' : (monitor.latest_check?.status ?? 'pending'))

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isSiteScoped = computed(() => siteScope.value?.mode === 'site')

const { isLoading } = usePageLoading()

const stats = computed(() => {
    const total = props.monitors.length
    const up = props.monitors.filter(m => m.is_active && m.latest_check?.status === 'up').length
    const down = props.monitors.filter(m => m.is_active && m.latest_check?.status === 'down').length
    const withResponse = props.monitors.filter(m => m.latest_check?.response_time_ms)
    const avgMs = withResponse.length > 0
        ? Math.round(withResponse.reduce((sum, m) => sum + (m.latest_check?.response_time_ms || 0), 0) / withResponse.length)
        : 0
    return { total, up, down, avgMs }
})

const relativeTime = (dateStr: string | null): string => {
    if (!dateStr) return '-'
    const diffMs = Date.now() - new Date(dateStr).getTime()
    const mins = Math.floor(diffMs / 60000)
    if (mins < 1) return 'now'
    if (mins < 60) return `${mins}m`
    const hours = Math.floor(mins / 60)
    if (hours < 24) return `${hours}h`
    return `${Math.floor(hours / 24)}d`
}

const filterOptions = [
    { key: 'all', label: 'All' },
    { key: 'up', label: 'Up' },
    { key: 'down', label: 'Down' },
    { key: 'paused', label: 'Paused' }
]

const { value: activeFilter } = useSimplePersistentFilter(
    'monitors_status',
    props.filters.status || 'all',
    'monitors.index'
)

const filterLabels = filterOptions.map(o => o.label)

const filterModel = computed({
    get: () => filterOptions.find(o => o.key === activeFilter.value)?.label ?? filterLabels[0],
    set: (label: string) => {
        const option = filterOptions.find(o => o.label === label)
        if (option) activeFilter.value = option.key
    },
})

const searchQuery = ref('')
const debouncedQuery = ref('')

let debounceTimer: ReturnType<typeof setTimeout> | null = null

watch(searchQuery, (val) => {
    if (debounceTimer) clearTimeout(debounceTimer)
    debounceTimer = setTimeout(() => {
        debouncedQuery.value = val.trim().toLowerCase()
    }, 250)
})

const filteredMonitors = computed(() => {
    const q = debouncedQuery.value
    if (!q) return props.monitors
    return props.monitors.filter(m =>
        m.name.toLowerCase().includes(q) || m.url.toLowerCase().includes(q)
    )
})

const PAGE_SIZE = 20
const listPage = ref(1)
const pageCount = computed(() => Math.ceil(filteredMonitors.value.length / PAGE_SIZE))
const visibleMonitors = computed(() => {
    const current = Math.min(listPage.value, Math.max(pageCount.value, 1))
    return filteredMonitors.value.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE)
})

// Bulk selection — reactive Set: Vue 3 tracks add/delete/clear natively
const selectedIds = reactive(new Set<number>())
const showDeleteConfirm = ref(false)

const allVisibleSelected = computed(() => {
    if (filteredMonitors.value.length === 0) return false
    return filteredMonitors.value.every(m => selectedIds.has(m.id))
})

const someSelected = computed(() => selectedIds.size > 0)

const toggleSelectAll = () => {
    if (allVisibleSelected.value) {
        filteredMonitors.value.forEach(m => selectedIds.delete(m.id))
    } else {
        filteredMonitors.value.forEach(m => selectedIds.add(m.id))
    }
}

const toggleSelect = (id: number) => {
    if (selectedIds.has(id)) {
        selectedIds.delete(id)
    } else {
        selectedIds.add(id)
    }
}

const clearSelection = () => {
    selectedIds.clear()
}

const executeBulkAction = (action: 'pause' | 'resume' | 'delete') => {
    if (action === 'delete') {
        showDeleteConfirm.value = true
        return
    }
    router.post(route('monitors.bulk-action'), {
        action,
        ids: Array.from(selectedIds),
    }, {
        onSuccess: clearSelection,
    })
}

const confirmBulkDelete = () => {
    showDeleteConfirm.value = false
    router.post(route('monitors.bulk-action'), {
        action: 'delete',
        ids: Array.from(selectedIds),
    }, {
        onSuccess: clearSelection,
    })
}
</script>

<template>
    <Head title="Monitors" />

    <div class="space-y-8">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <!-- Header -->
        <PageHeader title="Monitors" description="Manage your uptime checks and settings.">
            <template #actions>
                <Bouton :href="route('monitors.create')" variante="primaire">
                    <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                    New Monitor
                </Bouton>
            </template>
        </PageHeader>

        <!-- Filters & Stats Row -->
        <div class="flex flex-col gap-4">
            <div class="flex flex-col sm:flex-row gap-3">
                <!-- Search -->
                <div class="relative flex-1 max-w-sm">
                    <Icone nom="recherche" taille="sm" class="absolute left-3 top-1/2 -translate-y-1/2 text-[var(--doux)] pointer-events-none" />
                    <input
                        v-model="searchQuery"
                        type="search"
                        placeholder="Search monitors..."
                        class="form-input form-input-icone text-sm"
                        aria-label="Search monitors by name or URL"
                    />
                </div>
                <!-- Status filter -->
                <div class="flex items-center gap-2">
                    <SegmentedControl v-model="filterModel" :options="filterLabels" />
                </div>
            </div>
            <div class="carte flex flex-wrap items-center gap-x-6 gap-y-2 px-4 py-2.5 text-sm">
                <div class="flex items-center gap-2">
                    <StateDot tone="ok" label="Up" decorative />
                    <span class="text-[var(--texte)] font-medium">{{ stats.up }}</span>
                    <span class="text-[var(--doux)]">Up</span>
                </div>
                <div class="flex items-center gap-2">
                    <StateDot tone="danger" label="Down" decorative />
                    <span class="text-[var(--texte)] font-medium">{{ stats.down }}</span>
                    <span class="text-[var(--doux)]">Down</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-[var(--texte)] font-medium">{{ stats.avgMs }}ms</span>
                    <span class="text-[var(--doux)]">Avg</span>
                </div>
                <div v-if="debouncedQuery" class="flex items-center gap-2 text-xs text-[var(--doux)]">
                    <span>{{ filteredMonitors.length }} result{{ filteredMonitors.length !== 1 ? 's' : '' }}</span>
                </div>
            </div>
        </div>

        <!-- Linear List -->
        <SkeletonMonitorList v-if="isLoading" />
        <div v-else class="glass overflow-clip rounded-carte">
            <template v-if="filteredMonitors.length > 0">
                <div class="flex flex-col">
                    <!-- Select-all header row -->
                    <div class="flex items-center gap-3 py-1 px-4 sm:px-2 mb-1 border-b border-white/5 max-sm:[&_.rk-choix]:min-h-11">
                        <CaseACocher
                            :model-value="allVisibleSelected"
                            :indetermine="someSelected && !allVisibleSelected"
                            libelle="Select all"
                            @update:model-value="toggleSelectAll"
                        />
                    </div>

                    <div v-for="(monitor, index) in visibleMonitors" :key="index"
                        class="group flex items-center py-4 border-b border-white/5 hover:bg-white/[0.02] transition-colors px-4 sm:px-2 gap-3"
                        :class="selectedIds.has(monitor.id) ? 'bg-accent-trait/[0.06]' : ''">

                        <div class="flex items-center gap-3 flex-1 min-w-0">
                            <!-- Checkbox -->
                            <!-- The label stays for screen readers only; below 640px the box sits in a 44px target. -->
                            <div
                                class="shrink-0 [&_.rk-choix>span]:sr-only max-sm:-ml-3 max-sm:-mr-2 max-sm:w-11 max-sm:[&_.rk-choix]:min-h-11 max-sm:[&_.rk-choix]:justify-center"
                                @click.stop
                            >
                                <CaseACocher
                                    :model-value="selectedIds.has(monitor.id)"
                                    :libelle="`Select ${monitor.name}`"
                                    @update:model-value="toggleSelect(monitor.id)"
                                />
                            </div>

                            <!-- Clickable row content -->
                            <div
                                class="flex items-center justify-between flex-1 min-w-0 cursor-pointer"
                                tabindex="0"
                                role="button"
                                @click="router.visit(route('monitors.show', monitor.id))"
                                @keydown.enter="router.visit(route('monitors.show', monitor.id))"
                                @keydown.space.prevent="router.visit(route('monitors.show', monitor.id))"
                                :aria-label="`View ${monitor.name} monitor details`"
                            >
                                <div class="flex items-center gap-4 min-w-0">
                                    <!-- Status Dot -->
                                    <div class="flex items-center justify-center w-4 h-4 shrink-0">
                                        <StateDot
                                            :tone="rowState(monitor).tone"
                                            :label="`Status: ${rowState(monitor).label}`"
                                            :pulse="rowState(monitor).tone === 'danger'"
                                        />
                                    </div>

                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <span class="max-w-full text-white font-medium tracking-tight truncate">{{ monitor.name }}</span>
                                            <Etiquette
                                                v-if="rowState(monitor).tone !== 'ok'"
                                                :ton="etiquetteTon(rowState(monitor).tone)"
                                                class="shrink-0"
                                            >{{ rowState(monitor).label }}</Etiquette>
                                        </div>
                                        <p :title="monitor.url" class="text-xs text-[var(--doux)] font-mono max-sm:[overflow-wrap:break-word] sm:truncate hover:text-accent transition-colors"><template v-for="(segment, i) in urlSegments(monitor.url)" :key="i"><wbr v-if="i > 0">{{ segment }}</template></p>
                                    </div>
                                </div>

                                <!-- Metrics Column -->
                                <div class="flex items-center gap-3 sm:gap-8 md:gap-12 shrink-0 ml-2 sm:ml-4">
                                    <div class="hidden md:block text-right w-20">
                                        <span class="block text-sm font-medium" :class="TONE_TEXT[uptimeTone(monitor.uptime_24h)]">{{ monitor.uptime_24h ?? '-' }}%</span>
                                        <span class="text-xs text-zinc-600 uppercase tracking-wider">Uptime</span>
                                    </div>

                                    <div class="hidden sm:block text-right w-16">
                                        <span class="block text-sm font-mono text-zinc-300">{{ monitor.latest_check?.response_time_ms ?? '-' }}ms</span>
                                        <span class="text-xs text-zinc-600 uppercase tracking-wide whitespace-nowrap">Latency</span>
                                    </div>

                                    <div class="text-right sm:w-16">
                                        <span class="block text-xs text-zinc-400">{{ relativeTime(monitor.latest_check?.checked_at) }}</span>
                                        <span class="text-xs text-zinc-600 uppercase tracking-wide whitespace-nowrap">Checked</span>
                                    </div>

                                    <div class="text-zinc-600 group-hover:text-accent transition-colors">
                                        <Icone nom="chevron-droite" taille="xs" />
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </template>
            <template v-else>
                <div class="flex flex-col items-center justify-center py-20 text-center carte">
                    <template v-if="debouncedQuery">
                        <div class="p-4 mb-4 rounded-carte bg-zinc-500/10">
                            <Icone nom="recherche" taille="lg" class="text-[var(--doux)]" />
                        </div>
                        <h3 class="text-lg font-medium text-white">No monitors found</h3>
                        <p class="text-[var(--doux)] mt-1 max-w-sm">No monitors match "<span class="text-zinc-300">{{ debouncedQuery }}</span>". Try a different search term.</p>
                        <Bouton variante="discret" class="mt-4" @click="searchQuery = ''">Clear search</Bouton>
                    </template>
                    <template v-else-if="isSiteScoped">
                        <div class="p-4 mb-4 rounded-carte bg-accent-fond">
                            <Icone nom="globe" taille="lg" class="text-accent" />
                        </div>
                        <h3 class="text-lg font-medium text-white">No monitors linked to {{ siteScope?.site?.name }}</h3>
                        <p class="text-[var(--doux)] mt-1 max-w-sm mb-6">Link existing monitors to this site, or create a new one.</p>
                        <div class="flex items-center gap-3">
                            <Bouton :href="route('monitors.index') + '?site=all'">View all monitors</Bouton>
                            <Bouton :href="route('monitors.create')" variante="primaire">
                                <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                                New Monitor
                            </Bouton>
                        </div>
                    </template>
                    <template v-else>
                        <div class="p-4 mb-4 rounded-carte bg-white/5">
                            <Icone nom="serveur" taille="lg" class="text-zinc-400" />
                        </div>
                        <h3 class="text-lg font-medium text-white">No monitors found</h3>
                        <p class="text-[var(--doux)] mt-1 max-w-sm mb-6">Get started by creating your first uptime monitor.</p>
                        <Bouton :href="route('monitors.create')" variante="primaire">
                            <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                            Add Monitor
                        </Bouton>
                    </template>
                </div>
            </template>
            <!-- Same padding as the theme's table footer (`.rk-tableau-pied`). -->
            <div v-if="pageCount > 1" class="px-[var(--espace-4)] py-[var(--espace-3)]">
                <Pagination v-model:page="listPage" :nombre-pages="pageCount" libelle="Monitors pages" v-bind="paginationLabels" />
            </div>
        </div>
    </div>

    <!-- Floating Bulk Action Bar -->
    <Teleport to="body">
        <Transition
            enter-active-class="transition-[opacity,transform] duration-200 ease-out motion-reduce:transition-none"
            enter-from-class="opacity-0 translate-y-4"
            enter-to-class="opacity-100 translate-y-0"
            leave-active-class="transition-[opacity,transform] duration-150 ease-in motion-reduce:transition-none"
            leave-from-class="opacity-100 translate-y-0"
            leave-to-class="opacity-0 translate-y-4"
        >
            <div
                v-if="someSelected"
                class="verre-flottant fixed bottom-6 left-1/2 -translate-x-1/2 z-50 flex items-center gap-3 px-4 py-3 rounded-carte border border-bord-verre max-lg:bottom-[calc(var(--hauteur-onglets)+env(safe-area-inset-bottom)+1rem)] max-sm:inset-x-4 max-sm:left-4 max-sm:translate-x-0 max-sm:flex-wrap"
                role="toolbar"
                :aria-label="`${selectedIds.size} monitor${selectedIds.size === 1 ? '' : 's'} selected`"
            >
                <span class="text-sm font-medium text-zinc-300 whitespace-nowrap pr-1 border-r border-white/10 mr-1 max-sm:w-full max-sm:border-r-0 max-sm:mr-0 max-sm:pr-0">
                    {{ selectedIds.size }} selected
                </span>
                <Bouton
                    taille="petit"
                    class="shrink-0 whitespace-nowrap max-lg:min-h-11"
                    aria-label="Pause selected monitors"
                    @click="executeBulkAction('pause')"
                >
                    <template #icone-avant>
                        <Icone nom="pause" taille="sm" />
                    </template>
                    Pause
                </Bouton>
                <Bouton
                    taille="petit"
                    class="shrink-0 whitespace-nowrap max-lg:min-h-11"
                    aria-label="Resume selected monitors"
                    @click="executeBulkAction('resume')"
                >
                    <template #icone-avant>
                        <Icone nom="lecture" taille="sm" />
                    </template>
                    Resume
                </Bouton>
                <Bouton
                    variante="danger"
                    taille="petit"
                    class="shrink-0 whitespace-nowrap max-lg:min-h-11"
                    aria-label="Delete selected monitors"
                    @click="executeBulkAction('delete')"
                >
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Delete
                </Bouton>
                <Bouton
                    variante="discret"
                    taille="petit"
                    class="shrink-0 whitespace-nowrap max-lg:min-h-11"
                    aria-label="Cancel selection"
                    @click="clearSelection"
                >
                    Cancel
                </Bouton>
            </div>
        </Transition>
    </Teleport>

    <!-- Bulk Delete Confirmation -->
    <Modale v-model:ouvert="showDeleteConfirm" titre="Delete Monitors" taille="petite" :libelle-fermer="closeLabel">
        <p class="text-sm text-zinc-300 leading-relaxed">
            Are you sure you want to delete <span class="text-white font-medium">{{ selectedIds.size }} monitor{{ selectedIds.size !== 1 ? 's' : '' }}</span>?
            This action cannot be undone.
        </p>
        <template #pied>
            <Bouton @click="showDeleteConfirm = false">
                Cancel
            </Bouton>
            <Bouton variante="danger" @click="confirmBulkDelete">
                Delete {{ selectedIds.size }} monitor{{ selectedIds.size !== 1 ? 's' : '' }}
            </Bouton>
        </template>
    </Modale>
</template>
