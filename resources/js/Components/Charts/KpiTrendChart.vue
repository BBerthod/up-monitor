<script setup lang="ts">
// One trend chart of the site page: a title, the source(s) in plain words, the
// latest value and the first-to-last variation of each series (with its
// reference), and a line chart. The values are rolling totals (see
// Types/kpiHistory.ts), so the caption says so and nothing is ever summed.
// The chart is drawn by KpiTrendCanvas, loaded on demand.
import { computed, defineAsyncComponent, ref, useId } from 'vue'
import {
    changeReference,
    formatChange,
    formatKpiDelta,
    formatKpiValue,
    hasTrend,
    isLowEngagement,
    seriesStats,
    sumPoints,
    type KpiChartSeries,
    type KpiFormat,
} from '@/Types/kpiHistory'
import type { SearchUpdate } from '@/Types/searchUpdates'
import type { SiteMilestone } from '@/Types/milestones'
import { couleur } from '../../../theme/src/graphiques'

const KpiTrendCanvas = defineAsyncComponent(() => import('./KpiTrendCanvas.vue'))

const props = defineProps<{
    series: KpiChartSeries[]
    format: KpiFormat
    label: string
    /** "Rolling 28-day totals" */
    note: string
    /** "Search Console", "AdSense + Amazon Associates" */
    sources: string
    /** Length of the period shown, in days (reference of the variation, accessible summary). */
    days: number
    /** "Users" only: latest engagement rate in % (0 to 100), null/absent when unknown. */
    engagement?: number | null
    /** Another chart of the card shows an engagement line: keep room for it (side by side, from lg) so the charts start level. */
    reserveEngagement?: boolean
    /** Google ranking updates overlapping the displayed period: drawn as shaded bands, cut to the days plotted. */
    searchUpdates?: SearchUpdate[]
    /** Confirmed milestones only (the parent filters): a vertical marker at each date inside the days plotted. */
    milestones?: SiteMilestone[]
    /** Daily values, not rolling totals: the header shows their sum, with no first-to-last variation. */
    daily?: boolean
}>()

const titleId = useId()

// Series with fewer than 2 points cannot draw a line: they are ignored here too.
const drawn = computed(() => props.series.filter((s) => s.points.length >= 2))
const ready = computed(() => hasTrend(drawn.value))
const single = computed(() => drawn.value.length === 1)

interface Row {
    key: string
    name: string
    swatch: string
    latest: string
    change: number | null
    changeText: string
    /** "vs 90 days ago" */
    reference: string
    /** Daily series only: what the value is ("in this period"). */
    note: string
    direction: string
    color: string
}

const rows = computed<Row[]>(() =>
    drawn.value.map((s, i) => {
        if (props.daily) {
            return {
                key: s.key,
                name: s.name,
                swatch: couleur(undefined, i),
                latest: formatKpiValue(sumPoints(s.points), props.format, s.currency),
                change: null,
                changeText: '',
                reference: '',
                note: 'in this period',
                direction: '',
                color: 'var(--faible)',
            }
        }
        const { latest, change: pct, delta } = seriesStats(s.points)
        // Signed variation: a percentage, or a value when the base is too low for a percentage to mean anything.
        const change = pct ?? delta
        return {
            key: s.key,
            name: s.name,
            // Same index as the chart palette (the six `--teinte-*` series colours).
            swatch: couleur(undefined, i),
            latest: latest === null ? '—' : formatKpiValue(latest, props.format, s.currency),
            change,
            changeText: pct !== null ? formatChange(pct) : delta !== null ? formatKpiDelta(delta, props.format, s.currency) : '',
            reference: changeReference(s.points, props.days),
            note: '',
            direction: change === null ? '' : change > 0 ? 'up' : change < 0 ? 'down' : 'unchanged',
            // A rise is not good news when the traffic is probably automated (Users, low engagement): neutral, not green.
            color: change === null || change === 0 ? 'var(--faible)' : change > 0 ? (engagementView.value?.low ? 'var(--doux)' : 'var(--succes)') : 'var(--danger)',
        }
    }),
)

// Without data the rolling window is unknown ("Rolling totals", no day count): name the source only.
const subtitle = computed(() => (/\d/.test(props.note) ? `${props.sources} · ${props.note}` : props.sources))

const ENGAGEMENT_HINT = 'Share of sessions that were engaged, last 28 days. Under 10 %, most visits are probably automated.'

const engagementView = computed(() => {
    if (props.engagement == null) return null
    const low = isLowEngagement(props.engagement)
    return { low, rate: `Engagement ${formatChange(props.engagement)}`, warning: 'likely non-human traffic' }
})

// Single series only. Low engagement: neutral (a rise is not good news). A fall: the danger tone of
// the variation. A rise or no change keeps the series colour.
const curveTone = computed<'neutral' | 'down' | undefined>(() => {
    if (!single.value) return undefined
    if (engagementView.value?.low) return 'neutral'
    return (rows.value[0]?.change ?? 0) < 0 ? 'down' : undefined
})

// The explanation of the rate opens from a "?" button: reachable by keyboard and touch, where a title is not.
const hintOpen = ref(false)
const hintId = useId()
function closeHint(event: FocusEvent) {
    if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) hintOpen.value = false
}

const ariaLabel = computed(() => {
    const parts = rows.value.map((r) => {
        const trend = r.change === null ? '' : r.change === 0 ? `, unchanged ${r.reference}` : `, ${r.direction} ${r.changeText} ${r.reference}`
        return r.note ? `${r.name}: ${r.latest} ${r.note}` : `${r.name}: latest ${r.latest}${trend}`
    })
    if (engagementView.value) parts.push(engagementView.value.low ? `${engagementView.value.rate}, ${engagementView.value.warning}` : engagementView.value.rate)
    return `${props.label}, ${props.sources}, ${props.note.toLowerCase()}, last ${props.days} days. ${parts.join('. ')}`
})
</script>

<template>
    <section class="flex h-full min-w-0 flex-col" :aria-labelledby="titleId">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <div class="min-w-0">
                <h3 :id="titleId" class="text-sm font-semibold text-text-primary">{{ label }}</h3>
                <p class="text-xs text-text-muted">{{ subtitle }}</p>
            </div>

            <!-- One series: its value sits next to the title when there is a variation to show.
                 Without one the value is short enough to slip onto the title line, to the right,
                 and the chart would start higher than its neighbours: force its own line, on the left. -->
            <p v-if="ready && single" :class="{ 'basis-full': rows[0]!.change === null }" class="flex flex-wrap items-baseline gap-x-2 font-mono tabular-nums">
                <span class="text-lg font-semibold text-text-primary">{{ rows[0]!.latest }}</span>
                <span v-if="rows[0]!.change !== null" class="text-xs">
                    <span :style="{ color: rows[0]!.color }">
                        <span v-if="rows[0]!.change !== 0" aria-hidden="true">{{ rows[0]!.change > 0 ? '▲' : '▼' }}</span>
                        {{ rows[0]!.changeText }}
                    </span>
                    <span class="ml-1.5 font-sans text-text-muted">{{ rows[0]!.reference }}</span>
                    <span class="sr-only">, {{ rows[0]!.direction }}</span>
                </span>
                <span v-else-if="rows[0]!.note" class="font-sans text-xs text-text-muted">{{ rows[0]!.note }}</span>
            </p>
            <!-- Empty state: reserve the height of the value row (h-7 = its line height), so the empty frame
                 starts where the charts of the neighbouring columns do. Side by side only (from lg), and
                 after the engagement line (order-2) so that line sits right under the subtitle. -->
            <p v-else-if="!ready" class="order-2 hidden h-7 basis-full lg:block" aria-hidden="true" />

            <!-- Under the value (or under the subtitle when there is none), on its own line. Low rate: the words
                 carry the warning in the alert colour (--alerte: the text token, 5.5:1 on the light surface,
                 where --etat-avert is only about 3.9:1), the dot only backs them up. -->
            <div v-if="engagementView" class="relative order-1 basis-full" @keydown.esc="hintOpen = false" @focusout="closeHint">
                <p class="flex items-center gap-1.5 text-xs" :class="engagementView.low ? 'font-medium text-text-secondary' : 'text-text-muted'">
                    <span v-if="engagementView.low" class="h-2 w-2 shrink-0 rounded-full bg-[var(--etat-avert)]" aria-hidden="true" />
                    <span>
                        {{ engagementView.rate }}
                        <span v-if="engagementView.low" class="ml-1 rounded-sm bg-[color-mix(in_srgb,var(--etat-avert)_18%,transparent)] px-1 py-px font-medium text-[var(--alerte)]">{{ engagementView.warning }}</span>
                    </span>
                    <!-- The hit area reaches 32 px (before:-inset-2) around the 16 px button. -->
                    <button
                        type="button"
                        class="relative inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full border border-border text-xs font-semibold leading-none text-text-muted hover:text-text-primary before:absolute before:-inset-2 before:content-['']"
                        aria-label="What is the engagement rate?"
                        :aria-expanded="hintOpen"
                        :aria-controls="hintId"
                        @click="hintOpen = !hintOpen"
                    >?</button>
                </p>
                <!-- Absolute: opening it never moves the charts of the neighbouring columns. -->
                <p :id="hintId" v-show="hintOpen" role="note" class="absolute left-0 top-full z-20 mt-1 w-64 max-w-full rounded-md border border-border bg-[var(--surface)] p-2 text-xs font-normal text-text-secondary shadow-lg">{{ ENGAGEMENT_HINT }}</p>
            </div>
            <!-- Same height, empty, in the other single-value charts (only when side by side). -->
            <p v-else-if="reserveEngagement && (single || !ready)" class="hidden h-4 basis-full lg:block" aria-hidden="true" />
        </div>

        <!-- Several series: one line each, doubling as the legend (source, period, currency). -->
        <ul v-if="ready && !single" class="mt-2 space-y-1">
            <li v-for="r in rows" :key="r.key" class="flex flex-wrap items-baseline justify-between gap-x-3 text-xs">
                <span class="flex min-w-0 items-center gap-2 text-text-secondary">
                    <span class="h-2 w-2 shrink-0 rounded-sm" :style="{ backgroundColor: r.swatch }" aria-hidden="true" />
                    <span class="truncate">{{ r.name }}</span>
                </span>
                <span class="flex shrink-0 items-baseline gap-2 font-mono tabular-nums">
                    <span class="text-sm font-semibold text-text-primary">{{ r.latest }}</span>
                    <span v-if="r.change !== null">
                        <span :style="{ color: r.color }">
                            <span v-if="r.change !== 0" aria-hidden="true">{{ r.change > 0 ? '▲' : '▼' }}</span>
                            {{ r.changeText }}
                        </span>
                        <!-- The period selector above says it: repeated on each line, it pushed the figures onto a second one. -->
                        <span class="sr-only">{{ r.reference }}</span>
                        <span class="sr-only">, {{ r.direction }}</span>
                    </span>
                </span>
            </li>
        </ul>

        <!-- Same height either way, at the bottom of the column: neighbouring charts start and end level,
             whatever the number of lines above them. -->
        <KpiTrendCanvas v-if="ready" class="mt-auto pt-3" :series="drawn" :format="format" :tone="curveTone" :label="ariaLabel" :search-updates="searchUpdates" :milestones="milestones" />
        <div v-else class="mt-auto h-[210px] w-full pt-3">
            <div class="flex h-full items-center justify-center rounded-md border border-dashed border-border">
                <p class="text-sm text-text-muted">Not enough data yet</p>
            </div>
        </div>
    </section>
</template>
