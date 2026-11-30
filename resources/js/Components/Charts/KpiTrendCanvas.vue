<script setup lang="ts">
// The ECharts part of KpiTrendChart, kept apart so the library is only
// downloaded when a chart is actually drawn (KpiTrendChart loads this file
// with defineAsyncComponent). Options come from the design system's `optionLigne`
// factory; the theme follows the shared Radiank theme state, so toggling
// light/dark re-themes the chart immediately.
import { computed, onMounted, onUnmounted, ref } from 'vue'
import type { EChartsOption } from 'echarts'
import { registerTheme, use } from 'echarts/core'
import { LineChart } from 'echarts/charts'
import { GridComponent, LegendComponent, MarkAreaComponent, MarkLineComponent, TooltipComponent } from 'echarts/components'
import { LegacyGridContainLabel } from 'echarts/features'
import { SVGRenderer } from 'echarts/renderers'
import VChart from 'vue-echarts'
import { JETONS } from '../../../theme/src/charte/jetons'
import { optionLigne } from '../../../theme/src/graphiques/ligne'
import { nomTheme, themeEcharts } from '../../../theme/src/graphiques/theme'
import { useThemeRadiank } from '../../../theme/src/vue/theme'
import {
    axisFormatter,
    axisTicks,
    formatKpiAxisDate,
    formatKpiDate,
    formatKpiValue,
    groupMilestones,
    markerTooltip,
    type KpiChartSeries,
    type KpiFormat,
    type MilestoneMarker,
} from '@/Types/kpiHistory'
import { searchUpdateEvents, type SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'

use([LineChart, GridComponent, LegendComponent, TooltipComponent, MarkAreaComponent, MarkLineComponent, LegacyGridContainLabel, SVGRenderer])
registerTheme(nomTheme('clair'), themeEcharts('clair'))
registerTheme(nomTheme('sombre'), themeEcharts('sombre'))

const props = defineProps<{
    series: KpiChartSeries[]
    format: KpiFormat
    /** Draw the curve in a tone instead of the series colour: 'neutral' (--doux, a rise that is not good news) or 'down' (danger, a fall). */
    tone?: 'neutral' | 'down'
    /** Google updates form their own family: a dotted start and a shaded duration. */
    searchUpdates?: readonly SearchUpdate[]
    /** Confirmed milestones: a vertical line at each date inside the range drawn. Absent or empty: nothing added. */
    milestones?: readonly SiteMilestone[]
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

const MAX_AXIS_LABELS = 4

const chart = ref<InstanceType<typeof VChart> | null>(null)

interface TooltipParam { seriesIndex?: number; dataIndex?: number; value?: unknown }

/**
 * Keeps the tooltip off the hovered point and off the y labels: above the highest
 * hovered point (below the lowest when there is no room above), on the side of the
 * point that has more room, never over the axis label column. Coordinates are
 * relative to the chart; `confine` still clamps it inside.
 */
function tooltipPosition(point: number[], params: unknown, _dom: unknown, _rect: unknown, size: { contentSize: number[]; viewSize: number[] }): number[] {
    const [tw = 0, th = 0] = size.contentSize
    const [vw = 0, vh = 0] = size.viewSize
    const gap = 14
    const items = (Array.isArray(params) ? params : [params]) as TooltipParam[]
    const ys = items
        .map((p) => (p.seriesIndex === undefined || p.dataIndex === undefined ? undefined : chart.value?.convertToPixel({ seriesIndex: p.seriesIndex }, [p.dataIndex, p.value as number])))
        .map((px) => (Array.isArray(px) ? px[1] : undefined))
        .filter((y): y is number => typeof y === 'number' && Number.isFinite(y))
    const top = ys.length ? Math.min(...ys) : (point[1] ?? 0)
    const bottom = ys.length ? Math.max(...ys) : (point[1] ?? 0)
    let y = top - th - gap
    if (y < 0) y = bottom + gap
    y = Math.min(y, vh - th)
    const px = point[0] ?? 0
    const x = px > vw / 2 ? px - tw - gap : px + gap
    const axisColumn = 48
    return [Math.min(vw - tw, Math.max(axisColumn, x)), Math.max(0, y)]
}

/** Preserve the milestone tooltip's date, scope, titles and remaining count in the DS event label. */
function milestoneLabel(marker: MilestoneMarker): string {
    const { titles, more } = markerTooltip(marker)
    return [
        `${formatKpiDate(marker.date)}${marker.isGlobal ? ' · All sites' : ''}`,
        ...titles,
        ...(more > 0 ? [`+${more} more`] : []),
    ].join(' · ')
}

// Read from the tokens of the current theme, like the rest of the option, so a theme switch re-colours it.
const toneColor = computed(() => {
    const jetons = JETONS[themeEffectif.value]
    return props.tone === 'neutral' ? jetons.doux : props.tone === 'down' ? jetons.danger : undefined
})

const option = computed<EChartsOption>(() => {
    const dates = [...new Set(props.series.flatMap((s) => s.points.map((p) => p.date)))].sort()
    const n = dates.length
    const currency = props.series[0]?.currency ?? null
    const longRange = n > 120

    const markers = n > 0 ? groupMilestones(props.milestones, dates[0]!, dates[n - 1]!) : []
    const updates = searchUpdateEvents(props.searchUpdates, dates)
    const base = optionLigne(
        {
            categories: dates,
            evenements: [
                ...updates,
                ...markers.map(m => ({ debut: m.date, libelle: milestoneLabel(m) })),
            ],
            libelleEvenements: updates.length ? 'Google updates and milestones' : 'Milestones',
            series: props.series.map((s) => {
                const byDate = new Map(s.points.map((p) => [p.date, p.value]))
                // A missing day is NaN: the factory turns it into a gap, bridged below.
                // The colour reaches the line, the hover dot and the tooltip chip; read from the tokens of the
                // current theme, like the rest of this option, so a theme switch re-colours it.
                return { nom: s.name, valeurs: dates.map((d) => byDate.get(d) ?? Number.NaN), couleur: toneColor.value }
            }),
            // Rolling totals on a scaled axis: a filled area would suggest a zero baseline.
            aire: false,
            // The card already lists each series (swatch, value, change): no second legend.
            legende: 'aucune',
        },
        {
            texte: text => dates.includes(text) ? formatKpiDate(text) : text,
            formater: (v) => formatKpiValue(v, props.format, currency),
            animer: !reducedMotion.value,
            jetons: JETONS[themeEffectif.value],
        },
    ) as Record<string, unknown>

    // The factory abbreviates French month names; dates here are English, so
    // the axis labels are set from the same date helpers as the tooltip.
    const step = Math.max(1, Math.ceil(n / MAX_AXIS_LABELS))
    const axisLabels = dates.map((d, i) => (i % step === 0 || i === n - 1 ? formatKpiAxisDate(d, longRange) : ''))
    const xAxis = base.xAxis as Record<string, unknown>
    const yAxis = base.yAxis as Record<string, unknown>

    // Round ticks chosen here, so the label format can be picked from the real
    // ticks: abbreviated (2.05K) while each tick reads differently, full (2,060) otherwise.
    const ticks = axisTicks(props.series.flatMap((s) => s.points.map((p) => p.value)))
    const yAxisOption: Record<string, unknown> = ticks
        ? { ...yAxis, min: ticks.min, max: ticks.max, interval: ticks.step, axisLabel: { ...(yAxis.axisLabel as Record<string, unknown>), formatter: axisFormatter(ticks) } }
        : { ...yAxis, scale: true }

    return {
        ...base,
        // Room on the right so the last date label is not cut by the edge.
        grid: { ...(base.grid as Record<string, unknown>), right: 28 },
        tooltip: { ...(base.tooltip as Record<string, unknown>), confine: true, position: tooltipPosition },
        xAxis: {
            ...xAxis,
            axisLabel: { ...(xAxis.axisLabel as Record<string, unknown>), formatter: (_v: string, i: number) => axisLabels[i] ?? '' },
        },
        yAxis: yAxisOption,
        series: (base.series as Record<string, unknown>[]).map((s) => ({
            ...s,
            connectNulls: true,
        })),
    } as EChartsOption
})
</script>

<template>
    <VChart
        ref="chart"
        class="h-full w-full"
        :option="option"
        :theme="nomTheme(themeEffectif)"
        :init-options="{ renderer: 'svg' }"
        :update-options="{ notMerge: true }"
        autoresize
    />
</template>
