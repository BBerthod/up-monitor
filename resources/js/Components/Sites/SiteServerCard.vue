<script setup lang="ts">
// The machine behind the site: its resources against its own alert thresholds, and a few of its neighbours.
// The full list lives on the server page.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Carte } from '../../../theme/src/vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import { timeAgo } from '@/lib/format'
import type { InfrastructureData } from '@/Types/siteCockpit'

const props = defineProps<{
    server: { id: number; name: string } | null
    infra: InfrastructureData | null
}>()

const MAX_NEIGHBOURS = 5

const gauges = computed(() => {
    const metric = props.infra?.server_metric
    if (!metric) return []
    const t = props.infra?.thresholds
    return [
        { label: 'CPU', percent: metric.cpu, warning: t?.cpu_warning ?? 90, critical: t?.cpu_critical ?? 97 },
        { label: 'RAM', percent: metric.ram, warning: t?.ram_warning ?? 88, critical: t?.ram_critical ?? 95 },
        { label: 'Disk', percent: metric.disk, warning: t?.disk_warning ?? 85, critical: t?.disk_critical ?? 92 },
    ]
})
const measured = computed(() => {
    const metric = props.infra?.server_metric
    if (!metric) return ''
    return [
        metric.load_1 != null ? `Load ${metric.load_1.toFixed(2)}` : '',
        metric.captured_at ? `measured ${timeAgo(metric.captured_at)}` : '',
    ].filter(Boolean).join(', ')
})

const neighbours = computed(() => props.infra?.cohosted_sites ?? [])
const shownNeighbours = computed(() => neighbours.value.slice(0, MAX_NEIGHBOURS))
</script>

<template>
    <Carte titre="Server" class="flex min-w-0 flex-col">
        <template v-if="server" #entete-droite>
            <Link :href="route('servers.show', server.id)" class="lien-discret min-w-0 text-[13px] font-normal [overflow-wrap:anywhere]">{{ server.name }}</Link>
        </template>

        <p v-if="!server" class="m-0 text-sm text-[var(--doux)]">No server linked. Link one from Edit to see its load next to the site.</p>
        <template v-else>
            <div v-if="gauges.length" class="space-y-3">
                <MetricGauge v-for="g in gauges" :key="g.label" v-bind="g" />
                <p v-if="measured" class="m-0 text-xs text-[var(--doux)]">{{ measured }}</p>
            </div>
            <p v-else class="m-0 text-sm text-[var(--doux)]">No metrics received yet.</p>
        </template>

        <div v-if="server && neighbours.length" class="mt-4 border-t border-[var(--bord)] pt-4 text-sm leading-relaxed">
            <h3 class="m-0 font-medium text-[var(--texte)]">Also on this server</h3>
            <p class="m-0 mt-1 text-[var(--doux)] [overflow-wrap:anywhere]">
                <template v-for="(s, i) in shownNeighbours" :key="s.id"><Link :href="route('sites.show', s.id)" class="inline-block max-w-full hover:text-[var(--texte)] hover:underline">{{ s.name }}</Link>{{ i < shownNeighbours.length - 1 ? ', ' : '' }}</template><template v-if="neighbours.length > shownNeighbours.length"> and <Link :href="route('servers.show', server.id)" class="lien-discret">{{ neighbours.length - shownNeighbours.length }} more</Link></template>
            </p>
        </div>
    </Carte>
</template>
