<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Alerte, Bouton, Etiquette, ListeDeroulante, Puce } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import ContainerCage from '@/Components/Containers/ContainerCage.vue'
import ContainerMemoryChart from '@/Components/Containers/ContainerMemoryChart.vue'
import ContainerTimeline24h from '@/Components/Containers/ContainerTimeline24h.vue'
import ContainerEventFeed from '@/Components/Containers/ContainerEventFeed.vue'
import ContextualInsights from '@/Components/Triage/ContextualInsights.vue'
import type { TriageItemData } from '@/Components/Triage/ContextualInsights.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { TONE_CARD, TONE_DOT, TONE_PANEL, TONE_TEXT, containerState, ruleState, etiquetteTon } from '@/lib/state'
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

function changeSite(value: string) {
    isLinkingSite.value = true
    router.patch(
        route('servers.containers.site', { server: props.server.id, container: props.container.id }),
        { site_id: value === '' ? null : Number(value) },
        { preserveScroll: true, onFinish: () => { isLinkingSite.value = false } },
    )
}

const siteOptions = computed(() => [
    { valeur: '', libelle: 'No site (automatic)' },
    ...props.sites.map((item) => ({ valeur: String(item.id), libelle: item.name || item.domain })),
])

const linkedSite = computed({
    get: () => String(props.container.site?.id ?? ''),
    set: changeSite,
})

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

const STALE_MESSAGE = 'The last snapshot for this host is stale. Figures may be outdated.'

const explanation = computed(() => {
    if (topInsight.value?.display_title) return topInsight.value.display_title
    if (topInsight.value?.title) return topInsight.value.title
    if (props.container.alert_title) return props.container.alert_title
    if (props.container.status === 'stopped') return 'This container is stopped.'
    if (props.container.status === 'stale') return STALE_MESSAGE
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
            ? `${formatMemMb(props.container.mem_used_mb)} of ${formatMemMb(props.container.mem_limit_mb)}`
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
        key: 'Started',
        value: props.container.started_at ? timeAgo(props.container.started_at) : '—',
        sub: props.container.recently_deployed ? 'redeploy, not a crash' : props.container.state,
        tone: props.container.recently_deployed ? 'info' : 'plain',
    },
])

// What fired comes first; the others keep their order.
const sortedRules = computed(() => [...props.rules].sort((a, b) => Number(b.status === 'triggered') - Number(a.status === 'triggered')))

const chartTitle = computed(() => {
    if (props.period === '24h') return 'Memory against the limit, 24 hours'
    if (props.period === '30d') return 'Memory against the limit, 30 days'
    return 'Memory against the limit, 7 days'
})

function factClass(tone: string): string {
    if (tone === 'crit') return 'text-danger'
    if (tone === 'warn') return 'text-alerte'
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
            :subtitle="`${CONTAINER_GROUP_LABELS[container.group]} on ${server.name}`"
            section="Infrastructure"
            icon="server"
        >
            <template #actions>
                <Bouton :href="route('servers.containers', server.id)">All containers</Bouton>
            </template>
        </PageHeader>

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
                <p class="m-0 flex items-center gap-2 text-sm font-medium" :class="TONE_TEXT[status.tone]">
                    <span class="h-2 w-2 shrink-0 rounded-full" :class="TONE_DOT[status.tone]" aria-hidden="true" />{{ status.label }}
                </p>
                <Alerte v-if="explanation === STALE_MESSAGE" ton="alerte">{{ explanation }}</Alerte>
                <h2 v-else class="m-0 max-w-[40ch] text-xl font-medium leading-snug text-texte [overflow-wrap:anywhere] sm:text-2xl">{{ explanation }}</h2>
                <div class="flex min-w-0 flex-wrap gap-2">
                    <span
                        v-for="chip in chips"
                        :key="chip"
                        class="rounded-pastille bg-texte/5 px-2.5 py-0.5 text-[12.5px] text-doux"
                    >{{ chip }}</span>
                </div>
            </div>
        </section>

        <ContextualInsights
            :items="insights"
            :storage-key="`ctx-insights.containers.${container.id}`"
            @changed="router.reload({ only: ['insights', 'rules', 'container'] })"
        />

        <dl class="m-0 grid min-w-0 grid-cols-2 gap-x-6 gap-y-5 carte p-4 sm:grid-cols-3 sm:p-5 xl:grid-cols-5">
            <div
                v-for="fact in facts"
                :key="fact.key"
                class="min-w-0"
                :class="fact.key === 'Memory' ? 'max-sm:col-span-2' : ''"
            >
                <dt class="text-sm text-doux">{{ fact.key }}</dt>
                <dd class="m-0">
                    <span class="block text-lg font-medium tabular-nums" :class="factClass(fact.tone)">{{ fact.value }}</span>
                    <span class="block text-xs text-doux">{{ fact.sub }}</span>
                </dd>
            </div>
        </dl>

        <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.65fr)_minmax(0,1fr)]">
            <section class="flex min-w-0 flex-col gap-2.5 overflow-x-clip carte p-4" aria-labelledby="mem">
                <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                    <h2 id="mem" class="text-base font-medium text-texte">{{ chartTitle }}</h2>
                    <div role="group" aria-label="Period" class="ml-auto flex gap-1">
                        <Puce
                            v-for="item in periods"
                            :key="item.value"
                            :presse="period === item.value"
                            @click="switchPeriod(item.value)"
                        >
                            {{ item.label }}
                        </Puce>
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
                <h2 id="tline" class="mb-2 text-base font-medium text-texte">Timeline</h2>
                <ContainerEventFeed :events="events" />
            </section>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.65fr)_minmax(0,1fr)]">
            <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="rules">
                <div class="flex min-w-0 flex-wrap items-baseline gap-2.5">
                    <h2 id="rules" class="text-base font-medium text-texte">Alert rules for this service</h2>
                    <span class="ml-auto text-xs text-faible">a Swarm shutdown never alerts</span>
                </div>
                <div v-if="rules.length === 0" class="text-sm text-doux">No rules returned for this service.</div>
                <div class="grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-2">
                    <div
                        v-for="rule in sortedRules"
                        :key="rule.rule"
                        class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-0.5 rounded-controle border px-3 py-2.5"
                        :class="TONE_CARD[ruleState(rule.status, rule.severity).tone]"
                    >
                        <span class="text-[13.5px] font-medium text-texte">{{ rule.label }}</span>
                        <Etiquette
                            v-if="rule.status === 'triggered'"
                            :ton="etiquetteTon(ruleState(rule.status, rule.severity).tone)"
                            point
                        >{{ ruleState(rule.status, rule.severity).label }}</Etiquette>
                        <span v-else class="text-[13px] text-doux">{{ ruleState(rule.status, rule.severity).label }}</span>
                        <span class="col-span-full text-xs text-doux">{{ rule.when }}</span>
                    </div>
                </div>
            </section>

            <section class="flex min-w-0 flex-col gap-2.5 carte p-4" aria-labelledby="tech">
                <h2 id="tech" class="text-base font-medium text-texte">Technical sheet</h2>
                <dl class="m-0 grid min-w-0 grid-cols-[auto_minmax(0,1fr)] gap-x-3.5 gap-y-2 text-[13px]">
                    <dt class="text-doux">Server</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte"><Link :href="route('servers.show', server.id)" class="underline underline-offset-2 hover:text-accent">{{ server.name }}</Link></dd>
                    <dt class="text-doux">Type</dt>
                    <dd class="m-0 truncate text-right font-mono text-[12.5px] text-texte">{{ kindLabel }}</dd>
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
                    <dd v-if="container.image" class="m-0 text-right font-mono text-[12.5px] text-texte [overflow-wrap:anywhere]">{{ container.image }}</dd>
                </dl>
                <div class="flex min-w-0 flex-col gap-1.5">
                    <ListeDeroulante
                        v-model="linkedSite"
                        libelle="Site"
                        :options="siteOptions"
                        :desactive="isLinkingSite"
                    />
                    <Link
                        v-if="container.site"
                        :href="route('sites.show', container.site.id)"
                        class="inline-flex min-h-11 max-w-full items-center truncate text-[13px] text-texte underline hover:text-accent sm:min-h-0"
                    >Open the site page</Link>
                    <span v-if="container.site && container.site_link_manual" class="text-xs text-doux">linked manually</span>
                    <span v-if="sites.length === 0" class="text-xs text-doux">No site is hosted on this server.</span>
                </div>
                <p class="m-0 rounded-controle bg-texte/5 px-3 py-2.5 text-[12.5px] leading-snug text-doux">
                    Never collected: environment variables, commands, mounts, secrets, labels outside Swarm and Compose.
                </p>
            </section>
        </div>
    </div>
</template>
