<script setup lang="ts">
import { computed } from 'vue'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import type { ContainerEventRow } from '@/Types/containers'

const props = defineProps<{
    events: ContainerEventRow[]
}>()

const { timeAgo } = useTimeAgo()
const WINDOW_MS = 10 * 60 * 1000

type FeedItem =
    | { kind: 'event'; event: ContainerEventRow }
    | { kind: 'deploys'; events: ContainerEventRow[]; occurred_at: string }

const items = computed<FeedItem[]>(() => {
    const sorted = [...props.events].sort(
        (a, b) => new Date(b.occurred_at).getTime() - new Date(a.occurred_at).getTime(),
    )
    const used = new Set<number>()
    const out: FeedItem[] = []
    for (const event of sorted) {
        if (used.has(event.id)) continue
        if (event.type === 'deploy') {
            const t = new Date(event.occurred_at).getTime()
            const cluster = [event]
            used.add(event.id)
            for (const other of sorted) {
                if (used.has(other.id) || other.type !== 'deploy') continue
                if (Math.abs(t - new Date(other.occurred_at).getTime()) <= WINDOW_MS) {
                    cluster.push(other)
                    used.add(other.id)
                }
            }
            if (cluster.length > 1) {
                out.push({ kind: 'deploys', events: cluster, occurred_at: event.occurred_at })
            } else {
                out.push({ kind: 'event', event })
            }
        } else {
            used.add(event.id)
            out.push({ kind: 'event', event })
        }
    }
    return out
})

function titleOf(type: string, exitCode: number | null): string {
    if (type === 'oom') return exitCode != null ? `Killed by memory (OOM, ${exitCode})` : 'Killed by memory (OOM)'
    if (type === 'crash') return exitCode != null ? `Crash (exit ${exitCode})` : 'Crash'
    if (type === 'deploy') return 'Redeployed'
    if (type === 'rollback') return 'Rollback'
    if (type === 'restart') return 'Restarted'
    if (type === 'unhealthy') return 'Unhealthy'
    if (type === 'recovered') return 'Recovered'
    return type
}

function toneOf(type: string): string {
    if (type === 'oom' || type === 'crash') return 'var(--etat-erreur)'
    if (type === 'unhealthy') return 'var(--etat-avert)'
    if (type === 'recovered') return 'var(--etat-ok)'
    if (type === 'deploy' || type === 'rollback' || type === 'restart') return 'var(--info)'
    return 'var(--faible)'
}

function isSquare(type: string): boolean {
    return type === 'deploy' || type === 'rollback' || type === 'restart'
}

function whoOf(event: ContainerEventRow): string {
    return event.project ? `${event.project} / ${event.container_name}` : event.container_name
}

function deployWho(cluster: ContainerEventRow[]): string {
    const names = cluster.map((event) => event.container_name)
    if (names.length <= 3) return names.join(', ')
    return `${names.slice(0, 3).join(', ')} and ${names.length - 3} others`
}
</script>

<template>
    <ol class="m-0 flex list-none flex-col p-0">
        <li
            v-for="item in items"
            :key="item.kind === 'event' ? `e-${item.event.id}` : `d-${item.events.map((e) => e.id).join('-')}`"
            class="grid grid-cols-[70px_12px_minmax(0,1fr)] gap-2.5 border-t border-bord py-2.5 first:border-t-0"
        >
            <template v-if="item.kind === 'event'">
                <span class="pt-0.5 font-mono text-xs text-doux">{{ timeAgo(item.event.occurred_at) }}</span>
                <span
                    class="mt-1 h-2.5 w-2.5"
                    :class="isSquare(item.event.type) ? 'rounded-pastille' : 'rounded-full'"
                    :style="{ background: toneOf(item.event.type) }"
                />
                <span class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-[13.5px] font-medium text-texte">{{ titleOf(item.event.type, item.event.exit_code) }}</span>
                    <span class="font-mono text-xs text-doux [overflow-wrap:anywhere]">{{ whoOf(item.event) }}</span>
                </span>
            </template>
            <template v-else>
                <span class="pt-0.5 font-mono text-xs text-doux">{{ timeAgo(item.occurred_at) }}</span>
                <span class="mt-1 h-2.5 w-2.5 rounded-pastille" style="background: var(--info)" />
                <span class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-[13.5px] font-medium text-texte">{{ item.events.length }} services redeployed</span>
                    <span class="font-mono text-xs text-doux [overflow-wrap:anywhere]">{{ deployWho(item.events) }}</span>
                </span>
            </template>
        </li>
        <li v-if="items.length === 0" class="py-2 text-sm text-doux">No events in this window.</li>
    </ol>
</template>
