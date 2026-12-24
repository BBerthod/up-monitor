<script setup lang="ts">
// "Problems over time": critical, high and warning counts of each full run, side by side.
// Bars (not lines) because a run is a discrete event: the points between two runs mean nothing.
// The chart, its legend and its tooltip are drawn by RunsTrendCanvas, loaded on demand.
import { computed, defineAsyncComponent } from 'vue'
import { formatRunDate, type TrendPoint } from '@/Types/monitorReports'

const RunsTrendCanvas = defineAsyncComponent(() => import('./RunsTrendCanvas.vue'))

const props = defineProps<{
    trend: TrendPoint[]
}>()

const ready = computed(() => props.trend.length >= 2)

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
        <RunsTrendCanvas v-if="ready" :trend="trend" :label="ariaLabel" />
        <div v-else class="h-56 w-full">
            <div class="flex h-full items-center justify-center rounded-md border border-dashed border-border">
                <p class="text-sm text-text-muted">Not enough runs yet</p>
            </div>
        </div>
    </div>
</template>
