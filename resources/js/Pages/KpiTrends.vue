<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { type ColonneTableau, Icone, Tableau, Variation } from '../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import OverviewTabs from '@/Components/Overview/OverviewTabs.vue'
import GlassCard from '@/Components/GlassCard.vue'
import SeoTrendBadge, { type SeoTrendLike } from '@/Components/SeoTrendBadge.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { formatMs, formatNumber } from '@/lib/format'
import { emptyTableLabel } from '@/lib/radiank-labels'
import { TONE_CARD, TONE_TEXT, healthScoreTone } from '@/lib/state'
import { searchClicksDetail, type SearchClicks } from '@/Types/kpiHistory'

// ─── Types ───────────────────────────────────────────────────────────────────

interface SiteKpis {
    gsc_clicks_28d: number | null
    gsc_impressions_28d: number | null
    gsc_position_28d: number | null
    bing_clicks_28d: number | null
    ga4_users_28d: number | null
    ttfb: number | null
}

interface SiteHealthScore {
    score: number
    grade: string
    trend: string
    seo_trend?: SeoTrendLike | null
}

interface SiteRow {
    id: number
    name: string
    domain: string
    kpis?: SiteKpis | null
    /** Google + Bing total over 28 days and its evolution. */
    search_clicks?: SearchClicks | null
    health_score?: SiteHealthScore | null
}

interface LighthouseCard {
    monitor_id: number
    monitor_name: string
    site_name: string | null
    performance: number | null
    seo: number | null
    accessibility: number | null
    best_practices: number | null
    scored_at: string | null
}

const props = defineProps<{
    sites?: SiteRow[] | null
    lighthouse?: LighthouseCard[] | null
}>()

useRealtimeUpdates({
    onInsightChanged: ['sites', 'lighthouse'],
    onLighthouseCompleted: ['sites', 'lighthouse'],
    onMonitorChecked: ['sites'],
})

// ─── Helpers ─────────────────────────────────────────────────────────────────

function fmtPos(n: number | null | undefined): string {
    if (n == null) return '—'
    return '#' + n.toFixed(1)
}

function healthColor(score: number | null | undefined): string {
    const tone = healthScoreTone(score)
    return `${TONE_TEXT[tone]} ${TONE_CARD[tone]}`
}

function ttfbColor(ms: number | null | undefined): string {
    if (ms == null) return 'text-[var(--doux)]'
    if (ms < 800) return 'text-[var(--succes)]'
    if (ms < 2000) return 'text-amber-400'
    return 'text-[var(--danger)]'
}

// Lighthouse score colour — 90/50 thresholds matching the rest of the app
function lhColor(v: number | null | undefined): string {
    if (v == null) return 'var(--faible)'
    if (v >= 90) return 'var(--succes)'
    if (v >= 50) return 'var(--alerte)'
    return 'var(--danger)'
}

const colonnes: ColonneTableau[] = [
    { cle: 'name', libelle: 'Site', principale: true },
    { cle: 'search_clicks', libelle: 'Search clicks (Google + Bing)', numerique: true },
    { cle: 'gsc_clicks_28d', libelle: 'GSC clicks', numerique: true },
    { cle: 'gsc_impressions_28d', libelle: 'GSC impr.', numerique: true },
    { cle: 'gsc_position_28d', libelle: 'Position', numerique: true },
    { cle: 'bing_clicks_28d', libelle: 'Bing', numerique: true },
    { cle: 'ga4_users_28d', libelle: 'GA4 users', numerique: true },
    { cle: 'ttfb', libelle: 'TTFB p75', numerique: true },
    { cle: 'health_score', libelle: 'Health', alignement: 'droite' },
]

const sites = props.sites ?? []
const lighthouseCards = props.lighthouse ?? []
</script>

<template>
    <Head title="KPI & Trends" />

    <div class="space-y-10">
        <OverviewTabs current="trends" class="mb-6" />

        <PageHeader
            title="KPI & Trends"
            description="Search Console, GA4, Bing and TTFB metrics across all sites"
        />

        <!-- ─── Sites table ──────────────────────────────────────────────────── -->
        <section>
            <GlassCard v-if="sites.length > 0" :padding="0">
                <h2 class="section-label px-4 pt-4 pb-3">Sites — 28 day overview</h2>

            <Tableau
                class="tableau-nu"
                :colonnes="colonnes"
                :lignes="sites"
                cle-ligne="id"
                libelle="Sites, 28 day overview"
                :vide="emptyTableLabel"
            >
                <!-- Site name + link to cockpit -->
                <template #cellule-name="{ ligne: site }">
                    <Link
                        :href="route('sites.show', site.id)"
                        class="group block max-sm:py-1.5"
                        :title="site.domain"
                    >
                        <span class="font-medium text-zinc-200 group-hover:text-white transition-colors truncate max-w-[180px] block">{{ site.name }}</span>
                        <span class="text-xs text-zinc-600 font-mono">{{ site.domain }}</span>
                    </Link>
                </template>

                <!-- Google + Bing total, its evolution vs the previous 28 days, the split underneath -->
                <template #cellule-search_clicks="{ ligne: site }">
                    <span class="font-mono text-zinc-300">{{ formatNumber(site.search_clicks?.total) }}</span>
                    <Variation v-if="site.search_clicks?.change_pct != null" :valeur="site.search_clicks.change_pct" format="pourcent" locale="en-US" reference="vs the previous 28 days" class="ml-1.5 text-xs font-semibold tabular-nums" />
                    <span
                        v-if="searchClicksDetail(site.search_clicks?.google?.clicks, site.search_clicks?.bing?.clicks)"
                        class="block text-xs text-zinc-600 tabular-nums"
                    >{{ searchClicksDetail(site.search_clicks?.google?.clicks, site.search_clicks?.bing?.clicks) }}</span>
                </template>

                <template #cellule-gsc_clicks_28d="{ ligne: site }">
                    <span class="font-mono text-zinc-300">{{ formatNumber(site.kpis?.gsc_clicks_28d) }}</span>
                </template>

                <template #cellule-gsc_impressions_28d="{ ligne: site }">
                    <span class="font-mono text-[var(--doux)]">{{ formatNumber(site.kpis?.gsc_impressions_28d) }}</span>
                </template>

                <!-- Average position -->
                <template #cellule-gsc_position_28d="{ ligne: site }">
                    <span class="font-mono" :class="site.kpis?.gsc_position_28d != null ? 'text-amber-400' : 'text-zinc-600'">
                        {{ fmtPos(site.kpis?.gsc_position_28d) }}
                    </span>
                </template>

                <template #cellule-bing_clicks_28d="{ ligne: site }">
                    <span class="font-mono text-[var(--doux)]">{{ formatNumber(site.kpis?.bing_clicks_28d) }}</span>
                </template>

                <template #cellule-ga4_users_28d="{ ligne: site }">
                    <span class="font-mono text-zinc-300">{{ formatNumber(site.kpis?.ga4_users_28d) }}</span>
                </template>

                <template #cellule-ttfb="{ ligne: site }">
                    <span class="font-mono text-xs" :class="ttfbColor(site.kpis?.ttfb)">
                        {{ formatMs(site.kpis?.ttfb) }}
                    </span>
                </template>

                <!-- Health score badge -->
                <template #cellule-health_score="{ ligne: site }">
                    <span
                        v-if="site.health_score != null"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-semibold border tabular-nums"
                        :class="healthColor(site.health_score.score)"
                    >
                        {{ site.health_score.score }}<span class="opacity-60">&nbsp;· {{ site.health_score.grade }}</span>
                    </span>
                    <span v-else class="text-zinc-700 text-xs">—</span>
                    <SeoTrendBadge :trend="site.health_score?.seo_trend" class="ml-1.5" />
                </template>
            </Tableau>
            </GlassCard>

            <!-- Empty state -->
            <GlassCard
                v-else
                class="flex flex-col items-center justify-center py-16 text-center"
            >
                <Icone nom="page-web" taille="xl" class="text-zinc-700 mb-3" />
                <p class="text-sm text-[var(--doux)]">No sites configured yet.</p>
                <Link :href="route('sites.index')" class="mt-3 text-xs text-accent hover:underline transition-colors">
                    Add your first site &rarr;
                </Link>
            </GlassCard>
        </section>

        <!-- ─── Lighthouse grid ──────────────────────────────────────────────── -->
        <section v-if="lighthouseCards.length > 0">
            <h2 class="text-xs font-semibold uppercase tracking-wider text-[var(--doux)] mb-3">Lighthouse scores</h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                <GlassCard
                    v-for="card in lighthouseCards"
                    :key="card.monitor_id"
                    :padding="4"
                >
                    <!-- Card header -->
                    <div class="flex items-start justify-between gap-2 mb-4">
                        <div class="min-w-0">
                            <Link
                                :href="route('monitors.show', card.monitor_id)"
                                class="text-sm font-medium text-zinc-200 hover:text-white transition-colors truncate block"
                            >
                                {{ card.monitor_name }}
                            </Link>
                            <span v-if="card.site_name" class="text-xs text-zinc-600">{{ card.site_name }}</span>
                        </div>
                    </div>

                    <!-- 4 mini scores in a 2×2 grid -->
                    <div class="grid grid-cols-4 gap-1.5">
                        <div
                            v-for="item in [
                                { label: 'Perf', value: card.performance },
                                { label: 'SEO',  value: card.seo },
                                { label: 'A11y', value: card.accessibility },
                                { label: 'BP',   value: card.best_practices },
                            ]"
                            :key="item.label"
                            class="flex flex-col items-center p-2 rounded-lg bg-white/[0.03] border border-white/5"
                        >
                            <span
                                class="text-base font-bold tabular-nums leading-none"
                                :style="{ color: lhColor(item.value) }"
                            >
                                {{ item.value != null ? item.value : '—' }}
                            </span>
                            <span class="text-xs uppercase tracking-wider text-zinc-600 mt-1">{{ item.label }}</span>
                        </div>
                    </div>

                    <!-- Last scored timestamp -->
                    <div v-if="card.scored_at" class="mt-2 text-xs text-zinc-700 text-right font-mono">
                        {{ new Date(card.scored_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) }}
                    </div>
                </GlassCard>
            </div>
        </section>
    </div>
</template>
