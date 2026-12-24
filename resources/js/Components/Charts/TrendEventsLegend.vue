<script setup lang="ts">
// What the shaded bands and the dated lines of the trend charts stand for, written once under the charts.
// On the charts themselves an event only carries a short label ("Google update", "Nov 11"): the full names
// do not fit above a curve a third of the page wide.
import { computed } from 'vue'
import { formatKpiDate, groupMilestones, markerTooltip } from '@/Types/kpiHistory'
import { searchUpdateStatus, type SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'

const props = defineProps<{
    /** First and last day of the period drawn (YYYY-MM-DD). */
    from: string
    to: string
    searchUpdates?: readonly SearchUpdate[]
    milestones?: readonly SiteMilestone[]
}>()

const updates = computed(() =>
    (props.searchUpdates ?? [])
        .filter((u) => u.started_at.slice(0, 10) <= props.to && (u.ended_at?.slice(0, 10) ?? props.to) >= props.from)
        .map((u) => ({
            key: `${u.name}-${u.started_at}`,
            dates: u.ended_at
                ? `${formatKpiDate(u.started_at.slice(0, 10))} to ${formatKpiDate(u.ended_at.slice(0, 10))}`
                : `Since ${formatKpiDate(u.started_at.slice(0, 10))}`,
            text: `Google ${u.name} (${u.kind}), ${searchUpdateStatus(u)}`,
        })),
)
const markers = computed(() =>
    groupMilestones(props.milestones, props.from, props.to).map((marker) => {
        const { titles, more } = markerTooltip(marker)
        return {
            key: marker.date,
            date: formatKpiDate(marker.date),
            text: [...titles, ...(more > 0 ? [`${more} more`] : [])].join('; '),
            isGlobal: marker.isGlobal,
        }
    }),
)
</script>

<template>
    <div v-if="updates.length || markers.length" class="border-t border-[var(--bord)] pt-4" data-testid="trend-events">
        <h3 class="m-0 text-sm font-medium text-[var(--texte)]">On the curves</h3>
        <ul class="m-0 mt-2 list-none space-y-1.5 p-0 text-sm">
            <li v-for="u in updates" :key="u.key" class="flex items-start gap-3">
                <span class="mt-1 h-3.5 w-3.5 shrink-0 rounded-sm border border-[var(--bord-champ)] bg-[var(--piste)]" aria-hidden="true" />
                <span class="min-w-0 [overflow-wrap:anywhere]"><span class="text-[var(--texte)]">{{ u.text }}</span> <span class="text-[var(--doux)]">{{ u.dates }}</span></span>
            </li>
            <li v-for="m in markers" :key="m.key" class="flex items-start gap-3">
                <span class="mt-1 flex h-3.5 w-3.5 shrink-0 justify-center" aria-hidden="true"><span class="h-full border-l border-[var(--doux)]" /></span>
                <span class="min-w-0 [overflow-wrap:anywhere]"><span class="text-[var(--texte)]">{{ m.text }}</span> <span class="text-[var(--doux)]">{{ m.date }}{{ m.isGlobal ? ', all sites' : '' }}</span></span>
            </li>
        </ul>
    </div>
</template>
