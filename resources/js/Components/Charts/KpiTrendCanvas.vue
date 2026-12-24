<script setup lang="ts">
// The drawing part of KpiTrendChart, drawn by the design system's SVG area chart. KpiTrendChart still loads
// this file with defineAsyncComponent, so the chart code is only downloaded when a chart is shown.
//
// Every point of GraphAire is a focusable target with its tooltip, so a long period is sampled to one day per
// 24 px of plot (maxBucketsForWidth): evenly spaced days, always the first and the last. Each point drawn is a
// real day with its real value; KpiTrendChart computes the latest value, the variation and the sums from every day.
// Events are placed in time, not on the nearest sampled point: a date is turned into a decimal index by linear
// interpolation between the two sampled days around it (datePosition). Google updates become bands (cut to the
// plotted days), confirmed milestones become vertical markers. They carry a short label; TrendEventsLegend, under the charts, names them in full.
// The value axis is scaled on the data (round ticks covering every value), not drawn from zero: the values are
// rolling totals, and an axis from zero would flatten the curve.
import { computed } from 'vue'
import { GraphAire } from '../../../theme/src/vue/graphiques'
import type { Donnee, Periode, Repere, Serie } from '../../../theme/src/vue/graphiques'
import {
    axisTicksCompact,
    datePosition,
    formatKpiAxisDate,
    formatKpiValue,
    groupMilestones,
    valueAxisFormatter,
    type KpiChartSeries,
    type KpiFormat,
    type MilestoneMarker,
} from '@/Types/kpiHistory'
import { searchUpdateEvents, searchUpdatePeriods, type SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'
import { CHART_TEXTS } from '@/lib/chartTexts'
import { maxBucketsForWidth } from '@/lib/chartBuckets'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'

const props = defineProps<{
    series: KpiChartSeries[]
    format: KpiFormat
    /** Draw the curve in a tone instead of the series colour: 'neutral' (--doux, a rise that is not good news) or 'down' (danger, a fall). */
    tone?: 'neutral' | 'down'
    /** Accessible summary of the chart, read in place of the generated one. */
    label: string
    /** Google updates overlapping the period: a shaded band, cut to the plotted days. */
    searchUpdates?: readonly SearchUpdate[]
    /** Confirmed milestones: a vertical marker at each date inside the plotted days. Absent or empty: nothing added. */
    milestones?: readonly SiteMilestone[]
}>()

const { el: chartBox, width: measuredWidth } = useMeasuredWidth(800)

/** Indexes of at most `max` evenly spaced items among `n`, first and last included. */
function sampleIndexes(n: number, max: number): number[] {
    if (n <= max) return Array.from({ length: n }, (_, i) => i)
    const step = (n - 1) / (max - 1)
    return [...new Set(Array.from({ length: max }, (_, i) => Math.round(i * step)))]
}

const dates = computed(() => [...new Set(props.series.flatMap((s) => s.points.map((p) => p.date)))].sort())

const toneColor = computed(() => (props.tone === 'neutral' ? 'var(--doux)' : props.tone === 'down' ? 'var(--danger)' : undefined))

const graphSeries = computed<Serie[]>(() =>
    props.series.map((s) => (toneColor.value ? { cle: s.key, nom: s.name, couleur: toneColor.value } : { cle: s.key, nom: s.name })),
)

const sampledDays = computed(() => sampleIndexes(dates.value.length, maxBucketsForWidth(measuredWidth.value)).map((i) => dates.value[i]!))

const donnees = computed<Donnee[]>(() => {
    const longRange = dates.value.length > 120
    // A day missing from a series stays null: the curve breaks there instead of inventing a value.
    const lookups = props.series.map((s) => new Map(s.points.map((p) => [p.date, p.value])))
    return sampledDays.value.map((date) => ({
        nom: formatKpiAxisDate(date, longRange),
        valeurs: Object.fromEntries(props.series.map((s, k) => [s.key, lookups[k]!.get(date) ?? null])),
    }))
})

/** Short label above the plot ("Nov 11"): the full names are listed once under the charts (TrendEventsLegend). */
const milestoneLabel = (marker: MilestoneMarker): string => formatKpiAxisDate(marker.date, false)

// Only the Google updates are bands (they last); a milestone is a single day, so a vertical marker.
const periodes = computed<Periode[]>(() => searchUpdatePeriods(searchUpdateEvents(props.searchUpdates, dates.value), sampledDays.value).map((p) => ({ ...p, libelle: 'Google update' })))

const reperes = computed<Repere[]>(() => {
    const all = dates.value
    if (all.length === 0) return []
    return groupMilestones(props.milestones, all[0]!, all[all.length - 1]!).flatMap((marker) => {
        const position = datePosition(sampledDays.value, marker.date)
        return position === undefined ? [] : [{ position, libelle: milestoneLabel(marker) }]
    })
})

// Round ticks covering every value of every series, read from all the days (not only the sampled ones).
const ticks = computed(() => axisTicksCompact(props.series.flatMap((s) => s.points.map((p) => p.value))))

// The same formatter labels the value axis and the tooltip: compact ("€1.2K", "12.5K") so the axis takes
// little room from the plot (the design system widens it for a long tick). A value outside the axis is drawn
// at its edge: the tooltip says so, instead of showing a figure the curve does not reach.
const formatValeur = computed(() => {
    const t = ticks.value
    const currency = props.series[0]?.currency ?? null
    const base = t ? valueAxisFormatter(t, props.format, currency) : (v: number) => formatKpiValue(v, props.format, currency)
    return (v: number): string => {
        const text = base(v)
        return t && (v < t.min - t.step * 1e-9 || v > t.max + t.step * 1e-9) ? `${text} (off the axis)` : text
    }
})
</script>

<template>
    <div :ref="(e) => (chartBox = e as HTMLElement | null)">
        <!-- KpiTrendChart lists every series with its value above the chart: the chart's own legend is off. -->
        <GraphAire
            :donnees="donnees"
            :series="graphSeries"
            :hauteur="198"
            :periodes="periodes"
            :reperes="reperes"
            :min-y="ticks?.min"
            :max-y="ticks?.max"
            :legende="false"
            :format-valeur="formatValeur"
            :libelle="label"
            :textes="CHART_TEXTS"
        />
    </div>
</template>
