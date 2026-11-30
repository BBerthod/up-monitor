<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, Etiquette } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StateDot from '@/Components/StateDot.vue'
import ServerTabs from '@/Components/Servers/ServerTabs.vue'
import IsoDock from '@/Components/Containers/IsoDock.vue'
import MemoryTreemap from '@/Components/Containers/MemoryTreemap.vue'
import ContainerMosaic from '@/Components/Containers/ContainerMosaic.vue'
import ContainerList from '@/Components/Containers/ContainerList.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { TONE_PANEL, containerState, etiquetteTon } from '@/lib/state'
import {
    CONTAINER_GROUP_LABELS,
    CONTAINER_GROUP_ORDER,
    formatCpuPercent,
    formatMemMb,
    type ContainerGroup,
    type ContainerRow,
    type ContainerSummary,
    type HostVitals,
} from '@/Types/containers'

type ColorBy = 'state' | 'memory' | 'cpu' | 'nolimit'

const props = withDefaults(defineProps<{
    server: { id: number; name: string }
    view: 'dock' | 'mosaic'
    summary: ContainerSummary
    host: HostVitals
    containers: ContainerRow[]
}>(), {
    view: 'dock',
})

const colorBy = ref<ColorBy>('state')
const selectedId = ref<number | null>(null)
const isRefreshing = ref(false)
const { timeAgo } = useTimeAgo()

useRealtimeUpdates({
    serverId: props.server.id,
    onContainersReceived: ['server', 'view', 'summary', 'host', 'containers'],
    onInsightChanged: ['summary', 'containers'],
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

const groupColor: Record<ContainerGroup, string> = {
    dokploy: 'var(--info)',
    databases: 'var(--categorie-2)',
    apps: 'var(--accent-trait)',
    compose: 'var(--violet)',
}

const isMosaic = computed(() => props.view === 'mosaic')
const hasSnapshot = computed(() => props.summary.captured_at != null || props.containers.length > 0)
const snapshotMinutes = computed(() => {
    if (!props.summary.captured_at) return 0
    return Math.max(0, Math.floor((Date.now() - new Date(props.summary.captured_at).getTime()) / 60_000))
})

const todo = computed(() =>
    props.containers.filter((row) => row.status === 'critical' || row.status === 'warning'),
)

const heaviest = computed(() =>
    [...props.containers].sort((a, b) => b.mem_used_mb - a.mem_used_mb).slice(0, 6),
)

const busiest = computed(() =>
    [...props.containers].sort((a, b) => b.cpu_percent - a.cpu_percent).slice(0, 6),
)

const maxMem = computed(() => Math.max(1, ...heaviest.value.map((row) => row.mem_used_mb)))
const maxCpu = computed(() => Math.max(1, ...busiest.value.map((row) => row.cpu_percent)))

const groupWeights = computed(() => {
    const rows = CONTAINER_GROUP_ORDER.map((group) => ({
        group,
        label: CONTAINER_GROUP_LABELS[group],
        color: groupColor[group],
        mem: props.containers
            .filter((row) => row.group === group)
            .reduce((acc, row) => acc + Math.max(0, row.mem_used_mb), 0),
    })).filter((item) => item.mem > 0)
    const total = rows.reduce((acc, item) => acc + item.mem, 0) || 1
    return rows.map((item) => ({ ...item, pct: (item.mem / total) * 100 }))
})

const totalMem = computed(() =>
    props.containers.reduce((acc, row) => acc + Math.max(0, row.mem_used_mb), 0),
)

function percent(num: number | null | undefined, den: number | null | undefined): number {
    if (num == null || den == null || den <= 0) return 0
    return Math.min(100, (num / den) * 100)
}

const vitals = computed(() => [
    {
        key: 'Memory',
        value: props.host.containers_mem_mb != null && props.host.mem_total_mb != null
            ? `${formatMemMb(props.host.containers_mem_mb)} / ${formatMemMb(props.host.mem_total_mb)}`
            : '—',
        sub: 'containers on host RAM',
        pct: percent(props.host.containers_mem_mb, props.host.mem_total_mb),
        warn: percent(props.host.containers_mem_mb, props.host.mem_total_mb) >= 80,
        hasData: props.host.containers_mem_mb != null && props.host.mem_total_mb != null,
    },
    {
        key: 'CPU load',
        value: props.host.load_avg_1 != null && props.host.nproc != null
            ? `${props.host.load_avg_1.toFixed(1)} / ${props.host.nproc}`
            : '—',
        sub: '1 min average / cores',
        pct: percent(props.host.load_avg_1, props.host.nproc),
        warn: percent(props.host.load_avg_1, props.host.nproc) >= 80,
        hasData: props.host.load_avg_1 != null && props.host.nproc != null,
    },
    {
        key: 'Disk',
        value: props.host.disk_used_gb != null && props.host.disk_total_gb != null
            ? `${props.host.disk_used_gb}/${props.host.disk_total_gb} GB`
            : '—',
        sub: 'root partition',
        pct: percent(props.host.disk_used_gb, props.host.disk_total_gb),
        warn: percent(props.host.disk_used_gb, props.host.disk_total_gb) >= 85,
        hasData: props.host.disk_used_gb != null && props.host.disk_total_gb != null,
    },
    {
        key: 'Healthchecks',
        value: props.summary.with_healthcheck > 0
            ? `${props.summary.healthy} / ${props.summary.with_healthcheck}`
            : '—',
        sub: `${Math.max(0, props.summary.total - props.summary.with_healthcheck)} without a check`,
        pct: percent(props.summary.healthy, props.summary.with_healthcheck),
        warn: false,
        hasData: props.summary.with_healthcheck > 0,
    },
])

const selected = computed(() => {
    if (selectedId.value != null) {
        const match = props.containers.find((row) => row.id === selectedId.value)
        if (match) return match
    }
    return props.containers.find((row) => row.status === 'critical')
        ?? props.containers[0]
        ?? null
})

function showUrl(id: number): string {
    return route('servers.containers.show', { server: props.server.id, container: id })
}

function openContainer(id: number) {
    router.visit(showUrl(id))
}

function onMosaicSelect(id: number) {
    if (window.matchMedia('(max-width: 767px)').matches) {
        openContainer(id)
        return
    }
    selectedId.value = id
}

function memBarColor(row: ContainerRow): string {
    if (row.status === 'critical') return 'var(--etat-erreur)'
    if (row.mem_limit_mb == null || (row.mem_ratio ?? 0) >= 0.8) return 'var(--etat-avert)'
    return 'var(--etat-ok)'
}

function replicaLabel(row: ContainerRow): string {
    if (row.replicas_running == null || row.replicas_desired == null) return row.state
    return `${row.replicas_running}/${row.replicas_desired} replica${row.replicas_desired === 1 ? '' : 's'} · ${row.state}`
}
</script>

<template>
    <Head :title="`${server.name} — Containers`" />

    <div class="flex min-w-0 flex-col gap-5 overflow-x-clip">
        <PageHeader
            :title="server.name"
            :description="isMosaic ? 'One square per service.' : 'Containers on this server.'"
            section="Infrastructure"
            icon="server"
        >
            <template #actions>
                <span
                    v-if="summary.stale && summary.captured_at"
                    class="inline-flex items-center gap-2 self-start whitespace-nowrap lg:self-center lg:max-xl:hidden rounded-full border border-bord bg-surface px-2.5 py-1 text-xs font-medium text-doux"
                >
                    Last snapshot {{ snapshotMinutes }} min ago
                </span>
                <span
                    v-else-if="summary.captured_at"
                    class="inline-flex items-center gap-2 self-start whitespace-nowrap lg:self-center lg:max-xl:hidden rounded-full bg-succes-fond px-2.5 py-1 text-xs font-medium text-etat-ok"
                >
                    <span class="live-dot h-1.5 w-1.5 rounded-full bg-etat-ok" />
                    Live · {{ timeAgo(summary.captured_at) }}
                </span>
                <div class="hidden min-w-0 gap-2.5 sm:flex lg:max-xl:gap-1.5">
                    <div class="min-w-24 carte px-3.5 py-2 lg:max-xl:min-w-0 lg:max-xl:px-2.5">
                        <div class="text-xs text-doux">Running</div>
                        <div class="font-mono text-[22px] font-medium text-texte">{{ summary.running }}</div>
                    </div>
                    <div
                        class="min-w-24 rounded-carte border px-3.5 py-2 lg:max-xl:min-w-0 lg:max-xl:px-2.5"
                        :class="summary.critical > 0 ? 'border-etat-erreur bg-danger-fond' : 'carte'"
                    >
                        <div class="text-xs text-doux">Critical</div>
                        <div
                            class="font-mono text-[22px] font-medium"
                            :class="summary.critical > 0 ? 'text-etat-erreur' : 'text-texte'"
                        >{{ summary.critical }}</div>
                    </div>
                    <div
                        class="min-w-24 rounded-carte border px-3.5 py-2 lg:max-xl:min-w-0 lg:max-xl:px-2.5"
                        :class="summary.warning > 0 ? 'border-etat-avert bg-alerte-fond' : 'carte'"
                    >
                        <div class="text-xs text-doux">Warning</div>
                        <div
                            class="font-mono text-[22px] font-medium"
                            :class="summary.warning > 0 ? 'text-etat-avert' : 'text-texte'"
                        >{{ summary.warning }}</div>
                    </div>
                </div>
            </template>
        </PageHeader>

        <ServerTabs
            :server-id="server.id"
            :current="isMosaic ? 'mosaic' : 'containers'"
        />

        <div
            v-if="summary.stale && summary.captured_at"
            class="rounded-carte border border-bord bg-surface px-4 py-2.5 text-sm text-doux"
            role="status"
        >
            Last snapshot {{ snapshotMinutes }} min ago
        </div>

        <EmptyState
            v-if="!hasSnapshot"
            icon="server"
            title="No snapshot yet"
            description="The containers agent reports every 60 seconds. Waiting for the first snapshot on this server."
        />

        <div
            v-else
            class="flex min-w-0 flex-col gap-4 motion-reduce:transition-none"
            :class="{ 'opacity-80': isRefreshing }"
            :aria-busy="isRefreshing"
        >
            <template v-if="isMosaic">
                <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]">
                    <ContainerMosaic :containers="containers" @select="onMosaicSelect" />
                    <aside
                        v-if="selected"
                        class="hidden min-w-0 flex-col gap-3.5 rounded-carte border p-4 lg:sticky lg:top-0 lg:flex"
                        :class="selected.status === 'critical'
                            ? 'border-etat-erreur bg-surface'
                            : 'carte'"
                        aria-label="Selected service"
                    >
                        <Etiquette
                            :ton="etiquetteTon(containerState(selected.status).tone)"
                            point
                            class="self-start"
                        >{{ containerState(selected.status).label }}</Etiquette>
                        <h2 class="break-all font-mono text-[15px] font-medium text-texte">{{ selected.name }}</h2>
                        <p class="text-[13px] text-doux">
                            {{ CONTAINER_GROUP_LABELS[selected.group] }}
                            · {{ replicaLabel(selected) }}
                        </p>
                        <p v-if="selected.alert_title" class="text-sm text-texte">{{ selected.alert_title }}</p>
                        <dl class="m-0 grid min-w-0 grid-cols-[auto_minmax(0,1fr)] gap-x-3.5 gap-y-2 text-[13px]">
                            <dt class="text-doux">Memory</dt>
                            <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">
                                {{ formatMemMb(selected.mem_used_mb) }}
                                <template v-if="selected.mem_limit_mb != null"> / {{ formatMemMb(selected.mem_limit_mb) }}</template>
                                <template v-else> · no limit</template>
                            </dd>
                            <dt class="text-doux">CPU</dt>
                            <dd class="m-0 text-right font-mono text-[12.5px] text-texte">{{ formatCpuPercent(selected.cpu_percent) }}</dd>
                            <dt class="text-doux">Health</dt>
                            <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ selected.health }}</dd>
                            <dt v-if="selected.image" class="text-doux">Image</dt>
                            <dd v-if="selected.image" class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ selected.image }}</dd>
                        </dl>
                        <Bouton :href="showUrl(selected.id)" variante="primaire">View detail</Bouton>
                    </aside>
                </div>
            </template>

            <template v-else>
                <div class="grid min-w-0 grid-cols-[repeat(3,minmax(0,1fr))] gap-2 sm:hidden">
                    <div class="min-w-0 carte p-2.5">
                        <div class="text-xs text-doux">Running</div>
                        <div class="font-mono text-xl text-texte">{{ summary.running }}</div>
                    </div>
                    <div
                        class="min-w-0 rounded-carte border p-2.5"
                        :class="summary.critical > 0 ? 'border-etat-erreur bg-danger-fond' : 'carte'"
                    >
                        <div class="text-xs text-doux">Critical</div>
                        <div class="font-mono text-xl" :class="summary.critical > 0 ? 'text-etat-erreur' : 'text-texte'">{{ summary.critical }}</div>
                    </div>
                    <div
                        class="min-w-0 rounded-carte border p-2.5"
                        :class="summary.warning > 0 ? 'border-etat-avert bg-alerte-fond' : 'carte'"
                    >
                        <div class="text-xs text-doux">Warning</div>
                        <div class="font-mono text-xl" :class="summary.warning > 0 ? 'text-etat-avert' : 'text-texte'">{{ summary.warning }}</div>
                    </div>
                </div>

                <section
                    class="flex min-w-0 flex-col gap-3 carte p-4"
                    aria-label="The dock"
                >
                    <div class="grid min-w-0 grid-cols-1 gap-3.5 sm:grid-cols-[repeat(2,minmax(0,1fr))] xl:grid-cols-[repeat(4,minmax(0,1fr))]">
                        <div v-for="item in vitals" :key="item.key" class="flex min-w-0 flex-col gap-1.5">
                            <span class="text-xs text-doux">{{ item.key }}</span>
                            <span
                                class="min-w-0 truncate font-mono text-[13px] tabular-nums"
                                :class="item.warn ? 'text-etat-avert' : 'text-texte'"
                            >{{ item.value }}</span>
                            <span
                                v-if="item.hasData"
                                class="block h-1.5 overflow-hidden rounded-full bg-texte/10"
                            >
                                <span
                                    class="block h-1.5"
                                    :style="{
                                        width: `${item.pct}%`,
                                        background: item.warn ? 'var(--etat-avert)' : 'var(--etat-ok)',
                                    }"
                                />
                            </span>
                            <span class="text-xs text-faible">{{ item.sub }}</span>
                        </div>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <div class="flex min-w-0 items-baseline gap-2.5">
                            <span class="text-xs text-doux">Memory weight by zone</span>
                            <span class="ml-auto text-xs text-faible">{{ formatMemMb(totalMem) }} total</span>
                        </div>
                        <div class="flex h-[22px] gap-0.5 overflow-hidden rounded-sm">
                            <div
                                v-for="item in groupWeights"
                                :key="item.group"
                                class="min-w-0"
                                :style="{ width: `${item.pct}%`, background: item.color }"
                                :title="`${item.label} · ${formatMemMb(item.mem)}`"
                            />
                        </div>
                        <div class="flex min-w-0 flex-wrap gap-3 text-xs text-doux">
                            <span
                                v-for="item in groupWeights"
                                :key="`l-${item.group}`"
                                class="inline-flex min-w-0 items-center gap-1.5"
                            >
                                <span class="h-2.5 w-2.5 rounded-sm" :style="{ background: item.color }" />
                                {{ item.label }} · {{ formatMemMb(item.mem) }}
                            </span>
                        </div>
                    </div>

                    <div class="hidden min-w-0 flex-col gap-3 border-t border-bord pt-3 md:flex">
                        <div class="flex min-w-0 flex-wrap items-center gap-2.5">
                            <h2 class="text-[15px] font-semibold text-texte">The dock</h2>
                            <span class="text-xs text-faible">one box = one service · height = memory used · hover for detail</span>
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
                    </div>
                </section>

                <section class="hidden min-w-0 md:block" aria-labelledby="tm">
                    <div class="flex min-w-0 flex-col gap-3 carte p-4">
                        <h2 id="tm" class="text-base font-semibold text-texte">Where memory goes</h2>
                        <MemoryTreemap :containers="containers" @select="openContainer" />
                    </div>
                </section>

                <section v-if="todo.length > 0" class="flex min-w-0 flex-col gap-2 md:hidden" aria-labelledby="todo-mobile">
                    <h2 id="todo-mobile" class="text-[15px] font-semibold text-texte">
                        To handle
                        <span class="font-mono text-[13px] font-normal text-doux">{{ todo.length }}</span>
                    </h2>
                    <Link
                        v-for="row in todo"
                        :key="row.id"
                        :href="showUrl(row.id)"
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

                <div class="hidden min-w-0 grid-cols-1 gap-3.5 md:grid lg:grid-cols-3">
                    <section class="flex min-w-0 flex-col gap-2" aria-labelledby="todo">
                        <h2 id="todo" class="text-base font-semibold text-texte">
                            To handle
                            <span class="font-mono text-[13px] font-normal text-doux">{{ todo.length }}</span>
                        </h2>
                        <p v-if="todo.length === 0" class="text-sm text-doux">Nothing to handle.</p>
                        <Link
                            v-for="row in todo"
                            :key="row.id"
                            :href="showUrl(row.id)"
                            class="grid min-w-0 grid-cols-[8px_minmax(0,1fr)] gap-x-2.5 gap-y-1 rounded-carte border px-3 py-2.5"
                            :class="TONE_PANEL[containerState(row.status).tone]"
                        >
                            <StateDot
                                :tone="containerState(row.status).tone"
                                :label="`Status: ${containerState(row.status).label}`"
                                class="mt-1.5"
                            />
                            <span class="text-[13.5px] font-medium text-texte">{{ row.alert_title || row.status }}</span>
                            <span class="col-start-2 truncate font-mono text-xs text-doux">{{ row.name }}</span>
                        </Link>
                    </section>

                    <section class="flex min-w-0 flex-col gap-2 carte p-4" aria-labelledby="heavy">
                        <h2 id="heavy" class="text-base font-semibold text-texte">Heaviest</h2>
                        <div
                            v-for="row in heaviest"
                            :key="row.id"
                            class="grid min-w-0 grid-cols-[minmax(0,1fr)_88px] items-center gap-x-2.5 gap-y-1"
                        >
                            <Link :href="showUrl(row.id)" class="truncate font-mono text-xs text-texte">{{ row.name }}</Link>
                            <span
                                class="text-right font-mono text-xs"
                                :style="{ color: memBarColor(row) }"
                            >{{ formatMemMb(row.mem_used_mb) }}</span>
                            <span class="col-span-full block h-[5px] overflow-hidden rounded-sm bg-texte/10">
                                <span
                                    class="block h-[5px]"
                                    :style="{
                                        width: `${Math.round((row.mem_used_mb / maxMem) * 100)}%`,
                                        background: memBarColor(row),
                                    }"
                                />
                            </span>
                        </div>
                    </section>

                    <section class="flex min-w-0 flex-col gap-2 carte p-4" aria-labelledby="cpu">
                        <h2 id="cpu" class="text-base font-semibold text-texte">Most active (CPU)</h2>
                        <div
                            v-for="row in busiest"
                            :key="row.id"
                            class="grid min-w-0 grid-cols-[minmax(0,1fr)_64px] items-center gap-x-2.5 gap-y-1"
                        >
                            <Link :href="showUrl(row.id)" class="truncate font-mono text-xs text-texte">{{ row.name }}</Link>
                            <span class="text-right font-mono text-xs text-texte">{{ formatCpuPercent(row.cpu_percent) }}</span>
                            <span class="col-span-full block h-[5px] overflow-hidden rounded-sm bg-texte/10">
                                <span
                                    class="block h-[5px] bg-info"
                                    :style="{ width: `${Math.round((row.cpu_percent / maxCpu) * 100)}%` }"
                                />
                            </span>
                        </div>
                        <p class="text-xs text-faible">
                            100% = one full core.
                            <template v-if="host.nproc"> This host has {{ host.nproc }}.</template>
                        </p>
                    </section>
                </div>
            </template>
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
