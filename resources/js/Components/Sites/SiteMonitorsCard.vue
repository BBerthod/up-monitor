<script setup lang="ts">
// Every monitor of the site, the ones that are down first, then the cache warming when the site has one.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Carte } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { TONE_TEXT, monitorState, uptimeTone } from '@/lib/state'
import { timeAgo } from '@/lib/format'
import type { Availability } from '@/Types/siteCockpit'

const props = defineProps<{ availability: Availability | null }>()

const RANK = { down: 0, up: 1, paused: 2 } as const
const monitors = computed(() => [...(props.availability?.monitors ?? [])].sort((a, b) => RANK[a.status] - RANK[b.status]))
const hitRatio = computed(() => {
    const ratio = props.availability?.warming?.hit_ratio
    return ratio == null ? null : `${Math.round(ratio * 100)}%`
})
// Colour only for a value that calls for a look.
const uptimeClass = (uptime: number | null) => {
    const tone = uptimeTone(uptime)
    return tone === 'ok' ? 'text-[var(--texte)]' : TONE_TEXT[tone]
}
</script>

<template>
    <Carte titre="Monitors" class="flex min-w-0 flex-col">
        <template #entete-droite><span class="text-[13px] font-normal text-[var(--doux)]">uptime, 30 d</span></template>

        <ul v-if="monitors.length" class="m-0 list-none divide-y divide-[var(--bord)] p-0">
            <li v-for="m in monitors" :key="m.id">
                <Link :href="route('monitors.show', m.id)" class="group flex min-h-11 items-start gap-3 py-2.5">
                    <StateDot :tone="monitorState(m.status).tone" :label="`Status: ${monitorState(m.status).label}`" class="mt-1.5" />
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm text-[var(--texte)] [overflow-wrap:anywhere] group-hover:underline">{{ m.name }}</span>
                        <span class="block text-xs text-[var(--doux)]">
                            <template v-if="m.status !== 'up'"><span class="font-medium" :class="TONE_TEXT[monitorState(m.status).tone]">{{ monitorState(m.status).label }}</span>, </template>{{ m.type.toUpperCase() }}<template v-if="m.status === 'up' && m.response_ms != null">, {{ m.response_ms }} ms</template>
                        </span>
                    </span>
                    <span class="shrink-0 text-sm font-medium tabular-nums" :class="uptimeClass(m.uptime_30d)">{{ m.uptime_30d == null ? '—' : `${m.uptime_30d.toFixed(2)}%` }}</span>
                </Link>
            </li>
        </ul>
        <p v-else class="text-sm text-[var(--doux)]">No monitor watches this site yet.</p>

        <p v-if="availability?.warming" class="mt-auto flex flex-wrap items-baseline justify-between gap-x-3 border-t border-[var(--bord)] pt-3 text-sm">
            <span class="text-[var(--doux)]">Pages served from cache<template v-if="availability.warming.last_run_at">, checked {{ timeAgo(availability.warming.last_run_at) }}</template></span>
            <span class="font-medium tabular-nums text-[var(--texte)]">{{ hitRatio ?? '—' }}</span>
        </p>
    </Carte>
</template>
