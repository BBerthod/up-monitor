<script setup lang="ts">
import { computed } from 'vue'
import { GraphAire } from '../../theme/src/vue/graphiques'
import type { Donnee, Serie } from '../../theme/src/vue/graphiques'
import { formatMonthDay } from '@/lib/format'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'
import { bucketPoints, maxBucketsForWidth } from '@/lib/chartBuckets'
import { CHART_TEXTS } from '@/lib/chartTexts'

interface ChartPoint {
    date: string
    hit_ratio: number
    avg_ms: number
}

const props = defineProps<{
    chartData: ChartPoint[]
}>()

const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const { el: chartBox, width: measuredWidth } = useMeasuredWidth(800)

function formatDateLabel(ts: number): string {
    const date = new Date(ts)
    return `${months[date.getMonth()]} ${date.getDate()}`
}

function formatFineDateLabel(ts: number): string {
    const date = new Date(ts)
    return `${formatDateLabel(ts)} ${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
}

// Every run is a focusable point of the chart: past one point per 24 px, consecutive runs are averaged.
const buckets = computed(() =>
    bucketPoints(
        props.chartData.map((d) => ({
            timestamp: new Date(d.date).getTime(),
            value: d.hit_ratio,
        })),
        maxBucketsForWidth(measuredWidth.value),
        formatDateLabel,
        formatFineDateLabel,
    ),
)

const isBucketed = computed(() => props.chartData.length > buckets.value.length)

const donnees = computed<Donnee[]>(() =>
    buckets.value.map((bucket) => ({
        nom: bucket.nom,
        valeurs: { hit_ratio: bucket.value },
    })),
)

// Sage green from the categorical palette fits cache hit ratio (higher % = healthier cache efficiency).
const series = computed<Serie[]>(() => [
    {
        cle: 'hit_ratio',
        nom: isBucketed.value ? 'Hit ratio (avg)' : 'Hit ratio',
        couleur: 'var(--teinte-sauge)',
    },
])

function formatPercent(value: number): string {
    return `${Number(value.toFixed(1))}%`
}

const ariaLabel = computed(() => {
    const data = props.chartData
    if (data.length === 0) return 'Cache hit ratio chart: no data.'
    const ratios = data.map((d) => d.hit_ratio)
    return `Cache hit ratio chart from ${formatMonthDay(data[0]!.date)} to ${formatMonthDay(data[data.length - 1]!.date)}: ${data.length} run${data.length === 1 ? '' : 's'}, latest ${data[data.length - 1]!.hit_ratio}%, minimum ${Math.min(...ratios)}%, maximum ${Math.max(...ratios)}%.`
})
</script>

<template>
    <div :ref="(e) => (chartBox = e as HTMLElement | null)" class="relative">
        <div
            v-if="chartData.length === 0"
            class="flex items-center justify-center h-[200px] text-[var(--faible)] text-sm"
        >
            No warming data yet
        </div>

        <GraphAire
            v-else
            :donnees="donnees"
            :series="series"
            :hauteur="200"
            :min-y="0"
            :max-y="100"
            :legende="false"
            :format-valeur="formatPercent"
            :libelle="ariaLabel"
            :textes="CHART_TEXTS"
        />
    </div>
</template>
