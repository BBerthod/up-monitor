<script setup lang="ts">
import { usePageTitle } from '@/Composables/usePageMeta'
import { Head, Link, useForm, router } from '@inertiajs/vue3'
import { ref, computed } from 'vue'
import BackLink from '@/Components/BackLink.vue'
import GlassCard from '@/Components/GlassCard.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import WarmingHitRatioChart from '@/Components/WarmingHitRatioChart.vue'
import { Bouton, type ColonneTableau, Etiquette, Icone, Tableau } from '../../../theme/src/vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { formatDateTime, timeAgo } from '@/lib/format'
import { emptyTableLabel } from '@/lib/radiank-labels'
import { TONE_TEXT, hitRatioState, warmRunState, etiquetteTon } from '@/lib/state'

interface Stats24h {
    runs_completed: number
    runs_total: number
    total_urls: number
    hit_ratio: number | null
    avg_response_ms: number
    total_errors: number
}

interface LastSuccessfulRun {
    started_at: string
    urls_total: number
    hit_ratio: number
    urls_bypass: number
    cdn_not_caching: boolean
}

interface RecentRun {
    id: number
    urls_total: number
    urls_hit: number
    urls_miss: number
    urls_error: number
    hit_ratio: number
    avg_response_ms: number
    status: string
    error_message: string | null
    duration_seconds: number | null
    started_at: string
    completed_at: string | null
}

interface ChartDataPoint {
    date: string
    hit_ratio: number
    avg_ms: number
}

const props = defineProps<{
    warmSite: {
        id: number
        name: string
        domain: string
        mode: string
        mode_label: string
        frequency_minutes: number
        is_active: boolean
        last_warmed_at: string | null
        sitemap_url: string | null
        urls: string[] | null
        max_urls: number
        timeout_seconds: number
        monitor: { id: number; name: string; url: string } | null
    }
    stats24h: Stats24h
    lastSuccessfulRun: LastSuccessfulRun | null
    recentRuns: RecentRun[]
    chartData: ChartDataPoint[]
}>()

useRealtimeUpdates({
    onWarmRunProgress: ['recentRuns', 'chartData', 'warmSite'],
})

const showDeleteDialog = ref(false)
const deleteForm = useForm({})

const warmNow = () => router.post(route('warming.warm-now', props.warmSite.id))

const confirmDelete = () => {
    deleteForm.delete(route('warming.destroy', props.warmSite.id))
}

const frequencyLabel = (mins: number): string => {
    if (mins < 60) return `Every ${mins} min`
    if (mins === 60) return 'Every hour'
    if (mins < 1440) return `Every ${mins / 60} hours`
    return 'Every 24 hours'
}

const formatDuration = (seconds: number | null): string => {
    if (seconds === null) return '-'
    if (seconds < 60) return `${seconds}s`
    return `${Math.floor(seconds / 60)}m ${seconds % 60}s`
}

// Hit ratio arrives here as a percentage; the thresholds live in lib/state.ts.
const hitRatioText = (pct: number): string => TONE_TEXT[hitRatioState(pct / 100).tone]

const colonnesRuns: ColonneTableau[] = [
    { cle: 'started_at', libelle: 'Started', largeur: '140px' },
    { cle: 'duration_seconds', libelle: 'Duration', largeur: '90px' },
    { cle: 'urls_total', libelle: 'Total', largeur: '70px' },
    { cle: 'hit_ratio', libelle: 'Hit %', largeur: '80px' },
    { cle: 'urls_miss', libelle: 'Miss', largeur: '70px' },
    { cle: 'urls_error', libelle: 'Errors', largeur: '70px' },
    { cle: 'status', libelle: 'Status', largeur: '100px' },
]

const filteredRuns = computed(() => {
    const withUrls = props.recentRuns.filter(r => r.urls_total > 0)
    const failedEmpty = props.recentRuns.filter(r => r.urls_total === 0).slice(0, 3)
    return [...withUrls, ...failedEmpty]
        .sort((a, b) => new Date(b.started_at).getTime() - new Date(a.started_at).getTime())
        .slice(0, 10)
})

usePageTitle(() => props.warmSite.name)
</script>

<template>
    <Head :title="`${warmSite.name} — Cache Warming`" />

    <div class="space-y-8">
        <BackLink :href="route('warming.index')" label="Back to Cache Warming" />

        <!-- Site header -->
        <div class="flex flex-col md:flex-row md:items-start justify-between gap-4">
            <div>
                <div class="flex items-center gap-3 flex-wrap">
                    <Etiquette :ton="warmSite.mode === 'sitemap' ? 'info' : 'neutre'">{{ warmSite.mode_label }}</Etiquette>
                    <Etiquette v-if="!warmSite.is_active" ton="attenue">Paused</Etiquette>
                </div>
                <div class="flex items-center gap-4 mt-2 text-sm text-[var(--doux)]">
                    <span class="font-mono">{{ warmSite.domain }}</span>
                    <span>·</span>
                    <span>{{ frequencyLabel(warmSite.frequency_minutes) }}</span>
                    <span v-if="warmSite.last_warmed_at">
                        · Last run {{ formatDateTime(warmSite.last_warmed_at) }}
                    </span>
                </div>
            </div>

            <!-- Action buttons -->
            <div class="flex items-center gap-3 shrink-0">
                <Bouton variante="primaire" @click="warmNow">
                    <template #icone-avant>
                        <Icone nom="flamme" taille="sm" />
                    </template>
                    Warm Now
                </Bouton>
                <Bouton :href="route('warming.edit', warmSite.id)">
                    <template #icone-avant>
                        <Icone nom="modifier" taille="sm" />
                    </template>
                    Edit
                </Bouton>
                <Bouton variante="danger" @click="showDeleteDialog = true">
                    <template #icone-avant>
                        <Icone nom="supprimer" taille="sm" />
                    </template>
                    Delete
                </Bouton>
            </div>
        </div>

        <!-- Linked Monitor -->
        <div v-if="warmSite.monitor" class="glass p-4 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="w-2 h-2 rounded-full bg-emerald-400 shrink-0"></div>
                <div>
                    <span class="text-sm text-zinc-400">Linked Monitor:</span>
                    <Link :href="route('monitors.show', warmSite.monitor.id)" class="text-accent hover:underline ml-2 text-sm font-medium">
                        {{ warmSite.monitor.name }}
                    </Link>
                    <span class="text-zinc-600 text-xs ml-2 font-mono">{{ warmSite.monitor.url }}</span>
                </div>
            </div>
        </div>

        <!-- Last successful warm badge -->
        <!-- A segment never breaks: the line wraps between segments (the dots are dropped below 640px). -->
        <div v-if="lastSuccessfulRun" class="glass p-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
            <span class="text-zinc-400 whitespace-nowrap">Last successful warm:</span>
            <span class="text-white font-medium whitespace-nowrap">{{ timeAgo(lastSuccessfulRun.started_at) }}</span>
            <span class="text-[var(--doux)] max-sm:hidden" aria-hidden="true">·</span>
            <span class="text-zinc-400 whitespace-nowrap">{{ lastSuccessfulRun.urls_total }} URLs</span>
            <span class="text-[var(--doux)] max-sm:hidden" aria-hidden="true">·</span>
            <span class="text-[var(--succes)] whitespace-nowrap">{{ Math.round(lastSuccessfulRun.hit_ratio * 100) }}% hit</span>
        </div>

        <div v-if="lastSuccessfulRun?.cdn_not_caching" class="glass p-3 text-sm text-amber-400">
            The CDN is not caching these pages: warming has no effect.
        </div>

        <!-- Stats cards (24h aggregated) -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <GlassCard>
                <div class="text-2xl font-bold" :class="stats24h.hit_ratio !== null ? hitRatioText(stats24h.hit_ratio) : 'text-zinc-600'">
                    {{ stats24h.hit_ratio !== null ? `${stats24h.hit_ratio}%` : '—' }}
                </div>
                <div class="text-xs text-[var(--doux)] uppercase tracking-wider mt-1">Hit Ratio</div>
                <div class="text-xs text-zinc-600 mt-0.5">24h avg</div>
            </GlassCard>
            <GlassCard>
                <div class="text-2xl font-bold text-white">{{ stats24h.total_urls || '—' }}</div>
                <div class="text-xs text-[var(--doux)] uppercase tracking-wider mt-1">URLs Warmed</div>
                <div class="text-xs text-zinc-600 mt-0.5">24h total</div>
            </GlassCard>
            <GlassCard>
                <div class="text-2xl font-bold text-white">
                    {{ stats24h.avg_response_ms ? `${stats24h.avg_response_ms}ms` : '—' }}
                </div>
                <div class="text-xs text-[var(--doux)] uppercase tracking-wider mt-1">Avg Response</div>
                <div class="text-xs text-zinc-600 mt-0.5">24h avg</div>
            </GlassCard>
            <GlassCard>
                <div class="text-2xl font-bold" :class="stats24h.runs_total > 0 ? 'text-white' : 'text-zinc-600'">
                    {{ stats24h.runs_total > 0 ? `${stats24h.runs_completed}/${stats24h.runs_total}` : '—' }}
                </div>
                <div class="text-xs text-[var(--doux)] uppercase tracking-wider mt-1">Success Rate</div>
                <div class="text-xs text-zinc-600 mt-0.5">24h runs</div>
            </GlassCard>
        </div>

        <!-- Hit Ratio Chart -->
        <div class="glass p-4">
            <h3 class="text-sm font-medium text-zinc-400 mb-3">Hit Ratio Trend</h3>
            <WarmingHitRatioChart :chartData="chartData" />
        </div>

        <!-- Config detail (sitemap_url or urls list) -->
        <GlassCard title="Configuration">
            <div class="space-y-3 text-sm">
                <div class="flex gap-6 flex-wrap">
                    <div>
                        <span class="text-[var(--doux)] uppercase text-xs tracking-wider">Mode</span>
                        <p class="text-white mt-0.5">{{ warmSite.mode_label }}</p>
                    </div>
                    <div>
                        <span class="text-[var(--doux)] uppercase text-xs tracking-wider">Max URLs</span>
                        <p class="text-white mt-0.5">{{ warmSite.max_urls }}</p>
                    </div>
                    <div>
                        <span class="text-[var(--doux)] uppercase text-xs tracking-wider">Frequency</span>
                        <p class="text-white mt-0.5">{{ frequencyLabel(warmSite.frequency_minutes) }}</p>
                    </div>
                    <div>
                        <span class="text-[var(--doux)] uppercase text-xs tracking-wider">Timeout</span>
                        <p class="text-white mt-0.5">{{ warmSite.timeout_seconds }}s</p>
                    </div>
                </div>
                <div v-if="warmSite.sitemap_url">
                    <span class="text-[var(--doux)] uppercase text-xs tracking-wider">Sitemap URL</span>
                    <p class="text-white font-mono mt-0.5 text-xs break-all">{{ warmSite.sitemap_url }}</p>
                </div>
                <div v-if="warmSite.urls && warmSite.urls.length > 0">
                    <span class="text-[var(--doux)] uppercase text-xs tracking-wider">URLs ({{ warmSite.urls.length }})</span>
                    <div class="mt-1 max-h-36 overflow-y-auto space-y-0.5">
                        <p v-for="url in warmSite.urls" :key="url" class="text-white font-mono text-xs">{{ url }}</p>
                    </div>
                </div>
            </div>
        </GlassCard>

        <!-- Recent Runs table -->
        <GlassCard title="Recent Runs" :padding="0">
            <template #actions>
                <span class="text-xs text-[var(--doux)]">Last {{ filteredRuns.length }} run{{ filteredRuns.length === 1 ? '' : 's' }}</span>
            </template>
            <div v-if="filteredRuns.length === 0" class="flex flex-col items-center justify-center py-12 text-center">
                <p class="text-[var(--doux)] text-sm">No runs yet. Click "Warm Now" to trigger the first run.</p>
            </div>
            <Tableau
                v-else
                class="tableau-nu"
                :colonnes="colonnesRuns"
                :lignes="filteredRuns"
                cle-ligne="id"
                libelle="Recent runs"
                :vide="emptyTableLabel"
            >
                <template #cellule-started_at="{ ligne: run }">
                    <Link
                        :href="route('warming.run-detail', { warming: warmSite.id, warmRun: run.id })"
                        class="text-accent hover:underline text-sm"
                    >
                        {{ formatDateTime(run.started_at) }}
                    </Link>
                </template>
                <template #cellule-duration_seconds="{ ligne: run }">
                    <span class="text-sm text-zinc-400 font-mono">{{ formatDuration(run.duration_seconds) }}</span>
                </template>
                <template #cellule-urls_total="{ ligne: run }">
                    <span class="text-sm text-zinc-300">{{ run.urls_total }}</span>
                </template>
                <template #cellule-hit_ratio="{ ligne: run }">
                    <span class="text-sm font-medium" :class="hitRatioText(run.hit_ratio)">{{ run.hit_ratio }}%</span>
                </template>
                <template #cellule-urls_miss="{ ligne: run }">
                    <span class="text-sm text-zinc-400">{{ run.urls_miss }}</span>
                </template>
                <template #cellule-urls_error="{ ligne: run }">
                    <span class="text-sm" :class="run.urls_error > 0 ? 'text-[var(--danger)]' : 'text-zinc-600'">{{ run.urls_error }}</span>
                </template>
                <template #cellule-status="{ ligne: run }">
                    <Etiquette :ton="etiquetteTon(warmRunState(run.status).tone)" point>{{ warmRunState(run.status).label }}</Etiquette>
                </template>
            </Tableau>
        </GlassCard>
    </div>

    <!-- Delete confirmation -->
    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Warm Site"
        :message="`Are you sure you want to delete '${warmSite.name}'? All run history will be permanently removed.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="confirmDelete"
    />
</template>
