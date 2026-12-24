<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { PaletteCommandes, useRaccourciPalette, type CommandePalette } from '../../theme/src/vue'
import { activeState, incidentState, monitorState } from '@/lib/state'

interface Monitor {
    id: number
    name: string
    url: string
    is_active: boolean
    status: 'up' | 'down' | null
}

interface Incident {
    id: number
    monitor_id: number
    monitor_name: string
    cause: string
    started_at: string
    resolved_at: string | null
}

interface NotificationChannel {
    id: number
    name: string
    type: string
    is_active: boolean
}

interface StatusPage {
    id: number
    name: string
    slug: string
    is_active: boolean
}

interface Site {
    id: number
    name: string
    domain: string
}

interface Server {
    id: number
    name: string
    is_active: boolean
}

interface SearchResult {
    monitors?: Monitor[]
    incidents?: Incident[]
    notification_channels?: NotificationChannel[]
    status_pages?: StatusPage[]
    sites?: Site[]
    servers?: Server[]
}

const MIN_LENGTH = 2
const RECENT_KEY = 'recentSearches'
const RECENT_MAX = 5

const { ouvert, ouvrir } = useRaccourciPalette()
const query = ref('')
const recentSearches = ref<string[]>([])

const loadRecentSearches = () => {
    try {
        const stored = localStorage.getItem(RECENT_KEY)
        const parsed: unknown = stored ? JSON.parse(stored) : []
        recentSearches.value = Array.isArray(parsed) ? parsed.filter((s): s is string => typeof s === 'string') : []
    } catch {
        recentSearches.value = []
    }
}

const saveRecentSearch = (q: string) => {
    if (q.length < MIN_LENGTH) return
    const searches = [q, ...recentSearches.value.filter(s => s !== q)].slice(0, RECENT_MAX)
    recentSearches.value = searches
    try {
        localStorage.setItem(RECENT_KEY, JSON.stringify(searches))
    } catch {
        // Storage unavailable or full: recent searches are a convenience only.
    }
}

// Under two characters the palette lists the recent searches; from two on the server results take over.
const commands = computed<CommandePalette[]>(() => {
    if (query.value.trim().length >= MIN_LENGTH) return []
    return recentSearches.value.map(q => ({
        id: `recent-${q}`,
        libelle: q,
        groupe: 'Recent searches',
        icone: 'horloge',
        garderOuvert: true,
        surExecution: () => { query.value = q },
    }))
})

const visitAfterSaving = (visit: () => void) => () => {
    saveRecentSearch(query.value.trim())
    visit()
}

// The palette has no slot for a state dot: the state leads the secondary line as text.
const describe = (...parts: (string | null)[]) => parts.filter(Boolean).join(' · ')
const inactiveLabel = (isActive: boolean) => (isActive ? null : activeState(isActive).label)

const toCommands =(data: SearchResult): CommandePalette[] => [
    ...(data.monitors ?? []).map((m): CommandePalette => ({
        id: `monitor-${m.id}`,
        libelle: m.name,
        groupe: 'Monitors',
        description: describe(monitorState(m.status).label, m.url),
        icone: 'activite',
        surExecution: visitAfterSaving(() => router.visit(route('monitors.show', m.id))),
    })),
    ...(data.incidents ?? []).map((i): CommandePalette => ({
        id: `incident-${i.id}`,
        libelle: i.monitor_name,
        groupe: 'Incidents',
        description: describe(incidentState(i.resolved_at).label, i.cause),
        icone: 'alerte',
        surExecution: visitAfterSaving(() => router.visit(route('monitors.show', i.monitor_id))),
    })),
    ...(data.notification_channels ?? []).map((c): CommandePalette => ({
        id: `channel-${c.id}`,
        libelle: c.name,
        groupe: 'Notification Channels',
        description: describe(inactiveLabel(c.is_active), c.type),
        icone: 'cloche',
        surExecution: visitAfterSaving(() => router.visit(route('channels.edit', c.id))),
    })),
    ...(data.status_pages ?? []).map((s): CommandePalette => ({
        id: `status-page-${s.id}`,
        libelle: s.name,
        groupe: 'Status Pages',
        description: describe(inactiveLabel(s.is_active), `/${s.slug}`),
        icone: 'tableau-de-bord',
        surExecution: visitAfterSaving(() => router.visit(route('status-pages.edit', s.id))),
    })),
    ...(data.sites ?? []).map((s): CommandePalette => ({
        id: `site-${s.id}`,
        libelle: s.name,
        groupe: 'Sites',
        description: s.domain,
        icone: 'globe',
        surExecution: visitAfterSaving(() => router.visit(route('sites.show', s.id))),
    })),
    ...(data.servers ?? []).map((s): CommandePalette => ({
        id: `server-${s.id}`,
        libelle: s.name,
        groupe: 'Servers',
        description: inactiveLabel(s.is_active) ?? undefined,
        icone: 'serveur',
        surExecution: visitAfterSaving(() => router.visit(route('servers.show', s.id))),
    })),
]

const search = async (text: string, signal: AbortSignal): Promise<CommandePalette[]> => {
    const response = await fetch(`/search?q=${encodeURIComponent(text)}`, {
        headers: { 'Accept': 'application/json' },
        credentials: 'include',
        signal,
    })
    if (!response.ok) throw new Error(`Search failed with HTTP ${response.status}`)
    return toCommands(await response.json() as SearchResult)
}

const announce = (count: number) => (count === 1 ? '1 result' : `${count} results`)

watch(ouvert, (isOpen) => {
    if (isOpen) loadRecentSearches()
})

// Sent by the layout, which loads this component on first use, then asks it to open.
onMounted(() => {
    document.addEventListener('open-global-search', ouvrir)
    loadRecentSearches()
})
onUnmounted(() => document.removeEventListener('open-global-search', ouvrir))
</script>

<template>
    <PaletteCommandes
        v-model:ouvert="ouvert"
        v-model:recherche="query"
        :commandes="commands"
        :rechercher="search"
        :delai-recherche="200"
        :longueur-min="MIN_LENGTH"
        libelle="Search"
        indication="Search monitors, incidents, channels..."
        vide="No results"
        libelle-chargement="Searching…"
        libelle-erreur="Search failed. Try again."
        :libelle-annonce="announce"
    />
</template>
