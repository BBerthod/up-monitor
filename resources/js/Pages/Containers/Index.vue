<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StateDot from '@/Components/StateDot.vue'
import IsoDock from '@/Components/Containers/IsoDock.vue'
import MemoryTreemap from '@/Components/Containers/MemoryTreemap.vue'
import ContainerEventFeed from '@/Components/Containers/ContainerEventFeed.vue'
import ContainerTimeline24h from '@/Components/Containers/ContainerTimeline24h.vue'
import ContainerGuards from '@/Components/Containers/ContainerGuards.vue'
import ContainerList from '@/Components/Containers/ContainerList.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { TONE_PANEL, containerState } from '@/lib/state'
import {
    formatMemMb,
    type ContainerEventRow,
    type ContainerRow,
    type ContainerSummary,
    type HostVitals,
} from '@/Types/containers'

type ColorBy = 'state' | 'memory' | 'cpu' | 'nolimit'

interface ServerOption {
    id: number
    name: string
}

const props = defineProps<{
    servers: ServerOption[]
    server: { id: number; name: string } | null
    summary: ContainerSummary | null
    host: HostVitals | null
    containers: ContainerRow[]
    events: ContainerEventRow[]
}>()

const colorBy = ref<ColorBy>('state')
const isRefreshing = ref(false)
const { timeAgo } = useTimeAgo()

useRealtimeUpdates({
    serverId: props.server?.id,
    onContainersReceived: props.server
        ? ['servers', 'server', 'summary', 'host', 'containers', 'events']
        : [],
    onInsightChanged: ['summary', 'containers', 'events'],
    onRefresh: () => {
        isRefreshing.value = true
        window.setTimeout(() => { isRefreshing.value = false }, 600)
    },
})

const colorModes: { key: ColorBy; label: string }[] = [
    { key: 'state', label: 'State' },
    { key: 'memory', label: 'Memory / limit' },
    { key: 'cpu', label: 'CPU' },
    { key: 'nolimit', label: 'No limit' },
]

const summary = computed<ContainerSummary>(() => props.summary ?? {
    total: 0,
    running: 0,
    critical: 0,
    warning: 0,
    healthy: 0,
    with_healthcheck: 0,
    no_limit: 0,
    stopped: 0,
    hidden_tasks: 0,
    captured_at: null,
    stale: false,
})

const hasServers = computed(() => props.servers.length > 0)
const hasSnapshot = computed(() => summary.value.captured_at != null || props.containers.length > 0)
const feedEvents = computed(() => props.events.slice(0, 8))
const todo = computed(() =>
    props.containers.filter((row) => row.status === 'critical' || row.status === 'warning'),
)

const statusHeadline = computed(() => {
    const s = summary.value
    if (s.critical > 0 && s.warning > 0) return `${s.critical} critical, ${s.warning} to watch`
    if (s.critical > 0) return `${s.critical} critical`
    if (s.warning > 0) return `${s.warning} to watch`
    if (s.total === 0) return 'No services yet'
    return `${s.running} service${s.running === 1 ? '' : 's'} running`
})

const statusDetail = computed(() => {
    const s = summary.value
    const critical = props.containers.find((row) => row.status === 'critical')
    const healthy = `${s.running} running of ${s.total}.`
    if (critical?.alert_title) return `${healthy} The critical service: ${critical.alert_title}.`
    return healthy
})

const snapshotMinutes = computed(() => {
    if (!summary.value.captured_at) return 0
    return Math.max(0, Math.floor((Date.now() - new Date(summary.value.captured_at).getTime()) / 60_000))
})

function percent(num: number | null | undefined, den: number | null | undefined): number {
    if (num == null || den == null || den <= 0) return 0
    return (num / den) * 100
}

const memPercent = computed(() => percent(props.host?.containers_mem_mb, props.host?.mem_total_mb))
const loadPercent = computed(() => percent(props.host?.load_avg_1, props.host?.nproc))
const diskPercent = computed(() => percent(props.host?.disk_used_gb, props.host?.disk_total_gb))
const healthPercent = computed(() => percent(summary.value.healthy, summary.value.with_healthcheck))

const memDetail = computed(() => {
    const used = props.host?.containers_mem_mb
    const total = props.host?.mem_total_mb
    if (used == null || total == null) return '—'
    return `${formatMemMb(used)} / ${formatMemMb(total)}`
})

const loadDetail = computed(() => {
    const load = props.host?.load_avg_1
    const cores = props.host?.nproc
    if (load == null || cores == null) return '—'
    return `${load.toFixed(1)} / ${cores}`
})

const diskDetail = computed(() => {
    const used = props.host?.disk_used_gb
    const total = props.host?.disk_total_gb
    if (used == null || total == null) return '—'
    return `${used}/${total} GB`
})

const healthDetail = computed(() => {
    const s = summary.value
    if (s.with_healthcheck === 0) return 'no healthchecks'
    return `${s.healthy} / ${s.with_healthcheck} healthy`
})

function gaugeTone(pct: number, warning: number, critical: number): 'ok' | 'warn' | 'crit' {
    if (pct >= critical) return 'crit'
    if (pct >= warning) return 'warn'
    return 'ok'
}

const gauges = computed(() => {
    const memHas = props.host?.containers_mem_mb != null && props.host?.mem_total_mb != null
    const cpuHas = props.host?.load_avg_1 != null && props.host?.nproc != null
    const diskHas = props.host?.disk_used_gb != null && props.host?.disk_total_gb != null
    const healthHas = summary.value.with_healthcheck > 0
    return [
        {
            key: 'mem',
            label: 'Memory',
            value: memDetail.value,
            hint: 'Containers only',
            hasData: memHas,
            percent: memPercent.value,
            tone: gaugeTone(memPercent.value, 80, 90),
        },
        {
            key: 'cpu',
            label: 'CPU load',
            value: loadDetail.value,
            hint: '1 min average / cores',
            hasData: cpuHas,
            percent: loadPercent.value,
            tone: gaugeTone(loadPercent.value, 80, 100),
        },
        {
            key: 'disk',
            label: 'Disk',
            value: diskDetail.value,
            hint: 'Root partition',
            hasData: diskHas,
            percent: diskPercent.value,
            tone: gaugeTone(diskPercent.value, 85, 92),
        },
        {
            key: 'health',
            label: 'Healthchecks',
            value: healthDetail.value,
            hint: `${Math.max(0, summary.value.total - summary.value.with_healthcheck)} without a check`,
            hasData: healthHas,
            percent: healthPercent.value,
            tone: 'ok' as const,
        },
    ]
})

function gaugeBar(tone: 'ok' | 'warn' | 'crit'): string {
    if (tone === 'crit') return 'var(--etat-erreur)'
    if (tone === 'warn') return 'var(--etat-avert)'
    return 'var(--etat-ok)'
}

function gaugeValueClass(tone: 'ok' | 'warn' | 'crit'): string {
    if (tone === 'crit') return 'text-etat-erreur'
    if (tone === 'warn') return 'text-etat-avert'
    return 'text-texte'
}

function openContainer(id: number) {
    if (!props.server) return
    router.visit(route('servers.containers.show', { server: props.server.id, container: id }))
}

function onServerChange(event: Event) {
    const id = Number((event.target as HTMLSelectElement).value)
    if (!Number.isFinite(id)) return
    router.get(route('containers.index'), { server: id }, {
        preserveScroll: true,
    })
}
</script>

<template>
    <Head title="Containers" />

    <div class="flex min-w-0 flex-col gap-5 overflow-x-clip">
        <PageHeader
            title="Control room"
            description="Live Docker services on the selected server."
            section="Infrastructure"
            icon="server"
        >
            <template #actions>
                <span
                    v-if="summary.stale && summary.captured_at"
                    class="inline-flex items-center gap-2 self-center whitespace-nowrap lg:max-xl:hidden rounded-full border border-bord bg-surface px-2.5 py-1 text-xs font-medium text-doux"
                >
                    Last snapshot {{ snapshotMinutes }} min ago
                </span>
                <span
                    v-else-if="summary.captured_at"
                    class="inline-flex items-center gap-2 self-center whitespace-nowrap lg:max-xl:hidden rounded-full bg-succes-fond px-2.5 py-1 text-xs font-medium text-etat-ok"
                >
                    <span class="live-dot h-1.5 w-1.5 rounded-full bg-etat-ok" />
                    Live · {{ timeAgo(summary.captured_at) }}
                </span>
                <label
                    v-if="servers.length > 1"
                    class="flex min-w-0 items-center gap-2 text-xs text-doux"
                >
                    Server
                    <select
                        class="h-9 max-sm:min-h-11 max-w-48 min-w-0 rounded-controle border border-bord bg-surface px-2.5 text-sm text-texte"
                        :value="server?.id"
                        @change="onServerChange"
                    >
                        <option v-for="item in servers" :key="item.id" :value="item.id">
                            {{ item.name }}
                        </option>
                    </select>
                </label>
                <Bouton
                    v-if="server"
                    :href="route('servers.containers', server.id)"
                    variante="primaire"
                >
                    Open 3D dock
                </Bouton>
            </template>
        </PageHeader>

        <div
            v-if="summary.stale && summary.captured_at"
            class="rounded-carte border border-bord bg-surface px-4 py-2.5 text-sm text-doux"
            role="status"
        >
            Last snapshot {{ snapshotMinutes }} min ago
        </div>

        <EmptyState
            v-if="!hasServers"
            icon="server"
            title="Install the containers agent"
            description="No server is reporting containers yet. Install the agent on a host (infra/server-agent/README.md) and the first snapshot appears within two minutes."
        />

        <EmptyState
            v-else-if="!hasSnapshot"
            icon="server"
            title="No snapshot yet"
            description="The containers agent reports every 60 seconds. Waiting for the first snapshot on this server."
        />

        <div
            v-else
            class="flex min-w-0 flex-col gap-5 motion-reduce:transition-none"
            :class="{ 'opacity-80': isRefreshing }"
            :aria-busy="isRefreshing"
        >
            <div class="grid min-w-0 grid-cols-[repeat(3,minmax(0,1fr))] gap-2 md:hidden">
                <div class="min-w-0 carte p-2.5">
                    <div class="text-xs text-doux">Running</div>
                    <div class="font-mono text-xl text-texte">{{ summary.running }}</div>
                </div>
                <div
                    class="min-w-0 rounded-carte border p-2.5"
                    :class="summary.critical > 0 ? 'border-etat-erreur bg-danger-fond' : 'carte'"
                >
                    <div class="text-xs text-doux">Critical</div>
                    <div class="font-mono text-xl" :class="summary.critical > 0 ? 'text-etat-erreur' : 'text-texte'">
                        {{ summary.critical }}
                    </div>
                </div>
                <div
                    class="min-w-0 rounded-carte border p-2.5"
                    :class="summary.warning > 0 ? 'border-etat-avert bg-alerte-fond' : 'carte'"
                >
                    <div class="text-xs text-doux">Warning</div>
                    <div class="font-mono text-xl" :class="summary.warning > 0 ? 'text-etat-avert' : 'text-texte'">
                        {{ summary.warning }}
                    </div>
                </div>
            </div>

            <div class="grid min-w-0 grid-cols-1 gap-3.5 sm:grid-cols-[repeat(2,minmax(0,1fr))] xl:grid-cols-[minmax(0,1.25fr)_repeat(4,minmax(0,1fr))]">
                <section
                    class="flex min-w-0 flex-col gap-2 rounded-carte border p-4 sm:col-span-2 xl:col-span-1"
                    :class="summary.critical > 0
                        ? 'border-etat-erreur bg-danger-fond'
                        : summary.warning > 0
                            ? 'border-etat-avert bg-alerte-fond'
                            : 'carte'"
                >
                    <h2 class="text-[12.5px] font-medium text-doux">Global state</h2>
                    <p class="text-xl font-semibold text-texte">{{ statusHeadline }}</p>
                    <p class="text-[12.5px] leading-snug text-texte">{{ statusDetail }}</p>
                </section>
                <div
                    v-for="gauge in gauges"
                    :key="gauge.key"
                    class="flex min-w-0 flex-col gap-1.5 carte p-4"
                >
                    <span class="text-[12.5px] font-medium text-doux">{{ gauge.label }}</span>
                    <span
                        class="min-w-0 truncate font-mono text-sm tabular-nums"
                        :class="gauge.hasData ? gaugeValueClass(gauge.tone) : 'text-texte'"
                    >{{ gauge.value }}</span>
                    <span
                        v-if="gauge.hasData"
                        class="block h-1.5 overflow-hidden rounded-full bg-texte/10"
                    >
                        <span
                            class="block h-1.5"
                            :style="{
                                width: `${Math.min(100, gauge.percent)}%`,
                                background: gaugeBar(gauge.tone),
                            }"
                            role="progressbar"
                            :aria-valuenow="Math.round(gauge.percent)"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            :aria-label="gauge.label"
                        />
                    </span>
                    <p class="mt-0.5 text-xs text-faible">{{ gauge.hint }}</p>
                </div>
            </div>

            <section v-if="server && todo.length > 0" class="flex min-w-0 flex-col gap-2 md:hidden" aria-labelledby="todo-mobile">
                <h2 id="todo-mobile" class="text-[15px] font-semibold text-texte">
                    To handle
                    <span class="font-mono text-[13px] font-normal text-doux">{{ todo.length }}</span>
                </h2>
                <Link
                    v-for="row in todo"
                    :key="row.id"
                    :href="route('servers.containers.show', { server: server.id, container: row.id })"
                    class="flex min-w-0 flex-col gap-1 rounded-carte border px-3.5 py-3"
                    :class="TONE_PANEL[containerState(row.status).tone]"
                >
                    <span class="flex min-w-0 items-center gap-2">
                        <StateDot
                            :tone="containerState(row.status).tone"
                            :label="`Status: ${containerState(row.status).label}`"
                        />
                        <span class="truncate font-mono text-[12.5px] text-texte">{{ row.name }}</span>
                    </span>
                    <span class="text-sm font-medium text-texte">{{ row.alert_title || row.status }}</span>
                </Link>
            </section>

            <div class="md:hidden">
                <div class="mb-2 flex min-w-0 items-baseline gap-2">
                    <h2 class="text-[15px] font-semibold text-texte">All services</h2>
                    <span class="ml-auto text-xs text-doux">sorted by memory</span>
                </div>
                <ContainerList :containers="containers" @select="openContainer" />
            </div>

            <section
                class="hidden min-w-0 flex-col gap-3 carte p-4 md:flex"
                aria-labelledby="dock"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-2.5">
                    <h2 id="dock" class="text-[15px] font-semibold text-texte">The dock</h2>
                    <span class="text-xs text-faible">one box = one service · height = memory used</span>
                    <div role="group" aria-label="Color by" class="ml-auto flex min-w-0 flex-wrap gap-1">
                        <button
                            v-for="mode in colorModes"
                            :key="mode.key"
                            type="button"
                            class="puce-tactile h-7 rounded-controle border px-2.5 text-xs"
                            :class="colorBy === mode.key
                                ? 'border-accent bg-accent-fond text-accent'
                                : 'border-bord bg-transparent text-doux'"
                            :aria-pressed="colorBy === mode.key"
                            @click="colorBy = mode.key"
                        >
                            {{ mode.label }}
                        </button>
                    </div>
                </div>
                <div class="min-w-0 overflow-x-clip">
                    <IsoDock :containers="containers" :color-by="colorBy" @select="openContainer" />
                </div>
            </section>

            <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
                <section class="flex min-w-0 flex-col gap-3 carte p-4" aria-labelledby="tm">
                    <h2 id="tm" class="text-base font-semibold text-texte">Where memory goes</h2>
                    <MemoryTreemap :containers="containers" @select="openContainer" />
                </section>
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="feed">
                    <div class="flex min-w-0 items-baseline gap-2.5">
                        <h2 id="feed" class="text-base font-semibold text-texte">Event feed</h2>
                        <span class="ml-auto text-xs text-faible">Last 7 days</span>
                    </div>
                    <ContainerEventFeed :events="feedEvents" />
                </section>
            </div>

            <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="tl">
                    <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                        <h2 id="tl" class="text-base font-semibold text-texte">The last 24 hours</h2>
                        <span class="text-[12.5px] text-faible">a deploy is never counted as a crash</span>
                    </div>
                    <ContainerTimeline24h :events="events" />
                </section>
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="guard">
                    <h2 id="guard" class="text-base font-semibold text-texte">Guards</h2>
                    <ContainerGuards :summary="summary" />
                </section>
            </div>
        </div>
    </div>
</template>

<style scoped>
.live-dot {
    animation: live-pulse 1.6s ease-in-out infinite;
}
@keyframes live-pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.25; }
}
@media (prefers-reduced-motion: reduce) {
    .live-dot { animation: none; }
}
</style>
