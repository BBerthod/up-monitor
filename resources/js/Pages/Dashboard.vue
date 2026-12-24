<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { usePageLoading } from '@/Composables/usePageLoading'
import PageHeader from '@/Components/PageHeader.vue'
import OverviewTabs from '@/Components/Overview/OverviewTabs.vue'
import OverviewToday from '@/Components/Overview/OverviewToday.vue'
import type {
    DomainHealth,
    OverviewSeries,
    SiteHealth,
    StatusSummary,
    TriageData,
} from '@/Components/Overview/overviewTypes'

// ─── Props ────────────────────────────────────────────────────────────────────

const props = defineProps<{
    // triageFeed, not triage: the shared middleware prop `triage` (nav badges)
    // must not be clobbered by this page prop.
    triageFeed?: TriageData | null
    statusSummary?: StatusSummary | null
    generatedAt?: string | null
    domainHealth?: DomainHealth | null
    healthPortfolio?: { sites: SiteHealth[]; computed_at: string } | null
    overviewSeries?: OverviewSeries | null
    slaTarget?: number | null
    slaCurrent?: number | null
    slaPrevious?: number | null
}>()

// ─── Realtime ─────────────────────────────────────────────────────────────────

const isRefreshing = ref(false)

const triggerRefreshAnimation = () => {
    isRefreshing.value = true
    setTimeout(() => { isRefreshing.value = false }, 600)
}

useRealtimeUpdates({
    onMonitorChecked: ['statusSummary', 'domainHealth', 'healthPortfolio', 'overviewSeries', 'slaCurrent', 'slaPrevious', 'generatedAt'],
    onServerMetricReceived: ['domainHealth', 'overviewSeries'],
    onIncidentCreated: ['triageFeed', 'statusSummary', 'domainHealth', 'overviewSeries', 'generatedAt'],
    onIncidentResolved: ['triageFeed', 'statusSummary', 'domainHealth', 'overviewSeries', 'generatedAt'],
    onInsightChanged: ['triageFeed', 'domainHealth', 'generatedAt'],
    onRefresh: triggerRefreshAnimation,
})

const { isLoading } = usePageLoading()

// ─── "updated Xs ago" clock ────────────────────────────────────────────────────
// Ticks every second so the header stays honest between partial reloads —
// a stale "just now" after 10 minutes would undermine the whole cockpit.

const nowTick = ref(Date.now())
let tickTimer: ReturnType<typeof setInterval> | undefined
onMounted(() => { tickTimer = setInterval(() => { nowTick.value = Date.now() }, 1000) })
onUnmounted(() => { if (tickTimer) clearInterval(tickTimer) })

const updatedAgoLabel = computed(() => {
    if (!props.generatedAt) return null
    const s = Math.max(0, Math.floor((nowTick.value - new Date(props.generatedAt).getTime()) / 1000))
    if (s < 5) return 'just now'
    if (s < 60) return `${s}s ago`
    const m = Math.floor(s / 60)
    if (m < 60) return `${m}m ago`
    return `${Math.floor(m / 60)}h ago`
})
</script>

<template>
    <Head title="Overview" />

    <div class="space-y-6">
        <OverviewTabs current="today" />

        <PageHeader title="Overview">
            <!-- Only provided while refreshing: an empty actions slot still renders a block below 1024 px, one more gap under the tabs. -->
            <template v-if="isRefreshing" #actions>
                <span class="text-xs text-[var(--color-primary-400)] animate-pulse">Updating…</span>
            </template>
        </PageHeader>

        <OverviewToday
            :triage-feed="triageFeed"
            :status-summary="statusSummary"
            :domain-health="domainHealth"
            :health-portfolio="healthPortfolio"
            :sla-target="slaTarget"
            :sla-current="slaCurrent"
            :sla-previous="slaPrevious"
            :overview-series="overviewSeries"
            :updated-ago="updatedAgoLabel"
            :aria-busy="isLoading"
            :class="{ 'opacity-80': isRefreshing || isLoading }"
            @acknowledged="router.reload({ only: ['triageFeed', 'triage'] })"
        />
    </div>
</template>
