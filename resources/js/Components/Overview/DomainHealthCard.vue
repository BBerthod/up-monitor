<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Icone, type NomIcone } from '../../../theme/src/vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import { timeAgo } from '@/lib/format'
import { TONE_TEXT, healthScoreTone, uptimeTone } from '@/lib/state'

type Domain = 'availability' | 'seo_business' | 'infrastructure' | 'alerting'

interface WorstMonitor {
    id?: number
    name?: string
    status?: string
}

interface WorstSite {
    id?: number
    name?: string
    score?: number
}

interface AvailabilityData {
    monitors_total?: number
    monitors_up?: number
    incidents_open?: number
    uptime_30d?: number
    worst_monitor?: WorstMonitor | null
}

interface SeoData {
    health_avg?: number | null
    quick_wins?: number
    worst_site?: WorstSite | null
    seo_trend_counts?: Record<string, number> | null
}

interface InfraServer {
    id?: number
    name?: string
    cpu?: number
    ram?: number
    disk?: number
    load_1?: number
}

interface InfraData {
    worst_server?: InfraServer | null
    servers_total?: number
    servers_silent?: number
}

interface AlertingData {
    channels_active?: number
    last_notification_at?: string | null
    failures_24h?: number
}

type DomainData = AvailabilityData | SeoData | InfraData | AlertingData

const props = defineProps<{
    domain: Domain
    data?: DomainData | null
    badge?: number
}>()

// Sites per search-trend level, non-zero only, ordered best to worst.
const SEO_TREND_LEVELS: Array<{ level: string; label: string; arrow: string; colorClass: string }> = [
    { level: 'strong_up', label: 'Strong rise', arrow: '↑↑', colorClass: 'text-[var(--color-primary-400)]' },
    { level: 'up', label: 'Rise', arrow: '↑', colorClass: 'text-[var(--color-primary-400)]' },
    { level: 'stable', label: 'Stable', arrow: '→', colorClass: 'text-[var(--color-text-secondary)]' },
    { level: 'down', label: 'Drop', arrow: '↓', colorClass: 'text-[var(--color-danger)]' },
    { level: 'strong_down', label: 'Strong drop', arrow: '↓↓', colorClass: 'text-[var(--color-danger)]' },
    { level: 'insufficient_data', label: 'Insufficient data', arrow: '–', colorClass: 'text-[var(--color-text-faint)]' },
]

const seoTrendCounts = computed(() => {
    const counts = (props.data as SeoData | null | undefined)?.seo_trend_counts ?? {}
    return SEO_TREND_LEVELS
        .map((l) => ({ ...l, count: counts[l.level] ?? 0 }))
        .filter((l) => l.count > 0)
})

const domainConfig = computed(() => {
    const configs: Record<Domain, { label: string; icon: NomIcone; href: string }> = {
        availability: { label: 'Availability', icon: 'activite', href: '/monitors' },
        seo_business: { label: 'SEO & Business', icon: 'page-web', href: '/sites' },
        infrastructure: { label: 'Infrastructure', icon: 'serveur', href: '/servers' },
        alerting: { label: 'Alerting', icon: 'cloche-point', href: '/channels' },
    }
    return configs[props.domain]
})

const badgeClass = computed(() => props.badge ? 'bg-[var(--color-warning)]/15 text-[var(--alerte)] border-[var(--color-warning)]/30' : '')

// Notch colour of the card: green = ok, amber = degraded, red = down. Null
// (no notch) while there is nothing to judge yet.
const state = computed((): 'ok' | 'avert' | 'erreur' | null => {
    const data = props.data
    if (!data) return null

    if (props.domain === 'availability') {
        const d = data as AvailabilityData
        if ((d.incidents_open ?? 0) > 0 || (d.monitors_up ?? 0) < (d.monitors_total ?? 0)) return 'erreur'
        const tone = uptimeTone(d.uptime_30d)
        return tone === 'danger' ? 'erreur' : tone === 'warning' ? 'avert' : 'ok'
    }
    if (props.domain === 'seo_business') {
        const score = (data as SeoData).health_avg
        if (score == null) return null
        const tone = healthScoreTone(score)
        return tone === 'ok' ? 'ok' : tone === 'warning' ? 'avert' : 'erreur'
    }
    if (props.domain === 'infrastructure') {
        const d = data as InfraData
        const w = d.worst_server
        if (w && ((w.cpu ?? 0) >= 90 || (w.ram ?? 0) >= 90 || (w.disk ?? 0) >= 90)) return 'erreur'
        if ((d.servers_silent ?? 0) > 0 || (w && ((w.cpu ?? 0) >= 75 || (w.ram ?? 0) >= 80 || (w.disk ?? 0) >= 80))) return 'avert'
        return w ? 'ok' : null
    }
    const d = data as AlertingData
    if ((d.failures_24h ?? 0) > 0) return 'erreur'
    return (d.channels_active ?? 0) === 0 ? 'avert' : 'ok'
})

const healthAvgClass = computed(() => {
    const tone = healthScoreTone((props.data as SeoData | null)?.health_avg ?? 0)
    if (tone === 'ok') return 'text-[var(--color-text-primary)]'
    if (tone === 'warning') return 'text-[var(--color-warning)]'
    return 'text-[var(--color-danger)]'
})

const avail = computed(() => props.domain === 'availability' ? (props.data as AvailabilityData) : null)
const seo = computed(() => props.domain === 'seo_business' ? (props.data as SeoData) : null)
const infra = computed(() => props.domain === 'infrastructure' ? (props.data as InfraData) : null)
const alerting = computed(() => props.domain === 'alerting' ? (props.data as AlertingData) : null)

const lastNotifiedAgo = (iso: string | null | undefined): string => timeAgo(iso, { empty: 'Never', justNow: 'Just now' })
</script>

<template>
    <Link :href="domainConfig.href" class="carte encoche group block hover:border-[var(--color-border-strong)] transition-colors" :class="state && `encoche-${state}`">
        <!-- Card header -->
        <div class="flex items-center justify-between gap-2 mb-2.5">
            <div class="flex min-w-0 items-center gap-2 text-[var(--color-text-secondary)] group-hover:text-[var(--color-text-primary)] transition-colors">
                <Icone :nom="domainConfig.icon" taille="sm" />
                <span class="min-w-0 truncate text-xs font-semibold uppercase tracking-wider">{{ domainConfig.label }}</span>
            </div>
            <span v-if="badge" class="shrink-0 inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded text-xs font-bold border" :class="badgeClass">{{ badge }}</span>
        </div>

        <!-- AVAILABILITY -->
        <template v-if="domain === 'availability' && avail">
            <div class="space-y-1.5">
                <div class="flex items-baseline gap-1.5">
                    <span class="text-2xl font-bold text-[var(--color-text-primary)] tabular-nums">{{ avail.monitors_up ?? 0 }}</span>
                    <span class="text-[var(--color-text-muted)] text-sm">/ {{ avail.monitors_total ?? 0 }} up</span>
                </div>
                <div class="flex items-center gap-3 text-xs">
                    <span class="text-[var(--color-text-muted)]">
                        <span :class="(avail.incidents_open ?? 0) > 0 ? 'text-[var(--color-danger)] font-medium' : 'text-[var(--color-text-secondary)]'">
                            {{ avail.incidents_open ?? 0 }}
                        </span> incidents
                    </span>
                    <span class="text-[var(--color-text-muted)]">
                        <span class="font-mono" :class="TONE_TEXT[uptimeTone(avail.uptime_30d ?? 100)]">{{ (avail.uptime_30d ?? 100).toFixed(1) }}%</span> 30d
                    </span>
                </div>
                <p v-if="avail.worst_monitor" class="flex items-center gap-1.5 text-xs text-[var(--color-danger)] truncate font-mono">
                    <span class="truncate">{{ avail.worst_monitor.name }}</span>
                    <span v-if="avail.worst_monitor.status === 'down'" class="flex-shrink-0 w-1.5 h-1.5 rounded-full bg-[var(--color-danger)]" />
                </p>
            </div>
        </template>

        <!-- SEO & BUSINESS -->
        <template v-else-if="domain === 'seo_business' && seo">
            <div class="space-y-1.5">
                <div class="flex items-baseline gap-1.5">
                    <span
                        class="text-2xl font-bold tabular-nums"
                        :class="healthAvgClass"
                    >
                        {{ Math.round(seo.health_avg ?? 0) }}
                    </span>
                    <span class="text-[var(--color-text-muted)] text-sm">/ 100</span>
                </div>
                <p class="text-xs text-[var(--color-text-muted)]">Average health</p>
                <ul v-if="seoTrendCounts.length > 0" class="flex flex-wrap gap-x-2.5 gap-y-0.5 text-xs" aria-label="Search visibility trend by level">
                    <li v-for="item in seoTrendCounts" :key="item.level" :class="item.colorClass">
                        <span aria-hidden="true">{{ item.arrow }}</span> {{ item.label }} {{ item.count }}
                    </li>
                </ul>
                <p v-if="(seo.quick_wins ?? 0) > 0" class="text-xs text-[var(--alerte)]">{{ seo.quick_wins }} quick win{{ (seo.quick_wins ?? 0) > 1 ? 's' : '' }}</p>
                <p v-if="seo.worst_site" class="text-xs text-[var(--color-danger)] truncate font-mono">
                    <span>{{ seo.worst_site.name }}</span>
                    <span v-if="seo.worst_site.score != null" class="text-[var(--color-text-muted)]"> · {{ seo.worst_site.score }}/100</span>
                </p>
            </div>
        </template>

        <!-- INFRASTRUCTURE -->
        <template v-else-if="domain === 'infrastructure' && infra">
            <div class="space-y-1.5">
                <template v-if="infra.worst_server">
                    <p class="text-xs font-medium text-[var(--color-text-secondary)] truncate">{{ infra.worst_server.name }}</p>
                    <div class="space-y-1">
                        <MetricGauge label="CPU" :percent="infra.worst_server.cpu ?? 0" :warning="75" :critical="90" />
                        <MetricGauge label="RAM" :percent="infra.worst_server.ram ?? 0" :warning="80" :critical="90" />
                        <MetricGauge label="Disk" :percent="infra.worst_server.disk ?? 0" :warning="80" :critical="90" />
                    </div>
                </template>
                <p v-else class="text-sm text-[var(--color-text-muted)]">{{ infra.servers_total ?? 0 }} server{{ (infra.servers_total ?? 0) !== 1 ? 's' : '' }}</p>
                <p v-if="(infra.servers_silent ?? 0) > 0" class="text-xs text-[var(--alerte)]">{{ infra.servers_silent }} silent</p>
            </div>
        </template>

        <!-- ALERTING -->
        <template v-else-if="domain === 'alerting' && alerting">
            <div class="space-y-1.5">
                <div class="flex items-baseline gap-1.5">
                    <span class="text-2xl font-bold text-[var(--color-text-primary)] tabular-nums">{{ alerting.channels_active ?? 0 }}</span>
                    <span class="text-[var(--color-text-muted)] text-sm">active</span>
                </div>
                <p class="text-xs text-[var(--color-text-muted)]">Last notified <span class="text-[var(--color-text-secondary)]">{{ lastNotifiedAgo(alerting.last_notification_at) }}</span></p>
                <p v-if="(alerting.failures_24h ?? 0) > 0" class="text-xs text-[var(--color-danger)]">{{ alerting.failures_24h }} failure{{ (alerting.failures_24h ?? 0) > 1 ? 's' : '' }} today</p>
            </div>
        </template>

        <!-- Fallback if no data yet -->
        <template v-else>
            <div class="h-12 flex items-center">
                <span class="text-xs text-[var(--color-text-faint)]">No data yet</span>
            </div>
        </template>
    </Link>
</template>
