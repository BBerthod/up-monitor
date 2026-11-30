<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, Etiquette } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import ContainerCage from '@/Components/Containers/ContainerCage.vue'
import ContainerMemoryChart from '@/Components/Containers/ContainerMemoryChart.vue'
import ContainerTimeline24h from '@/Components/Containers/ContainerTimeline24h.vue'
import ContainerEventFeed from '@/Components/Containers/ContainerEventFeed.vue'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { TONE_CARD, TONE_PANEL, containerState, ruleState, etiquetteTon } from '@/lib/state'
import {
    CONTAINER_GROUP_LABELS,
    formatCpuPercent,
    formatMemMb,
    isContainerRunning,
    type ContainerEventRow,
    type ContainerHistoryPoint,
    type ContainerRow,
    type ContainerSiteRef,
} from '@/Types/containers'

type Period = '24h' | '7d' | '30d'

interface ContainerDetail extends ContainerRow {
    exit_code: number | null
    restart_count: number
    image_size_mb: number | null
    update_state: string | null
    container_id: string | null
}

interface RuleState {
    rule: string
    label: string
    when: string
    status: 'triggered' | 'ok'
    severity: string | null
}

const props = withDefaults(defineProps<{
    server: { id: number; name: string }
    sites: ContainerSiteRef[]
    container: ContainerDetail
    period: Period
    history: ContainerHistoryPoint[]
    events: ContainerEventRow[]
    rules: RuleState[]
    insights: TriageItemData[]
}>(), {
    sites: () => [],
    period: '7d',
    history: () => [],
    events: () => [],
    rules: () => [],
    insights: () => [],
})

const isRefreshing = ref(false)
const isLinkingSite = ref(false)
const { timeAgo } = useTimeAgo()

useRealtimeUpdates({
    serverId: props.server.id,
    onContainersReceived: ['server', 'container', 'events', 'rules', 'insights'],
    onInsightChanged: ['container', 'insights', 'rules'],
    onRefresh: () => {
        isRefreshing.value = true
        window.setTimeout(() => { isRefreshing.value = false }, 600)
    },
})

const periods: { label: string; value: Period }[] = [
    { label: '24h', value: '24h' },
    { label: '7d', value: '7d' },
    { label: '30d', value: '30d' },
]

const kindLabel = computed(() => {
    if (props.container.kind === 'swarm') return 'Swarm'
    if (props.container.kind === 'compose') return 'Compose'
    if (props.container.kind === 'standalone') return 'Standalone'
    return props.container.kind
})

function changeSite(event: Event) {
    const value = (event.target as HTMLSelectElement).value
    isLinkingSite.value = true
    router.patch(
        route('servers.containers.site', { server: props.server.id, container: props.container.id }),
        { site_id: value === '' ? null : Number(value) },
        { preserveScroll: true, onFinish: () => { isLinkingSite.value = false } },
    )
}

const replicaChip = computed(() => {
    const running = props.container.replicas_running
    const desired = props.container.replicas_desired
    if (running == null || desired == null) return null
    return `${running}/${desired} replica${desired === 1 ? '' : 's'}`
})

const chips = computed(() => {
    const items: string[] = [kindLabel.value]
    if (replicaChip.value) items.push(replicaChip.value)
    if (props.container.image_size_mb != null) items.push(`image ${formatMemMb(props.container.image_size_mb)}`)
    if (props.container.mem_limit_mb != null) items.push(`limit ${formatMemMb(props.container.mem_limit_mb)}`)
    else items.push('no memory limit')
    return items
})

const topInsight = computed(() => {
    const items = props.insights
    return items.find((item) => item.severity === 'critical')
        ?? items.find((item) => item.severity === 'warning')
        ?? items[0]
        ?? null
})

const explanation = computed(() => {
    if (topInsight.value?.display_title) return topInsight.value.display_title
    if (topInsight.value?.title) return topInsight.value.title
    if (props.container.alert_title) return props.container.alert_title
    if (props.container.status === 'stopped') return 'This container is stopped.'
    if (props.container.status === 'stale') return 'The last snapshot for this host is stale. Figures may be outdated.'
    if (props.container.recently_deployed) return 'This service is running. The last change was a redeploy, not a crash.'
    if (isContainerRunning(props.container)) return 'This service is running within its current limits.'
    return `State: ${props.container.state}.`
})

const status = computed(() => containerState(props.container.status))

const oomEvents = computed(() =>
    props.events.filter((event) => event.type === 'oom'),
)

const oomLast7d = computed(() => {
    const cutoff = Date.now() - 7 * 24 * 60 * 60 * 1000
    return oomEvents.value.filter((event) => new Date(event.occurred_at).getTime() >= cutoff)
})

const lastStop = computed(() => {
    const stops = props.events.filter((event) => event.type === 'oom' || event.type === 'crash')
    return stops[0] ?? null
})

const memFactSub = computed(() => {
    if (props.container.mem_limit_mb == null) return 'no memory limit'
    if (props.container.mem_ratio == null) return 'of the limit'
    return `${Math.round(props.container.mem_ratio * 100)}% of the limit`
})

const facts = computed(() => [
    {
        key: 'Memory',
        value: props.container.mem_limit_mb != null
            ? `${formatMemMb(props.container.mem_used_mb)} / ${formatMemMb(props.container.mem_limit_mb)}`
            : formatMemMb(props.container.mem_used_mb),
        sub: memFactSub.value,
        tone: (props.container.mem_ratio ?? 0) >= 0.8 || props.container.mem_limit_mb == null ? 'warn' : 'plain',
    },
    {
        key: 'OOM stops',
        value: String(oomLast7d.value.length),
        sub: 'in 7 days',
        tone: oomLast7d.value.length > 0 ? 'crit' : 'plain',
    },
    {
        key: 'Last stop',
        value: lastStop.value ? timeAgo(lastStop.value.occurred_at) : 'None',
        sub: lastStop.value
            ? `${lastStop.value.type}${lastStop.value.exit_code != null ? `, exit ${lastStop.value.exit_code}` : ''}`
            : 'no crash or OOM in 30 days',
        tone: 'plain',
    },
    {
        key: 'CPU',
        value: formatCpuPercent(props.container.cpu_percent),
        sub: 'at last snapshot',
        tone: 'plain',
    },
    {
        key: 'Running since',
        value: props.container.started_at ? timeAgo(props.container.started_at) : '—',
        sub: props.container.recently_deployed ? 'redeploy, not a crash' : props.container.state,
        tone: props.container.recently_deployed ? 'info' : 'plain',
    },
])

const chartTitle = computed(() => {
    if (props.period === '24h') return 'Memory against the limit, 24 hours'
    if (props.period === '30d') return 'Memory against the limit, 30 days'
    return 'Memory against the limit, 7 days'
})

function factClass(tone: string): string {
    if (tone === 'crit') return 'text-etat-erreur'
    if (tone === 'warn') return 'text-etat-avert'
    if (tone === 'info') return 'text-info'
    return 'text-texte'
}

function switchPeriod(value: Period) {
    if (value === props.period) return
    router.get(
        route('servers.containers.show', { server: props.server.id, container: props.container.id }),
        { period: value },
        { only: ['history', 'period'], preserveState: true, preserveScroll: true },
    )
}
</script>

<template>
    <Head :title="container.name" />

    <div class="flex min-w-0 flex-col gap-5 overflow-x-clip">
        <PageHeader
            :title="container.name"
            :description="`${server.name} · ${CONTAINER_GROUP_LABELS[container.group]}`"
            section="Infrastructure"
            icon="server"
        >
            <template #actions>
                <Bouton :href="route('servers.containers', server.id)" variante="discret">
                    Containers
                </Bouton>
            </template>
        </PageHeader>

        <p class="min-w-0 text-[13px] text-doux">
            <Link :href="route('servers.show', server.id)" class="text-doux hover:text-texte">{{ server.name }}</Link>
            <span> / </span>
            <Link :href="route('servers.containers', server.id)" class="text-doux hover:text-texte">Containers</Link>
            <span> / {{ CONTAINER_GROUP_LABELS[container.group] }}</span>
        </p>

        <section
            class="grid min-w-0 grid-cols-1 items-center gap-7 rounded-carte border p-5 md:grid-cols-[minmax(0,300px)_minmax(0,1fr)]"
            :class="[
                TONE_PANEL[status.tone],
                isRefreshing ? 'opacity-80' : '',
            ]"
        >
            <ContainerCage
                :mem-used-mb="container.mem_used_mb"
                :mem-limit-mb="container.mem_limit_mb"
                :status="container.status"
            />
            <div class="flex min-w-0 flex-col gap-2.5">
                <Etiquette
                    :ton="etiquetteTon(status.tone)"
                    point
                    class="self-start"
                >{{ container.alert_title ? `${status.label} · ${container.alert_title}` : status.label }}</Etiquette>
                <h2 class="m-0 break-all font-mono text-2xl font-medium text-texte">{{ container.name }}</h2>
                <p class="m-0 max-w-[62ch] text-[14.5px] leading-snug text-doux-sur-vert">{{ explanation }}</p>
                <div class="flex min-w-0 flex-wrap gap-2">
                    <span
                        v-for="chip in chips"
                        :key="chip"
                        class="rounded-sm bg-texte/5 px-2.5 py-0.5 text-[12.5px] text-doux"
                    >{{ chip }}</span>
                </div>
            </div>
        </section>

        <ContextualInsights
            :items="insights"
            :title="`Copilot — ${container.name}`"
            :storage-key="`ctx-insights.containers.${container.id}`"
            @changed="router.reload({ only: ['insights', 'rules', 'container'] })"
        />

        <div class="grid min-w-0 grid-cols-[repeat(2,minmax(0,1fr))] gap-3 md:grid-cols-[repeat(5,minmax(0,1fr))]">
            <div
                v-for="fact in facts"
                :key="fact.key"
                class="flex min-w-0 flex-col gap-1 carte px-3.5 py-3"
            >
                <span class="text-xs text-doux">{{ fact.key }}</span>
                <span class="font-mono text-lg" :class="factClass(fact.tone)">{{ fact.value }}</span>
                <span class="text-xs text-faible">{{ fact.sub }}</span>
            </div>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.65fr)_minmax(0,1fr)]">
            <section class="flex min-w-0 flex-col gap-2.5 overflow-x-clip carte p-4" aria-labelledby="mem">
                <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                    <h2 id="mem" class="text-base font-semibold text-texte">{{ chartTitle }}</h2>
                    <div role="group" aria-label="Period" class="ml-auto flex gap-1">
                        <button
                            v-for="item in periods"
                            :key="item.value"
                            type="button"
                            class="puce-tactile h-[26px] rounded-controle border px-2.5 text-xs"
                            :class="period === item.value
                                ? 'border-accent bg-accent-fond text-accent'
                                : 'border-bord bg-transparent text-doux'"
                            :aria-pressed="period === item.value"
                            @click="switchPeriod(item.value)"
                        >
                            {{ item.label }}
                        </button>
                    </div>
                </div>
                <ContainerMemoryChart
                    :history="history"
                    :events="events"
                    :limit-mb="container.mem_limit_mb"
                    :period="period"
                />
                <ContainerTimeline24h :events="events" />
            </section>

            <section class="flex min-w-0 flex-col gap-2 carte p-4" aria-labelledby="tline">
                <h2 id="tline" class="mb-2 text-base font-semibold text-texte">Timeline</h2>
                <ContainerEventFeed :events="events" />
            </section>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.65fr)_minmax(0,1fr)]">
            <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="rules">
                <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                    <h2 id="rules" class="text-base font-semibold text-texte">Alert rules for this service</h2>
                    <span class="ml-auto text-xs text-faible">a Swarm shutdown never alerts</span>
                </div>
                <div v-if="rules.length === 0" class="text-sm text-doux">No rules returned for this service.</div>
                <div class="grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-2">
                    <div
                        v-for="rule in rules"
                        :key="rule.rule"
                        class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-0.5 rounded-controle border px-3 py-2.5"
                        :class="TONE_CARD[ruleState(rule.status, rule.severity).tone]"
                    >
                        <span class="text-[13.5px] font-medium text-texte">{{ rule.label }}</span>
                        <Etiquette
                            :ton="etiquetteTon(ruleState(rule.status, rule.severity).tone)"
                            point
                        >{{ ruleState(rule.status, rule.severity).label }}</Etiquette>
                        <span class="col-span-full text-xs text-doux">{{ rule.when }}</span>
                    </div>
                </div>
            </section>

            <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="tech">
                <h2 id="tech" class="text-base font-semibold text-texte">Technical sheet</h2>
                <dl class="m-0 grid min-w-0 grid-cols-[auto_minmax(0,1fr)] gap-x-3.5 gap-y-2 text-[13px]">
                    <dt class="text-doux">Server</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ server.name }}</dd>
                    <dt class="text-doux">Type</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ kindLabel }}</dd>
                    <dt class="text-doux">Site</dt>
                    <dd class="m-0 flex min-w-0 flex-col items-end gap-1.5 text-right text-[13px]">
                        <Link
                            v-if="container.site"
                            :href="route('sites.show', container.site.id)"
                            class="inline-flex min-h-11 max-w-full items-center truncate text-texte underline hover:text-accent sm:min-h-0"
                        >{{ container.site.name || container.site.domain }}</Link>
                        <span v-else class="font-mono text-[12.5px] text-doux">none</span>
                        <span v-if="container.site && container.site_link_manual" class="text-xs text-doux">linked manually</span>
                        <select
                            class="h-11 w-full min-w-0 rounded-controle border border-bord bg-surface px-2.5 text-sm text-texte disabled:opacity-60 sm:h-9"
                            aria-label="Site served by this container"
                            :value="container.site?.id ?? ''"
                            :disabled="isLinkingSite"
                            @change="changeSite"
                        >
                            <option value="">No site (automatic)</option>
                            <option v-for="item in sites" :key="item.id" :value="item.id">
                                {{ item.name || item.domain }}
                            </option>
                        </select>
                        <span v-if="sites.length === 0" class="text-xs text-doux">No site is hosted on this server.</span>
                    </dd>
                    <dt v-if="replicaChip" class="text-doux">Replicas</dt>
                    <dd v-if="replicaChip" class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ replicaChip }}</dd>
                    <dt class="text-doux">Memory limit</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">
                        {{ container.mem_limit_mb != null ? formatMemMb(container.mem_limit_mb) : 'none' }}
                    </dd>
                    <dt class="text-doux">Image size</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">
                        {{ container.image_size_mb != null ? formatMemMb(container.image_size_mb) : '—' }}
                    </dd>
                    <dt class="text-doux">Update</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ container.update_state || '—' }}</dd>
                    <dt class="text-doux">Container id</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ container.container_id || '—' }}</dd>
                    <dt class="text-doux">Restarts</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ container.restart_count }}</dd>
                    <dt v-if="container.exit_code != null" class="text-doux">Exit code</dt>
                    <dd v-if="container.exit_code != null" class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ container.exit_code }}</dd>
                    <dt v-if="container.image" class="text-doux">Image</dt>
                    <dd v-if="container.image" class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ container.image }}</dd>
                </dl>
                <p class="m-0 rounded-controle bg-texte/5 px-3 py-2.5 text-[12.5px] leading-snug text-doux">
                    Never collected: environment variables, commands, mounts, secrets, labels outside Swarm and Compose.
                </p>
            </section>
        </div>
    </div>
</template>
