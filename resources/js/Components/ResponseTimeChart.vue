<script setup lang="ts">
import { computed } from 'vue'
import { GraphAire } from '../../theme/src/vue/graphiques'
import type { Donnee, Periode, Serie } from '../../theme/src/vue/graphiques'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'
import { bucketPoints, downPeriods, ensureUniqueLabels, maxBucketsForWidth } from '@/lib/chartBuckets'
import { CHART_TEXTS } from '@/lib/chartTexts'

const props = defineProps<{
    chartData: Array<{
        date?: string
        avg_ms?: number
        min_ms?: number
        max_ms?: number
        uptime_percent?: number
        status?: 'up' | 'down'
        response_time_ms?: number
        checked_at?: string
    }>
    currentPeriod: string
    monitorId: number
}>()

const emit = defineEmits<{
    periodChange: [period: string]
}>()

const periods = ['6mo', '3mo', '1mo', '7d', '24h', '1h'] as const
const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

const COMPACT_W = 560
const { el: chartBox, width: measuredWidth } = useMeasuredWidth(800)
const chartHeight = computed(() => (measuredWidth.value < COMPACT_W ? 200 : 260))

interface NormalizedDataPoint {
    x: number
    y: number
    min_ms?: number
    max_ms?: number
    uptime_percent?: number
    date?: string
    status?: 'up' | 'down'
    checked_at?: string
    isAggregated: boolean
}

const normalizedData = computed<NormalizedDataPoint[]>(() => {
    if (!props.chartData || props.chartData.length === 0) return []

    const result: NormalizedDataPoint[] = []
    for (const item of props.chartData) {
        if (item.date !== undefined && item.avg_ms !== undefined) {
            result.push({
                x: new Date(item.date).getTime(),
                y: item.avg_ms,
                min_ms: item.min_ms,
                max_ms: item.max_ms,
                uptime_percent: item.uptime_percent,
                date: item.date,
                isAggregated: true,
            })
        } else if (item.checked_at !== undefined && item.response_time_ms !== undefined) {
            result.push({
                x: new Date(item.checked_at).getTime(),
                y: item.response_time_ms,
                min_ms: item.min_ms,
                max_ms: item.max_ms,
                status: item.status,
                checked_at: item.checked_at,
                // Over 7 days a point covers a slot of checks and carries its extremes.
                isAggregated: item.max_ms !== undefined,
            })
        }
    }
    return result.sort((a, b) => a.x - b.x)
})

const stats = computed(() => {
    if (normalizedData.value.length === 0) return { avg: 0, max: 0 }

    const values = normalizedData.value.map((d) => d.y)
    const avg = Math.round(values.reduce((a, b) => a + b, 0) / values.length)
    const max = Math.max(...normalizedData.value.map((d) => d.max_ms ?? d.y))

    return { avg, max }
})

function formatXLabel(date: Date): string {
    switch (props.currentPeriod) {
        case '6mo':
        case '3mo':
            return `${months[date.getMonth()]} '${String(date.getFullYear()).slice(-2)}`
        case '1mo':
            return `${months[date.getMonth()]} ${date.getDate()}`
        case '7d':
            return `${days[date.getDay()]} ${date.getDate()}`
        case '24h':
        case '1h':
            return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
        default:
            return `${months[date.getMonth()]} ${date.getDate()}`
    }
}

// Finer label used only when two buckets share the same coarse label.
function formatFineXLabel(date: Date): string {
    const hm = `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
    switch (props.currentPeriod) {
        case '6mo':
        case '3mo':
            return `${months[date.getMonth()]} ${date.getDate()}`
        case '7d':
            return `${days[date.getDay()]} ${date.getDate()} ${hm}`
        case '24h':
        case '1h':
            return `${hm}:${String(date.getSeconds()).padStart(2, '0')}`
        default:
            return `${months[date.getMonth()]} ${date.getDate()} ${hm}`
    }
}

// Every check is a focusable point of the chart: past one point per 24 px, consecutive checks are averaged.
const rawBuckets = computed(() =>
    bucketPoints(
        normalizedData.value.map((d) => ({
            timestamp: d.x,
            value: d.y,
            max: d.max_ms ?? d.y,
            down: d.status === 'down',
        })),
        maxBucketsForWidth(measuredWidth.value),
        (ts) => formatXLabel(new Date(ts)),
        (ts) => formatFineXLabel(new Date(ts)),
    ),
)

// A grouped last bucket is labelled at its END, so the last tick reads the time of the latest check instead of
// stepping back to the start of the bucket. Names stay unique (GraphAire looks data up by name).
const buckets = computed(() => {
    const list = rawBuckets.value
    const last = list[list.length - 1]
    if (!last || last.count <= 1) return list
    const others = new Set(list.slice(0, -1).map((bucket) => bucket.nom))
    const end = new Date(last.endTimestamp)
    const coarse = formatXLabel(end)
    const nom = others.has(coarse) ? formatFineXLabel(end) : coarse
    const names = ensureUniqueLabels([...list.slice(0, -1).map((bucket) => bucket.nom), nom])
    return list.map((bucket, index) => ({ ...bucket, nom: names[index]! }))
})

// Averaging flattens spikes: once points are grouped, the slowest check of each bucket is drawn too, as a thin
// line over the average's area.
const isGrouped = computed(() => buckets.value.some((bucket) => bucket.count > 1))

const isAveraged = computed(
    () => normalizedData.value.length > buckets.value.length || normalizedData.value.some((d) => d.isAggregated),
)

const donnees = computed<Donnee[]>(() =>
    buckets.value.map((bucket) => ({
        nom: bucket.nom,
        valeurs: isGrouped.value
            ? { response_time: bucket.value, response_time_max: bucket.max }
            : { response_time: bucket.value },
    })),
)

const series = computed<Serie[]>(() => {
    const list: Serie[] = [
        {
            cle: 'response_time',
            nom: isAveraged.value ? 'Response time (avg)' : 'Response time',
            couleur: 'var(--teinte-or)',
        },
    ]
    if (isGrouped.value) {
        list.push({ cle: 'response_time_max', nom: 'Response time (max)', couleur: 'var(--teinte-corail)', aire: false, epaisseur: 1.5 })
    }
    return list
})

// Consecutive down checks (or buckets containing a down check) render as shaded bands labelled "Down".
const periodes = computed<Periode[]>(() =>
    downPeriods(buckets.value).map((periode) => ({ ...periode, libelle: 'Down' })),
)

// Shared by the Y axis and the tooltip. From 1000 ms the value reads in seconds ("1.5 s"), shorter than
// "1500 ms": the axis takes less room from the plot.
function formatMs(value: number): string {
    if (Math.round(Math.abs(value)) >= 1000) {
        return `${Number((value / 1000).toFixed(1))} s`
    }
    if (Math.abs(value - Math.round(value)) < 1e-6 || Math.abs(value) >= 10) {
        return `${Math.round(value)} ms`
    }
    return `${Number(value.toFixed(1))} ms`
}

const ariaLabel = computed(() => {
    const data = normalizedData.value
    if (data.length === 0) return `Response time chart, period ${props.currentPeriod}: no data.`
    const min = Math.round(Math.min(...data.map((d) => d.min_ms ?? d.y)))
    const latest = Math.round(data[data.length - 1]!.y)
    const downs = data.filter((d) => d.status === 'down').length
    const failures = data.some((d) => d.isAggregated)
        ? `${downs === 1 ? 'interval' : 'intervals'} with failed checks`
        : `failed ${downs === 1 ? 'check' : 'checks'}`
    const downText = downs > 0 ? `, ${downs} ${failures}` : ''
    return `Response time chart, period ${props.currentPeriod}: ${data.length} points, average ${stats.value.avg} ms, minimum ${min} ms, maximum ${Math.round(stats.value.max)} ms, latest ${latest} ms${downText}.`
})
</script>

<template>
    <div class="glass p-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
            <SegmentedControl :options="[...periods]" :model-value="currentPeriod" @update:model-value="emit('periodChange', $event)" />

            <div class="flex items-center gap-3">
                <div v-if="normalizedData.length > 0" class="text-sm text-[var(--doux)]">
                    Avg: {{ stats.avg }}ms · Max: {{ stats.max }}ms
                </div>
                <slot name="actions" />
            </div>
        </div>

        <div :ref="(e) => (chartBox = e as HTMLElement | null)" class="response-time-graph relative">
            <GraphAire
                v-if="donnees.length > 0"
                :donnees="donnees"
                :series="series"
                :hauteur="chartHeight"
                :periodes="periodes"
                :min-y="0"
                :legende="isGrouped"
                :format-valeur="formatMs"
                :libelle="ariaLabel"
                :textes="CHART_TEXTS"
            />

            <div v-else class="flex items-center justify-center h-[300px] text-[var(--faible)]">
                No data available for this period
            </div>
        </div>
    </div>
</template>
