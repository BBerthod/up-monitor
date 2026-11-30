<script setup lang="ts">
// "Problems over time": critical, high and warning counts of each full run,
// stacked so the bar height is the total number of problems. Bars (not lines)
// because a run is a discrete event: the points between two runs mean nothing.
// ECharts is loaded on demand by RunsTrendCanvas.
import { computed, defineAsyncComponent } from 'vue'
import { formatRunDate, type TrendPoint } from '@/Types/monitorReports'

const RunsTrendCanvas = defineAsyncComponent(() => import('./RunsTrendCanvas.vue'))

const props = defineProps<{
    trend: TrendPoint[]
    days: number
}>()

const ready = computed(() => props.trend.length >= 2)

// Same colours as the bars: danger, alert, and a lighter warning tint.
const legend = [
    { key: 'crit', label: 'Critical', color: 'var(--danger)' },
    { key: 'high', label: 'High', color: 'var(--alerte)' },
    { key: 'warn', label: 'Warnings', color: 'color-mix(in srgb, var(--etat-avert) 55%, transparent)' },
]

const ariaLabel = computed(() => {
    const first = props.trend[0]
    const last = props.trend[props.trend.length - 1]
    if (!first || !last) return ''
    const total = (p: TrendPoint): number => p.counts.crit + p.counts.high + p.counts.warn
    return `Problems per run, ${props.trend.length} full runs from ${formatRunDate(first.run_at)} to ${formatRunDate(last.run_at)}. `
        + `First run: ${total(first)} problems. Latest run: ${last.counts.crit} critical, ${last.counts.high} high, ${last.counts.warn} warnings.`
})
</script>

<template>
    <div class="min-w-0">
        <ul v-if="ready" class="mb-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-secondary" aria-label="Chart legend">
            <li v-for="item in legend" :key="item.key" class="flex items-center gap-1.5">
                <span class="h-2 w-2 shrink-0 rounded-sm" :style="{ backgroundColor: item.color }" aria-hidden="true" />
                {{ item.label }}
            </li>
        </ul>

        <div class="h-56 w-full">
            <div v-if="ready" role="img" :aria-label="ariaLabel" class="h-full w-full">
                <RunsTrendCanvas :trend="trend" :days="days" />
            </div>
            <div v-else class="flex h-full items-center justify-center rounded-md border border-dashed border-border">
                <p class="text-sm text-text-muted">Not enough runs yet</p>
            </div>
        </div>
    </div>
</template>
