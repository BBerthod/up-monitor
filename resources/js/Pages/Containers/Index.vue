<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, EtatVide, ListeDeroulante, Puce } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import ContainersBand from '@/Components/Containers/ContainersBand.vue'
import HostVitalsStrip from '@/Components/Containers/HostVitalsStrip.vue'
import IsoDock from '@/Components/Containers/IsoDock.vue'
import MemoryTreemap from '@/Components/Containers/MemoryTreemap.vue'
import ContainerEventFeed from '@/Components/Containers/ContainerEventFeed.vue'
import ContainerTimeline24h from '@/Components/Containers/ContainerTimeline24h.vue'
import ContainerGuards from '@/Components/Containers/ContainerGuards.vue'
import ContainerList from '@/Components/Containers/ContainerList.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { ContainerEventRow, ContainerRow, ContainerSummary, HostVitals } from '@/Types/containers'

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
const subtitle = computed(() => {
    if (!props.server || summary.value.total === 0) return undefined
    return `${summary.value.total} service${summary.value.total === 1 ? '' : 's'} on ${props.server.name}`
})

function openContainer(id: number) {
    if (!props.server) return
    router.visit(route('servers.containers.show', { server: props.server.id, container: id }))
}

const serverOptions = computed(() =>
    props.servers.map((item) => ({ valeur: String(item.id), libelle: item.name })),
)

const selectedServer = computed({
    get: () => String(props.server?.id ?? ''),
    set: (value: string) => {
        const id = Number(value)
        if (!Number.isFinite(id)) return
        router.get(route('containers.index'), { server: id }, {
            preserveScroll: true,
        })
    },
})
</script>

<template>
    <Head title="Containers" />

    <div class="flex min-w-0 flex-col gap-5 overflow-x-clip">
        <PageHeader
            title="Containers"
            :subtitle="subtitle"
            section="Infrastructure"
            icon="server"
        >
            <template #actions>
                <div v-if="servers.length > 1" class="champ-page min-w-0 max-w-64 max-sm:max-w-none max-sm:flex-1 max-sm:[&_select]:min-h-11">
                    <ListeDeroulante
                        v-model="selectedServer"
                        libelle="Server"
                        libelle-integre
                        taille="s"
                        :options="serverOptions"
                    />
                </div>
                <Bouton
                    v-if="server"
                    :href="route('servers.containers', server.id)"
                >
                    Server view
                </Bouton>
            </template>
        </PageHeader>

        <div v-if="!hasServers" class="carte">
            <EtatVide
                titre="Install the containers agent"
                texte="No server is reporting containers yet. Install the agent on a host (infra/server-agent/README.md) and the first snapshot appears within two minutes."
            />
        </div>

        <div v-else-if="!hasSnapshot" class="carte">
            <EtatVide
                titre="No snapshot yet"
                texte="The containers agent reports every 60 seconds. Waiting for the first snapshot on this server."
            />
        </div>

        <div
            v-else
            class="flex min-w-0 flex-col gap-5 motion-reduce:transition-none"
            :class="{ 'opacity-80': isRefreshing }"
            :aria-busy="isRefreshing"
        >
            <ContainersBand v-if="server" :summary="summary" :containers="containers" :server-id="server.id" />
            <HostVitalsStrip :host="host" :summary="summary" />

            <div class="md:hidden">
                <div class="mb-2 flex min-w-0 items-baseline gap-2">
                    <h2 class="text-[15px] font-medium text-texte">All services</h2>
                    <span class="ml-auto text-xs text-doux">sorted by memory</span>
                </div>
                <ContainerList :containers="containers" @select="openContainer" />
            </div>

            <section
                class="hidden min-w-0 flex-col gap-3 carte p-4 md:flex"
                aria-labelledby="dock"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-2.5">
                    <h2 id="dock" class="text-[15px] font-medium text-texte">The dock</h2>
                    <span class="text-xs text-faible">one box = one service · height = memory used</span>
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
            </section>

            <div class="grid min-w-0 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
                <section class="flex min-w-0 flex-col gap-3 carte p-4" aria-labelledby="tm">
                    <h2 id="tm" class="text-base font-medium text-texte">Where memory goes</h2>
                    <MemoryTreemap :containers="containers" @select="openContainer" />
                </section>
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="feed">
                    <div class="flex min-w-0 items-baseline gap-2.5">
                        <h2 id="feed" class="text-base font-medium text-texte">Event feed</h2>
                        <span class="ml-auto text-xs text-faible">Last 7 days</span>
                    </div>
                    <ContainerEventFeed :events="feedEvents" />
                </section>
            </div>

            <div class="grid min-w-0 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="tl">
                    <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                        <h2 id="tl" class="text-base font-medium text-texte">The last 24 hours</h2>
                        <span class="text-[12.5px] text-faible">a deploy is never counted as a crash</span>
                    </div>
                    <ContainerTimeline24h :events="events" />
                </section>
                <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="guard">
                    <h2 id="guard" class="text-base font-medium text-texte">Guards</h2>
                    <ContainerGuards :summary="summary" />
                </section>
            </div>
        </div>
    </div>
</template>
