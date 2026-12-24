<script setup lang="ts">
// The Docker services that serve the site, trouble first. Shown only when at least one is linked;
// the full list lives on the containers page of the server.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Carte } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { containerState } from '@/lib/state'
import { formatMemMb, type ContainerRow } from '@/Types/containers'

const props = defineProps<{
    containers: (ContainerRow & { server_id: number })[]
}>()

const MAX = 6

const RANK: Record<string, number> = { critical: 0, warning: 1, stale: 2, stopped: 3 }
const sorted = computed(() => [...props.containers].sort((a, b) => (RANK[a.status] ?? 4) - (RANK[b.status] ?? 4) || b.mem_used_mb - a.mem_used_mb))
const shown = computed(() => sorted.value.slice(0, MAX))
const more = computed(() => props.containers.length - shown.value.length)

// Health word from state.ts; the raw run state only when it adds something (not running, not already
// the label). The raw health value is never shown ("none" means no healthcheck).
function detail(row: ContainerRow): string {
    const label = containerState(row.status, row.state).label
    const run = row.state?.trim()
    const state = run && run !== 'running' && run.toLowerCase() !== label.toLowerCase() ? `${label}, ${run}` : label
    const used = formatMemMb(row.mem_used_mb)
    return `${state}, ${row.mem_limit_mb == null ? `${used}, no limit` : `${used} of ${formatMemMb(row.mem_limit_mb)}`}`
}
</script>

<template>
    <Carte v-if="shown.length" titre="Containers" class="min-w-0">
        <template #entete-droite><span class="text-[13px] font-normal tabular-nums text-[var(--doux)]">{{ containers.length }}</span></template>
        <ul class="m-0 grid list-none grid-cols-1 gap-x-8 p-0 md:grid-cols-2 xl:grid-cols-3">
            <li v-for="row in shown" :key="row.id" class="min-w-0">
                <Link :href="route('servers.containers.show', { server: row.server_id, container: row.id })" class="group flex min-h-11 items-start gap-3 py-2">
                    <StateDot :tone="containerState(row.status, row.state).tone" :label="`Status: ${containerState(row.status, row.state).label}`" class="mt-1.5" />
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm text-[var(--texte)] [overflow-wrap:anywhere] group-hover:underline">{{ row.name }}</span>
                        <span class="block text-xs text-[var(--doux)]">{{ detail(row) }}</span>
                    </span>
                </Link>
            </li>
        </ul>
        <p v-if="more > 0" class="m-0 mt-2 text-sm">
            <Link :href="route('servers.containers', shown[0]!.server_id)" class="lien-discret">{{ more }} more {{ more === 1 ? 'container' : 'containers' }}</Link>
        </p>
    </Carte>
</template>
