<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, EtatVide, Etiquette, Puce } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import ServerTabs from '@/Components/Servers/ServerTabs.vue'
import IsoDock from '@/Components/Containers/IsoDock.vue'
import ContainersBand from '@/Components/Containers/ContainersBand.vue'
import HostVitalsStrip from '@/Components/Containers/HostVitalsStrip.vue'
import MemoryTreemap from '@/Components/Containers/MemoryTreemap.vue'
import { GROUP_TINT } from '@/Components/Containers/groupTints'
import ContainerMosaic from '@/Components/Containers/ContainerMosaic.vue'
import ContainerList from '@/Components/Containers/ContainerList.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { containerState, etiquetteTon } from '@/lib/state'
import {
    CONTAINER_GROUP_LABELS,
    CONTAINER_GROUP_ORDER,
    formatCpuPercent,
    formatMemMb,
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

const isMosaic = computed(() => props.view === 'mosaic')
const hasSnapshot = computed(() => props.summary.captured_at != null || props.containers.length > 0)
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
        color: GROUP_TINT[group],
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
    return 'var(--doux)'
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
            :subtitle="`${summary.total} service${summary.total === 1 ? '' : 's'}`"
            section="Infrastructure"
            icon="server"
        />

        <ServerTabs
            :server-id="server.id"
            :current="isMosaic ? 'mosaic' : 'containers'"
        />

        <div v-if="!hasSnapshot" class="carte">
            <EtatVide
                titre="No snapshot yet"
                texte="The containers agent reports every 60 seconds. Waiting for the first snapshot on this server."
            />
        </div>

        <div
            v-else
            class="flex min-w-0 flex-col gap-4 motion-reduce:transition-none"
            :class="{ 'opacity-80': isRefreshing }"
            :aria-busy="isRefreshing"
        >
            <ContainersBand :summary="summary" :containers="containers" :server-id="server.id" />

            <template v-if="isMosaic">
                <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]">
                    <ContainerMosaic :containers="containers" @select="onMosaicSelect" />
                    <aside
                        v-if="selected"
                        class="hidden min-w-0 flex-col gap-3.5 self-start rounded-carte border p-4 lg:sticky lg:top-0 lg:flex"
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
                            <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ selected.health === 'none' ? 'no healthcheck' : selected.health }}</dd>
                            <dt v-if="selected.image" class="text-doux">Image</dt>
                            <dd v-if="selected.image" class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ selected.image }}</dd>
                        </dl>
                        <Bouton :href="showUrl(selected.id)" variante="primaire">View detail</Bouton>
                    </aside>
                </div>
            </template>

            <template v-else>
                <HostVitalsStrip :host="host" :summary="summary" />

                <section class="flex min-w-0 flex-col gap-3 carte p-4" aria-label="Memory by zone">
                    <div class="flex min-w-0 flex-col gap-1.5">
                        <div class="flex min-w-0 items-baseline gap-2.5">
                            <span class="text-xs text-doux">Memory weight by zone</span>
                            <span class="ml-auto text-xs text-faible">{{ formatMemMb(totalMem) }} total</span>
                        </div>
                        <div class="flex h-[22px] gap-0.5 overflow-hidden rounded-pastille">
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
                                <span class="h-2.5 w-2.5 rounded-pastille" :style="{ background: item.color }" />
                                {{ item.label }} · {{ formatMemMb(item.mem) }}
                            </span>
                        </div>
                    </div>

                    <div class="hidden min-w-0 flex-col gap-3 border-t border-bord pt-4 md:flex">
                        <div class="flex min-w-0 flex-wrap items-center gap-2.5">
                            <h2 class="text-[15px] font-medium text-texte">The dock</h2>
                            <span class="text-xs text-faible">one box = one service · height = memory used · hover for detail</span>
                            <div role="group" aria-label="Color by" class="ml-auto flex min-w-0 flex-wrap gap-1">
                                <Puce
                                    v-for="mode in colorModes"
                                    :key="mode.key"
                                    :presse="colorBy === mode.key"
                                    @click="colorBy = mode.key"
                                >
                                    {{ mode.label }}
                                </Puce>
                            </div>
                        </div>
                        <div class="min-w-0 overflow-x-clip">
                            <IsoDock :containers="containers" :color-by="colorBy" @select="openContainer" />
                        </div>
                    </div>
                </section>

                <section class="hidden min-w-0 md:block" aria-labelledby="tm">
                    <div class="flex min-w-0 flex-col gap-3 carte p-4">
                        <h2 id="tm" class="text-base font-medium text-texte">Where memory goes</h2>
                        <MemoryTreemap :containers="containers" @select="openContainer" />
                    </div>
                </section>

                <div class="md:hidden">
                    <div class="mb-2 flex min-w-0 items-baseline gap-2">
                        <h2 class="text-[15px] font-medium text-texte">All services</h2>
                        <span class="ml-auto text-xs text-doux">sorted by memory</span>
                    </div>
                    <ContainerList :containers="containers" @select="openContainer" />
                </div>

                <div class="hidden min-w-0 grid-cols-1 gap-4 md:grid lg:grid-cols-2">
                    <section class="flex min-w-0 flex-col gap-2 carte p-4" aria-labelledby="heavy">
                        <h2 id="heavy" class="text-base font-medium text-texte">Heaviest</h2>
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
                            <span class="col-span-full block h-[5px] overflow-hidden rounded-pastille bg-texte/10">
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
                        <h2 id="cpu" class="text-base font-medium text-texte">Most active (CPU)</h2>
                        <div
                            v-for="row in busiest"
                            :key="row.id"
                            class="grid min-w-0 grid-cols-[minmax(0,1fr)_64px] items-center gap-x-2.5 gap-y-1"
                        >
                            <Link :href="showUrl(row.id)" class="truncate font-mono text-xs text-texte">{{ row.name }}</Link>
                            <span class="text-right font-mono text-xs text-texte">{{ formatCpuPercent(row.cpu_percent) }}</span>
                            <span class="col-span-full block h-[5px] overflow-hidden rounded-pastille bg-texte/10">
                                <span
                                    class="block h-[5px] bg-[var(--teinte-ardoise)]"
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
