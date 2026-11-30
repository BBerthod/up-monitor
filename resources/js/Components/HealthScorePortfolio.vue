<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import GlassCard from '@/Components/GlassCard.vue'
import EmptyState from '@/Components/EmptyState.vue'
import UptimeStrip from '@/Components/Overview/UptimeStrip.vue'
import SeoTrendBadge from '@/Components/SeoTrendBadge.vue'
import StateDot from '@/Components/StateDot.vue'
import { type ColonneTableau, Etiquette, Tableau } from '../../theme/src/vue'
import { timeAgo as formatTimeAgo } from '@/lib/format'
import { TONE_TEXT, healthScoreTone, monitorState, etiquetteTon, uptimeTone } from '@/lib/state'

interface BreakdownDimension {
    score: number
    weight: number
    available?: boolean
    value?: number
    performance?: number
    p95_ms?: number
}

interface SeoTrend {
    level: string
    metric?: string | null
    adjusted_pct?: number | null
    seasonally_adjusted?: boolean
}

interface DomainCounts {
    availability: number
    seo_business: number
    infrastructure: number
}

interface Coverage {
    available: string[]
    missing: string[]
    ratio: number
}

interface TimelineDay {
    date: string
    status: 'up' | 'partial' | 'down' | 'no_data'
    uptime: number | null
    incidents: number
}

interface SiteHealth {
    monitor_id: number
    site: string
    name: string
    score: number
    grade: string
    trend: 'up' | 'down' | 'flat'
    coverage?: Coverage
    seo_trend?: SeoTrend | null
    breakdown: {
        uptime: BreakdownDimension
        perf: BreakdownDimension
        ttfb: BreakdownDimension
    }
    domain_counts?: DomainCounts | null
    // Merged by DashboardOverviewService — see DashboardController.
    status?: 'up' | 'down' | 'pending'
    last_checked_at?: string | null
    down_since?: string | null
    uptime_30d?: number | null
    timeline?: TimelineDay[]
}

interface HealthData {
    sites: SiteHealth[]
    computed_at: string
}

const props = defineProps<{
    health: HealthData
}>()

// ------------------------------------------------------------------
// Score badge colour — console rule: calm grey is the default, colour
// only marks a problem (amber/red), never a decorative "everything is
// emerald" state.
// ------------------------------------------------------------------
const scoreColorClass = (score: number): string => {
    const tone = healthScoreTone(score)
    if (tone === 'ok') return 'text-[var(--color-text-primary)] border-[var(--color-border)]'
    if (tone === 'warning') return 'text-[var(--color-warning)] border-[var(--color-warning)]/30'
    return 'text-[var(--color-danger)] border-[var(--color-danger)]/30'
}

const dimensionColorClass = (score: number): string => {
    const tone = healthScoreTone(score)
    if (tone === 'ok') return 'text-[var(--color-text-secondary)]'
    if (tone === 'warning') return 'text-[var(--color-warning)]'
    return 'text-[var(--color-danger)]'
}

const computedAtLabel = computed(() => {
    if (!props.health.computed_at) return null
    return formatTimeAgo(props.health.computed_at, { justNow: 'Just now' })
})

const timeAgo = (iso: string | null | undefined): string => {
    if (!iso) return 'never'
    const s = Math.floor((Date.now() - new Date(iso).getTime()) / 1000)
    if (s < 5) return 'just now'
    if (s < 60) return `${s}s ago`
    const m = Math.floor(s / 60)
    if (m < 60) return `${m}m ago`
    if (m < 1440) return `${Math.floor(m / 60)}h ago`
    return `${Math.floor(m / 1440)}d ago`
}

// Named dimensions in clear text — never the cryptic U/S/P/T initials. A
// dimension with no data reads "—", it is never averaged into a fake score.
const DIMENSIONS: Array<{ key: 'uptime' | 'perf' | 'ttfb'; label: string }> = [
    { key: 'uptime', label: 'Uptime' },
    { key: 'perf', label: 'Performance' },
    { key: 'ttfb', label: 'TTFB' },
]

// A score built on a single dimension (uptime only, most commonly) is still
// a fair number, but a bare grade letter next to it implies four signals
// backed it — say plainly which one did instead.
const soleDimension = (site: SiteHealth): string | null => {
    const available = site.coverage?.available ?? []
    if (available.length !== 1) return null

    return DIMENSIONS.find((d) => d.key === available[0])?.label ?? null
}

const coverageTitle = (site: SiteHealth): string => {
    const missing = site.coverage?.missing ?? []
    const labels = missing.map((key) => DIMENSIONS.find((d) => d.key === key)?.label ?? key)

    return `No data for ${labels.join(', ')} — their weight was redistributed across the dimensions that do have data.`
}

const hasDomainCounts = (counts: DomainCounts | null | undefined): counts is DomainCounts => {
    if (!counts) return false
    return counts.availability > 0 || counts.seo_business > 0 || counts.infrastructure > 0
}

const colonnes: ColonneTableau[] = [
    { cle: 'state', libelle: 'State' },
    { cle: 'site', libelle: 'Site', principale: true },
    { cle: 'timeline', libelle: '30d' },
    { cle: 'uptime_30d', libelle: 'Uptime', numerique: true, alignement: 'droite' },
    { cle: 'last_checked_at', libelle: 'Last check' },
    { cle: 'score', libelle: 'Health', alignement: 'droite' },
]

// A site without a status is read as up, as before.
const siteState = (site: SiteHealth) => monitorState(site.status ?? 'up')
</script>

<template>
    <GlassCard title="Sites">
        <template #actions>
            <span v-if="computedAtLabel" class="text-xs text-[var(--color-text-muted)]">
                Updated {{ computedAtLabel }}
            </span>
        </template>

        <EmptyState
            v-if="health.sites.length === 0"
            title="No sites yet"
            description="Add monitors to start tracking portfolio health scores."
            icon="globe"
            flat
        />

        <!-- Mobile: stacked rows (state + name + health / full-width strip / uptime · last check · dimensions) — the
             table's six columns don't fit a 390px viewport without truncating Uptime, Last check and Health. -->
        <div v-if="health.sites.length > 0" class="md:hidden divide-y divide-[var(--color-border)]">
            <div v-for="site in health.sites" :key="site.monitor_id" class="py-3">
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2 min-w-0">
                        <StateDot :tone="siteState(site).tone" :label="`Status: ${siteState(site).label}`" :pulse="siteState(site).tone === 'danger'" />
                        <Link
                            :href="route('monitors.show', site.monitor_id)"
                            class="text-sm font-medium text-[var(--color-text-primary)] hover:text-[var(--color-primary-400)] transition-colors truncate"
                        >
                            {{ site.name }}
                        </Link>
                        <Etiquette
                            v-if="siteState(site).tone !== 'ok'"
                            :ton="etiquetteTon(siteState(site).tone)"
                            class="shrink-0"
                        >{{ siteState(site).label }}</Etiquette>
                    </div>
                    <div class="flex-shrink-0 inline-flex items-center gap-1.5 font-mono">
                        <span class="text-base font-semibold tabular-nums" :class="scoreColorClass(site.score)">{{ site.score }}</span>
                        <span
                            v-if="!soleDimension(site)"
                            class="text-xs font-semibold uppercase px-1 py-0.5 rounded border"
                            :class="scoreColorClass(site.score)"
                        >{{ site.grade }}</span>
                    </div>
                </div>

                <div class="mt-2">
                    <UptimeStrip v-if="site.timeline?.length" :days="site.timeline" class="w-full [&>span]:flex-1" />
                    <span v-else class="text-xs text-[var(--color-text-faint)]">—</span>
                </div>

                <div v-if="site.seo_trend" class="mt-2">
                    <SeoTrendBadge :trend="site.seo_trend" />
                </div>

                <div class="mt-2 flex items-center gap-2.5 flex-wrap text-xs font-mono">
                    <span class="text-[var(--color-text-muted)]">
                        <span :class="TONE_TEXT[uptimeTone(site.uptime_30d)]">{{ site.uptime_30d != null ? `${site.uptime_30d.toFixed(2)}%` : '—' }}</span> uptime
                    </span>
                    <span class="text-[var(--color-text-faint)]">·</span>
                    <span class="text-[var(--color-text-muted)]">{{ timeAgo(site.last_checked_at) }}</span>
                    <span class="text-[var(--color-text-faint)]">·</span>
                    <span
                        v-for="dim in DIMENSIONS"
                        :key="dim.key"
                        :class="site.breakdown[dim.key].available === false ? 'text-[var(--color-text-faint)]' : dimensionColorClass(site.breakdown[dim.key].score)"
                        :title="dim.label"
                    >
                        {{ dim.label }} {{ site.breakdown[dim.key].available === false ? '—' : site.breakdown[dim.key].score }}
                    </span>
                </div>
            </div>
        </div>

        <!-- Desktop / tablet: full table -->
        <Tableau
            v-if="health.sites.length > 0"
            class="tableau-nu hidden md:block"
            :colonnes="colonnes"
            :lignes="health.sites"
            cle-ligne="monitor_id"
            libelle="Portfolio health by site"
        >
            <!-- State -->
            <template #cellule-state="{ ligne: site }">
                <span class="whitespace-nowrap"><Etiquette :ton="etiquetteTon(siteState(site).tone)" point>{{ siteState(site).label }}</Etiquette></span>
            </template>

            <!-- Site name + breakdown -->
            <template #cellule-site="{ ligne: site }">
                <Link
                    :href="route('monitors.show', site.monitor_id)"
                    class="text-sm font-medium text-[var(--color-text-primary)] hover:text-[var(--color-primary-400)] transition-colors truncate block"
                >
                    {{ site.name }}
                </Link>
                <p class="text-xs text-[var(--color-text-faint)] font-mono truncate mt-0.5">{{ site.site }}</p>

                <!-- Named dimensions, in clear text, never cryptic initials -->
                <div class="flex items-center gap-2.5 mt-1.5 flex-wrap text-xs font-mono">
                    <span
                        v-for="dim in DIMENSIONS"
                        :key="dim.key"
                        :class="site.breakdown[dim.key].available === false ? 'text-[var(--color-text-faint)]' : dimensionColorClass(site.breakdown[dim.key].score)"
                        :title="dim.label"
                    >
                        {{ dim.label }} {{ site.breakdown[dim.key].available === false ? '—' : site.breakdown[dim.key].score }}
                    </span>
                </div>

                <div
                    v-if="hasDomainCounts(site.domain_counts)"
                    class="flex items-center gap-1.5 mt-1.5 flex-wrap"
                >
                    <span
                        v-if="site.domain_counts!.availability > 0"
                        class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-semibold text-[var(--color-danger)] border border-[var(--color-danger)]/20"
                        title="Availability insights"
                    >
                        {{ site.domain_counts!.availability }} availability
                    </span>
                    <span
                        v-if="site.domain_counts!.seo_business > 0"
                        class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-semibold text-[var(--color-info)] border border-[var(--color-info)]/20"
                        title="SEO & Business insights"
                    >
                        {{ site.domain_counts!.seo_business }} SEO
                    </span>
                    <span
                        v-if="site.domain_counts!.infrastructure > 0"
                        class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-xs font-semibold text-[var(--color-warning)] border border-[var(--color-warning)]/20"
                        title="Infrastructure insights"
                    >
                        {{ site.domain_counts!.infrastructure }} infra
                    </span>
                </div>
            </template>

            <!-- 30-day uptime strip -->
            <template #cellule-timeline="{ ligne: site }">
                <UptimeStrip v-if="site.timeline?.length" :days="site.timeline" />
                <span v-else class="text-xs text-[var(--color-text-faint)]">—</span>
            </template>

            <!-- Uptime % -->
            <template #cellule-uptime_30d="{ ligne: site }">
                <span class="text-sm font-mono whitespace-nowrap" :class="TONE_TEXT[uptimeTone(site.uptime_30d)]">
                    {{ site.uptime_30d != null ? `${site.uptime_30d.toFixed(2)}%` : '—' }}
                </span>
            </template>

            <!-- Last check -->
            <template #cellule-last_checked_at="{ ligne: site }">
                <span class="text-xs text-[var(--color-text-muted)] font-mono whitespace-nowrap">{{ timeAgo(site.last_checked_at) }}</span>
            </template>

            <!-- Health score -->
            <template #cellule-score="{ ligne: site }">
                <div class="inline-flex flex-col items-end whitespace-nowrap">
                    <span class="inline-flex items-center gap-1.5 font-mono">
                        <span class="text-base font-semibold tabular-nums" :class="scoreColorClass(site.score)">{{ site.score }}</span>
                        <span
                            v-if="!soleDimension(site)"
                            class="text-xs font-semibold uppercase px-1 py-0.5 rounded border"
                            :class="scoreColorClass(site.score)"
                        >{{ site.grade }}</span>
                    </span>
                    <SeoTrendBadge :trend="site.seo_trend" class="mt-1" />
                    <span
                        v-if="soleDimension(site)"
                        class="text-xs text-[var(--color-text-faint)]"
                        :title="coverageTitle(site)"
                    >{{ soleDimension(site) }} only</span>
                </div>
            </template>
        </Tableau>
    </GlassCard>
</template>
