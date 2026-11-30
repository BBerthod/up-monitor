<script setup lang="ts">
// The ECharts part of RunsTrendChart, kept apart so the library is only
// downloaded when a chart is actually drawn (RunsTrendChart loads this file
// with defineAsyncComponent). Stacked bars come from the design system's
// `optionBarres` factory; the theme follows the shared Radiank theme state.
import { computed, onMounted, onUnmounted, ref } from 'vue'
import type { EChartsOption } from 'echarts'
import { registerTheme, use } from 'echarts/core'
import { BarChart } from 'echarts/charts'
import { GridComponent, TooltipComponent } from 'echarts/components'
import { LegacyGridContainLabel } from 'echarts/features'
import { SVGRenderer } from 'echarts/renderers'
import VChart from 'vue-echarts'
import { JETONS } from '../../../theme/src/charte/jetons'
import { optionBarres } from '../../../theme/src/graphiques/barres'
import { avecAlpha } from '../../../theme/src/graphiques/outils'
import { nomTheme, themeEcharts } from '../../../theme/src/graphiques/theme'
import { useThemeRadiank } from '../../../theme/src/vue/theme'
import { formatRunDate, formatRunDay, runMonthYear, type TrendPoint } from '@/Types/monitorReports'

use([BarChart, GridComponent, TooltipComponent, LegacyGridContainLabel, SVGRenderer])
registerTheme(nomTheme('clair'), themeEcharts('clair'))
registerTheme(nomTheme('sombre'), themeEcharts('sombre'))

const props = defineProps<{
    trend: TrendPoint[]
    /** Length of the period shown, in days: a long period labels months instead of days. */
    days: number
}>()

const { themeEffectif } = useThemeRadiank()

// No entry animation when the user asks for less motion.
const reducedMotion = ref(false)
let query: MediaQueryList | null = null
const onMotionChange = (e: MediaQueryListEvent) => { reducedMotion.value = e.matches }

onMounted(() => {
    query = window.matchMedia('(prefers-reduced-motion: reduce)')
    reducedMotion.value = query.matches
    query.addEventListener('change', onMotionChange)
})
onUnmounted(() => query?.removeEventListener('change', onMotionChange))

const MAX_AXIS_LABELS = 5
const integer = new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 })

const option = computed<EChartsOption>(() => {
    const j = JETONS[themeEffectif.value]
    const points = props.trend
    const n = points.length
    const longRange = props.days > 90

    const base = optionBarres(
        {
            // Full date and time: this is what the tooltip header shows.
            categories: points.map((p) => formatRunDate(p.run_at)),
            mode: 'empile',
            // The card draws its own legend above the chart.
            legende: 'aucune',
            series: [
                { nom: 'Critical', valeurs: points.map((p) => p.counts.crit), couleur: j.danger },
                { nom: 'High', valeurs: points.map((p) => p.counts.high), couleur: j.alerte },
                // Same hue family as High in dark mode: the lighter fill keeps the two apart.
                { nom: 'Warnings', valeurs: points.map((p) => p.counts.warn), couleur: avecAlpha(j.etatAvert, 0.55) },
            ],
        },
        {
            formater: (v) => integer.format(v),
            animer: !reducedMotion.value,
            jetons: j,
        },
    ) as Record<string, unknown>

    // Long range: each month is named once, under its first bar. Otherwise a few evenly spaced days.
    const step = Math.max(1, Math.ceil(n / MAX_AXIS_LABELS))
    const axisLabels = points.map((p, i) => {
        if (longRange) {
            const label = runMonthYear(p.run_at)
            return i === 0 || label !== runMonthYear(points[i - 1]!.run_at) ? label : ''
        }
        return i % step === 0 || i === n - 1 ? formatRunDay(p.run_at) : ''
    })
    const xAxis = base.xAxis as Record<string, unknown>
    const yAxis = base.yAxis as Record<string, unknown>

    return {
        ...base,
        // Room on the right so the last date label is not cut by the edge.
        grid: { ...(base.grid as Record<string, unknown>), right: 24 },
        xAxis: {
            ...xAxis,
            axisLabel: { ...(xAxis.axisLabel as Record<string, unknown>), formatter: (_v: string, i: number) => axisLabels[i] ?? '' },
        },
        // Counts of problems: whole numbers, from zero.
        yAxis: { ...yAxis, min: 0, minInterval: 1 },
    } as EChartsOption
})
</script>

<template>
    <VChart
        class="h-full w-full"
        :option="option"
        :theme="nomTheme(themeEffectif)"
        :init-options="{ renderer: 'svg' }"
        :update-options="{ notMerge: true }"
        autoresize
    />
</template>
