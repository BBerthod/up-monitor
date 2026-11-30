<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, Icone } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import Sparkline from '@/Components/Sparkline.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import { activeState } from '@/lib/state'
import GlassCard from '@/Components/GlassCard.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { SiteScope } from '@/Types/page'
import { mbToGb, timeAgoSeconds } from '@/lib/format'

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

interface LatestMetric {
    cpu: number
    ram: number
    disk: number
    ram_used_mb: number
    ram_total_mb: number
    disk_used_gb: number
    disk_total_gb: number
    load_avg_1: number | null
    load_avg_5: number | null
    load_avg_15: number | null
    captured_at: string | null
}

interface SparkPoint {
    t: string
    cpu: number
    ram: number
    disk: number
}

interface Server {
    id: number
    name: string
    is_active: boolean
    has_monitoring: boolean
    latest: LatestMetric | null
    sparkline: SparkPoint[]
    sites: string[]
}

// ---------------------------------------------------------------------------
// Props
// ---------------------------------------------------------------------------

const props = defineProps<{
    servers: Server[]
}>()

// ---------------------------------------------------------------------------
// Delete
// ---------------------------------------------------------------------------

const deleteTarget = ref<Server | null>(null)
const showDeleteDialog = ref(false)

const confirmDelete = (server: Server) => {
    deleteTarget.value = server
    showDeleteDialog.value = true
}

const handleDelete = () => {
    if (!deleteTarget.value) return
    router.delete(route('servers.destroy', deleteTarget.value.id))
    deleteTarget.value = null
}

// ---------------------------------------------------------------------------
// Live updates
// ---------------------------------------------------------------------------

useRealtimeUpdates({ onServerMetricReceived: ['servers'] })

// ---------------------------------------------------------------------------
// Thresholds
// These mirror config/monitoring.php server_health thresholds — keep in sync.
// ---------------------------------------------------------------------------
const CPU_WARN = 90
const CPU_CRIT = 97
const RAM_WARN = 88
const RAM_CRIT = 95
const DISK_WARN = 85
const DISK_CRIT = 92

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function ramDetail(m: LatestMetric): string {
    return `${mbToGb(m.ram_used_mb)}/${mbToGb(m.ram_total_mb)} GB`
}

function diskDetail(m: LatestMetric): string {
    return `${m.disk_used_gb}/${m.disk_total_gb} GB`
}

function sparkValues(spark: SparkPoint[], metric: 'cpu' | 'ram' | 'disk'): number[] {
    return spark.map((p) => p[metric])
}

function sparkColor(metric: 'cpu' | 'ram' | 'disk'): string {
    return { cpu: 'var(--categorie-3)', ram: 'var(--categorie-4)', disk: 'var(--categorie-2)' }[metric]
}

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isSiteScoped = computed(() => siteScope.value?.mode === 'site')
</script>

<template>
    <Head title="Servers" />

    <div class="space-y-8">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <PageHeader
            title="Servers"
            description="Live resource health of your Dokploy servers."
        >
            <template #actions>
                <Bouton :href="route('servers.create')" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="ajouter" taille="sm" />
                    </template>
                    Add Server
                </Bouton>
            </template>
        </PageHeader>

        <!-- Empty state: site-scoped vs global -->
        <template v-if="servers.length === 0">
            <EmptyState
                v-if="isSiteScoped"
                icon="server"
                :title="`No servers linked to ${siteScope?.site?.name}`"
                description="No servers are associated with this site."
            >
                <template #action>
                    <Bouton :href="route('servers.index') + '?site=all'">
                        View all servers
                    </Bouton>
                </template>
            </EmptyState>
            <EmptyState
                v-else
                icon="server"
                title="No servers yet"
                description="Add a server, generate a token from its detail page, then install the metrics agent on the host."
            >
                <template #action>
                    <Bouton :href="route('servers.create')" variante="primaire">
                        <template #icone-avant>
                            <Icone nom="ajouter" taille="sm" />
                        </template>
                        Add Server
                    </Bouton>
                </template>
            </EmptyState>
        </template>

        <!-- Server cards -->
        <div v-if="servers.length > 0" class="grid gap-4 sm:grid-cols-1 lg:grid-cols-2 xl:grid-cols-2">
            <GlassCard
                v-for="server in servers"
                :key="server.id"
                :padding="5"
                class="group flex flex-col gap-5"
            >
                <!-- Card header -->
                <div class="flex items-start justify-between gap-3 max-sm:flex-wrap">
                    <Link
                        :href="route('servers.show', server.id)"
                        class="flex items-center gap-3 min-w-0 flex-1 max-sm:basis-full"
                    >
                        <!-- Active dot -->
                        <StateDot :tone="activeState(server.is_active).tone" :label="activeState(server.is_active).label" />
                        <h2 class="text-white font-semibold tracking-tight truncate hover:text-accent transition-colors">{{ server.name }}</h2>
                    </Link>

                    <div class="flex items-center gap-2 shrink-0 max-sm:w-full max-sm:flex-wrap">
                        <!-- Last update timestamp -->
                        <span
                            v-if="server.latest?.captured_at"
                            class="text-xs text-zinc-600 font-mono"
                        >
                            {{ timeAgoSeconds(server.latest.captured_at) }}
                        </span>
                        <!-- Monitoring not configured badge -->
                        <span
                            v-if="!server.has_monitoring"
                            class="px-2 py-0.5 rounded text-xs font-bold uppercase border bg-alerte-fond text-alerte border-alerte/30"
                        >
                            Not configured
                        </span>
                        <!-- Card actions (hover) -->
                        <div class="flex items-center gap-1 max-sm:ml-auto">
                            <Bouton
                                :href="route('servers.show', server.id)"
                                variante="discret"
                                taille="petit"
                                class="max-sm:min-w-11"
                                :aria-label="`Details for ${server.name}`"
                            >
                                <template #icone-avant>
                                    <Icone nom="exclamation" taille="sm" />
                                </template>
                            </Bouton>
                            <Bouton
                                :href="route('servers.edit', server.id)"
                                variante="discret"
                                taille="petit"
                                class="max-sm:min-w-11"
                                :aria-label="`Edit ${server.name}`"
                            >
                                <template #icone-avant>
                                    <Icone nom="modifier" taille="sm" />
                                </template>
                            </Bouton>
                            <Bouton
                                variante="discret"
                                taille="petit"
                                class="max-sm:min-w-11"
                                :aria-label="`Delete ${server.name}`"
                                @click="confirmDelete(server)"
                            >
                                <template #icone-avant>
                                    <Icone nom="supprimer" taille="sm" />
                                </template>
                            </Bouton>
                        </div>
                    </div>
                </div>

                <!-- Monitoring not configured notice -->
                <div
                    v-if="!server.has_monitoring"
                    class="rounded-lg border border-alerte/30 bg-alerte-fond p-4 text-sm text-alerte"
                >
                    No metrics agent configured.
                    <Link :href="route('servers.show', server.id)" class="underline text-alerte hover:opacity-80 transition-opacity">Generate a token</Link>
                    from the server detail page, then install the agent.
                </div>

                <!-- Waiting for first metrics -->
                <div
                    v-else-if="server.has_monitoring && server.latest === null"
                    class="rounded-lg border border-white/5 bg-white/[0.02] p-4 text-sm text-[var(--doux)] text-center"
                >
                    Waiting for first metrics&hellip;
                </div>

                <!-- Metric gauges + sparklines -->
                <template v-else-if="server.latest">
                    <div class="space-y-4">
                        <!-- CPU -->
                        <div class="space-y-2">
                            <MetricGauge
                                label="CPU"
                                :percent="server.latest.cpu"
                                :warning="CPU_WARN"
                                :critical="CPU_CRIT"
                            />
                            <Sparkline
                                :points="sparkValues(server.sparkline, 'cpu')"
                                :color="sparkColor('cpu')"
                            />
                        </div>

                        <!-- RAM -->
                        <div class="space-y-2">
                            <MetricGauge
                                label="RAM"
                                :percent="server.latest.ram"
                                :warning="RAM_WARN"
                                :critical="RAM_CRIT"
                                :detail="ramDetail(server.latest)"
                            />
                            <Sparkline
                                :points="sparkValues(server.sparkline, 'ram')"
                                :color="sparkColor('ram')"
                            />
                        </div>

                        <!-- Disk -->
                        <div class="space-y-2">
                            <MetricGauge
                                label="Disk"
                                :percent="server.latest.disk"
                                :warning="DISK_WARN"
                                :critical="DISK_CRIT"
                                :detail="diskDetail(server.latest)"
                            />
                            <Sparkline
                                :points="sparkValues(server.sparkline, 'disk')"
                                :color="sparkColor('disk')"
                            />
                        </div>

                        <!-- Load average (1/5/15 min) -->
                        <div
                            v-if="server.latest.load_avg_1 !== null"
                            class="flex items-center justify-between pt-1 text-xs"
                        >
                            <span class="text-[var(--doux)] uppercase tracking-wider text-xs font-semibold">Load avg</span>
                            <span class="font-mono text-zinc-300">
                                {{ server.latest.load_avg_1?.toFixed(2) }}
                                <span class="text-zinc-600">·</span>
                                {{ server.latest.load_avg_5?.toFixed(2) }}
                                <span class="text-zinc-600">·</span>
                                {{ server.latest.load_avg_15?.toFixed(2) }}
                            </span>
                        </div>
                    </div>
                </template>

                <!-- Divider -->
                <div class="border-t border-white/5" />

                <!-- Hosted sites -->
                <div>
                    <span class="text-xs font-semibold text-zinc-600 uppercase tracking-wider">
                        Hosted sites
                    </span>
                    <div v-if="server.sites.length > 0" class="flex flex-wrap gap-1.5 mt-2">
                        <span
                            v-for="domain in server.sites"
                            :key="domain"
                            class="px-2 py-0.5 rounded text-xs font-mono border border-white/5 bg-white/5 text-zinc-400"
                        >
                            {{ domain }}
                        </span>
                    </div>
                    <p v-else class="text-xs text-zinc-600 mt-1.5">No sites linked.</p>
                </div>
            </GlassCard>
        </div>
    </div>

    <!-- Delete confirmation -->
    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Server"
        :message="`Are you sure you want to delete '${deleteTarget?.name}'? All metrics history will be deleted.`"
        confirm-label="Delete Server"
        variant="danger"
        @confirm="handleDelete"
        @cancel="deleteTarget = null"
    />
</template>
