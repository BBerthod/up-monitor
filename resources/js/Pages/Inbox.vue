<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import {
    Carte,
    EtatVide,
    Icone,
    ListeDeroulante,
    Pagination,
    useNavigationItinerante,
} from '../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import AlertActions from '@/Components/Triage/AlertActions.vue'
import AlertDetail from '@/Components/Triage/AlertDetail.vue'
import AlertDrawer from '@/Components/Triage/AlertDrawer.vue'
import StateDot from '@/Components/StateDot.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'
import { usePageLoading } from '@/Composables/usePageLoading'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { timeAgo } from '@/lib/format'
import { DOMAIN_LABELS, domainLabel } from '@/lib/insightDomains'
import { pageUrl } from '@/lib/pageUrl'
import { paginationLabels } from '@/lib/radiank-labels'
import { TONE_TEXT, severityState } from '@/lib/state'
import { shortenUrls } from '@/lib/urlBreaks'

interface PaginatedItems {
    data: TriageItemData[]
    links: Array<{ url: string | null; label: string; active: boolean }>
    last_page: number
    current_page?: number
    total: number
}
interface InboxCounts { total: number; critical?: number; warning?: number; info?: number }
interface SeverityCounts { critical: number; warning: number; info: number }
interface SiteOption { id: number; name: string; count: number }
interface Suggestion { label: string; url: string; count?: number }

const props = defineProps<{
    items?: PaginatedItems | null
    counts?: InboxCounts | null
    severityCounts?: SeverityCounts | null
    filters?: { severity?: string; domain?: string; site?: string | number } | null
    suggestions?: Suggestion[] | null
    selected?: TriageItemData | null
    siteOptions?: SiteOption[] | null
}>()

useRealtimeUpdates({
    onInsightChanged: ['items', 'counts', 'severityCounts', 'selected', 'siteOptions'],
    onIncidentCreated: ['items', 'counts', 'severityCounts', 'selected', 'siteOptions'],
    onIncidentResolved: ['items', 'counts', 'severityCounts', 'selected', 'siteOptions'],
})

const { isLoading } = usePageLoading()

// ─── Breakpoint (1024px) ─────────────────────────────────────────────────────
const mql = typeof window !== 'undefined' && typeof window.matchMedia === 'function'
    ? window.matchMedia('(min-width: 1024px)')
    : null
const isDesktop = ref(mql?.matches ?? false)

function onMediaChange(e: MediaQueryListEvent) {
    isDesktop.value = e.matches
}

onMounted(() => {
    if (!mql) return
    isDesktop.value = mql.matches
    mql.addEventListener('change', onMediaChange)
})

onUnmounted(() => {
    mql?.removeEventListener('change', onMediaChange)
})

// ─── Counts & filters ────────────────────────────────────────────────────────
// counts.total = WARNING+CRITICAL only (nav badge rule); the inbox lists
// everything open, so totals here sum all severities.
/** One figure per severity filter: critical and warnings add up to the badge of the bell, which leaves info out. */
const openSummary = computed(() => {
    const { critical = 0, warning = 0, info = 0 } = props.severityCounts ?? {}
    return [
        critical ? `${critical} critical` : '',
        warning ? `${warning} ${warning === 1 ? 'warning' : 'warnings'}` : '',
        info ? `${info} info` : '',
    ].filter(Boolean).join(', ')
})
const openTotal = computed(() =>
    (props.severityCounts?.critical ?? 0)
    + (props.severityCounts?.warning ?? 0)
    + (props.severityCounts?.info ?? 0),
)

const itemsList = computed(() => props.items?.data ?? [])
const totalItems = computed(() => props.items?.total ?? itemsList.value.length)

const severityFilter = computed({
    get: () => props.filters?.severity ?? '',
    set: (value: string) => applyFilters({ severity: value }),
})

const siteFilter = computed({
    get: () => (props.filters?.site != null ? String(props.filters.site) : ''),
    set: (value: string) => applyFilters({ site: value }),
})

const domainFilter = computed({
    get: () => props.filters?.domain ?? '',
    set: (value: string) => applyFilters({ domain: value }),
})

const inboxPageUrl = (pageNumber: number) => pageUrl(props.items?.links, pageNumber, '/inbox')

const hasActiveFilters = computed(() =>
    Boolean(severityFilter.value || siteFilter.value || domainFilter.value),
)

const severityOptions = computed(() => [
    { valeur: '', libelle: 'All' },
    { valeur: 'critical', libelle: `Critical (${props.severityCounts?.critical ?? 0})` },
    { valeur: 'warning', libelle: `Warning (${props.severityCounts?.warning ?? 0})` },
    { valeur: 'info', libelle: `Info (${props.severityCounts?.info ?? 0})` },
])

const siteSelectOptions = computed(() => [
    { valeur: '', libelle: 'All' },
    ...(props.siteOptions ?? []).map(s => ({
        valeur: String(s.id),
        libelle: `${s.name} (${s.count})`,
    })),
])

const sourceOptions = [
    { valeur: '', libelle: 'All' },
    ...Object.entries(DOMAIN_LABELS).map(([valeur, libelle]) => ({ valeur, libelle })),
]

function buildFilterParams(overrides: Partial<{ severity: string; site: string; domain: string }> = {}) {
    const next = {
        severity: overrides.severity ?? severityFilter.value,
        site: overrides.site ?? siteFilter.value,
        domain: overrides.domain ?? domainFilter.value,
    }
    const params: Record<string, string | number> = {}
    if (next.severity) params.severity = next.severity
    if (next.site) params.site = next.site
    if (next.domain) params.domain = next.domain
    return params
}

function applyFilters(overrides: Partial<{ severity: string; site: string; domain: string }>) {
    localSelectedId.value = null
    router.get('/inbox', buildFilterParams(overrides), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    })
}

// ─── Selection & roving focus ────────────────────────────────────────────────
const listRef = ref<HTMLElement | null>(null)
const { rafraichir } = useNavigationItinerante(listRef, {
    selecteur: '[role="option"]',
    orientation: 'verticale',
})

const page = usePage()

function urlHasAlertParam(): boolean {
    const fromPage = page.url.includes('?') ? page.url.slice(page.url.indexOf('?') + 1) : ''
    const fromWindow = typeof window !== 'undefined' ? window.location.search.slice(1) : ''
    return new URLSearchParams(fromPage).has('alert') || new URLSearchParams(fromWindow).has('alert')
}

const localSelectedId = ref<number | null>(props.selected?.id ?? null)

watch(() => props.selected, (next, prev) => {
    localSelectedId.value = next?.id ?? null
    if (prev != null && next == null && urlHasAlertParam()) {
        clearSelection()
    }
})

// Explicit selection: server `selected` prop, falling back to the list item with the locally selected id.
const explicitSelectedItem = computed<TriageItemData | null>(() => {
    if (localSelectedId.value === null) return null
    if (props.selected && props.selected.id === localSelectedId.value) return props.selected
    return itemsList.value.find(i => i.id === localSelectedId.value) ?? null
})

// On large screens with no explicit selection, preview the first list item (visual only, URL untouched).
const detailItem = computed<TriageItemData | null>(() => {
    if (explicitSelectedItem.value) return explicitSelectedItem.value
    if (isDesktop.value && itemsList.value.length > 0) return itemsList.value[0]
    return null
})

const activeRowId = computed<number | null>(() => {
    if (explicitSelectedItem.value) return explicitSelectedItem.value.id
    if (isDesktop.value && itemsList.value.length > 0) return itemsList.value[0].id
    return null
})

watch(activeRowId, () => {
    rafraichir()
})

function isRowSelected(item: TriageItemData): boolean {
    return activeRowId.value === item.id
}

function currentPageParam(): Record<string, number> {
    const page = props.items?.current_page ?? 1
    return page > 1 ? { page } : {}
}

function selectAlert(item: TriageItemData) {
    localSelectedId.value = item.id
    router.get('/inbox', {
        ...buildFilterParams(),
        ...currentPageParam(),
        alert: item.id,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['selected'],
    })
}

function clearSelection() {
    localSelectedId.value = null
    router.get('/inbox', {
        ...buildFilterParams(),
        ...currentPageParam(),
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['selected'],
    })
}

// On small screens, any explicit selection opens the drawer; closing it removes `alert` from the URL.
const drawerOpen = computed({
    get: () => !isDesktop.value && explicitSelectedItem.value !== null,
    set: (open: boolean) => {
        if (!open) clearSelection()
    },
})

function onAcknowledged() {
    clearSelection()
}

// The dot stays with the part it follows, so a line that wraps never starts with it.
function metaLine(item: TriageItemData): string {
    const entity = item.site?.name ?? item.server?.name ?? null
    return [entity, timeAgo(item.detected_at).replace(' ', '\u00a0'), domainLabel(item.domain)].filter(Boolean).join('\u00a0· ')
}
</script>

<template>
    <Head title="Inbox" />

    <div class="space-y-4">
        <PageHeader
            title="Inbox"
            :description="openSummary || 'Nothing waiting for you'"
        />

        <!-- ─── Filter bar ─────────────────────────────────────────────────── -->
        <div v-if="openTotal > 0 || hasActiveFilters" class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 flex-1 basis-[calc(50%-4px)] sm:basis-0 lg:max-w-xs lg:flex-none lg:basis-auto">
                <ListeDeroulante
                    v-model="severityFilter"
                    libelle="Severity"
                    libelle-integre
                    :options="severityOptions"
                />
            </div>
            <div class="min-w-0 flex-1 basis-[calc(50%-4px)] sm:basis-0 lg:max-w-xs lg:flex-none lg:basis-auto">
                <ListeDeroulante
                    v-model="domainFilter"
                    libelle="Source"
                    libelle-integre
                    :options="sourceOptions"
                />
            </div>
            <div class="w-full min-w-0 sm:w-auto sm:flex-[1.5] lg:max-w-xs lg:flex-none">
                <ListeDeroulante
                    v-model="siteFilter"
                    libelle="Site"
                    libelle-integre
                    :options="siteSelectOptions"
                />
            </div>
            <span v-if="hasActiveFilters" class="ml-1 text-sm tabular-nums text-[var(--doux)]">
                {{ totalItems }} {{ totalItems === 1 ? 'match' : 'matches' }}
            </span>
        </div>

        <!-- ─── Main content ───────────────────────────────────────────────── -->
        <div v-if="!isLoading">
            <div
                v-if="itemsList.length > 0"
                class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] gap-3 items-start"
            >
                <Carte class="p-2">
                    <div
                        ref="listRef"
                        role="listbox"
                        aria-label="Alerts"
                        class="grid gap-0.5"
                    >
                        <button
                            v-for="item in itemsList"
                            :key="item.id"
                            type="button"
                            role="option"
                            :aria-selected="isRowSelected(item) ? 'true' : 'false'"
                            :class="[
                                'grid grid-cols-[auto_minmax(0,1fr)] items-start gap-x-3 gap-y-1 w-full p-3 rounded-[12px] border text-left transition-colors cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-[var(--focus)]',
                                isRowSelected(item)
                                    ? 'bg-[var(--surface-2)] border-[var(--bord)]'
                                    : 'bg-transparent border-transparent hover:bg-[var(--surface-2)]',
                            ]"
                            @click="selectAlert(item)"
                        >
                            <StateDot :tone="severityState(item.severity).tone" :label="severityState(item.severity).label" decorative class="mt-1.5" />
                            <span class="block min-w-0">
                                <span class="block text-sm font-medium text-[var(--texte)] leading-snug [overflow-wrap:anywhere]">
                                    {{ shortenUrls(item.display_title ?? item.title) }}
                                </span>
                                <span class="mt-1 block text-[13px] leading-snug text-[var(--doux)] [overflow-wrap:anywhere]">
                                    <span class="font-medium" :class="TONE_TEXT[severityState(item.severity).tone]">{{ severityState(item.severity).label }}</span>&nbsp;· {{ metaLine(item) }}
                                </span>
                            </span>
                        </button>
                    </div>
                </Carte>

                <Carte
                    v-if="isDesktop"
                    titre="Alert detail"
                    class="lg:sticky lg:top-4"
                >
                    <div v-if="detailItem" class="grid gap-4">
                        <AlertDetail :item="detailItem" show-title />
                        <AlertActions :item="detailItem" @acknowledged="onAcknowledged" />
                    </div>
                    <p v-else class="py-6 px-3 text-center text-sm text-[var(--doux)]">
                        Select an alert.
                    </p>
                </Carte>
            </div>

            <!-- Empty state -->
            <Carte v-else>
                <EtatVide
                    v-if="hasActiveFilters"
                    titre="No matching alerts"
                    texte="No alerts match the current filters."
                />
                <div v-else class="space-y-6">
                    <EtatVide
                        titre="All clear"
                        texte="No open items. Everything is running smoothly."
                    >
                        <template #icone>
                            <Icone nom="succes" />
                        </template>
                    </EtatVide>

                    <div v-if="suggestions?.length" class="w-full max-w-sm mx-auto space-y-2 pb-2">
                        <p class="text-xs font-medium text-[var(--doux)]">Next steps</p>
                        <Link
                            v-for="s in suggestions"
                            :key="s.url"
                            :href="s.url"
                            class="flex items-center justify-between px-4 py-2.5 rounded-[12px] bg-[var(--surface-2)] border border-[var(--bord)] hover:border-[var(--bord-champ)] transition-colors"
                        >
                            <span class="text-sm text-[var(--texte)]">{{ s.label }}</span>
                            <span class="flex items-center gap-1.5">
                                <span v-if="s.count != null" class="text-xs font-mono text-[var(--doux)]">{{ s.count }}</span>
                                <Icone nom="chevron-droite" taille="xs" class="text-[var(--faible)]" />
                            </span>
                        </Link>
                    </div>
                </div>
            </Carte>
        </div>

        <!-- Skeleton while navigating -->
        <div v-else class="space-y-2">
            <div v-for="i in 5" :key="i" class="h-16 carte animate-pulse" />
        </div>

        <AlertDrawer v-model:ouvert="drawerOpen" :item="explicitSelectedItem" />

        <div v-if="(items?.last_page ?? 0) > 1" class="flex justify-center pt-4">
            <Pagination
                :page="items?.current_page ?? 1"
                :nombre-pages="items?.last_page ?? 1"
                :lien="inboxPageUrl"
                libelle="Inbox pages"
                v-bind="paginationLabels"
            />
        </div>
    </div>
</template>
