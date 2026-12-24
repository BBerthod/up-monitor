<script setup lang="ts">
import { computed, ref } from 'vue'
import { formatDate } from '@/lib/format'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'

const props = withDefaults(defineProps<{
    data: Record<string, number>
    days?: number
}>(), {
    days: 365,
})

// The SVG is drawn at its measured width (one unit = one screen pixel), so the 12 px labels stay 12 px at any
// width: only the cells grow or shrink to fill the line.
const GAP = 2
const LEFT = 30
const TOP = 18
const MIN_CELL = 3
const MAX_CELL = 22
const LABEL_CHAR_PX = 7
const { el, width } = useMeasuredWidth(800)

const tooltip = ref<{ show: boolean; x: number; y: number; text: string }>({ show: false, x: 0, y: 0, text: '' })

const weeks = computed(() => {
    const result: { date: string; day: number; ms: number | null }[][] = []
    const today = new Date()
    const start = new Date(today)
    start.setDate(start.getDate() - (props.days - 1))
    start.setDate(start.getDate() - start.getDay() + 1)

    let currentWeek: { date: string; day: number; ms: number | null }[] = []

    for (let d = new Date(start); d <= today; d.setDate(d.getDate() + 1)) {
        const key = d.toISOString().slice(0, 10)
        const dayOfWeek = (d.getDay() + 6) % 7

        if (dayOfWeek === 0 && currentWeek.length > 0) {
            result.push(currentWeek)
            currentWeek = []
        }

        currentWeek.push({ date: key, day: dayOfWeek, ms: props.data[key] ?? null })
    }
    if (currentWeek.length > 0) result.push(currentWeek)

    return result
})

const cellSize = computed(() => {
    const fit = Math.floor((width.value - LEFT) / Math.max(1, weeks.value.length)) - GAP
    return Math.max(MIN_CELL, Math.min(MAX_CELL, fit))
})
const step = computed(() => cellSize.value + GAP)

const svgWidth = computed(() => LEFT + weeks.value.length * step.value)
const svgHeight = computed(() => TOP + 7 * step.value)

// A month name is drawn only where it fits. One that would pass the right edge is anchored to that edge
// (`end`) when it then clears the previous name, and omitted otherwise; none is drawn over the next name.
const months = computed(() => {
    const starts: { label: string; x: number }[] = []
    let lastMonth = -1
    weeks.value.forEach((week, i) => {
        const d = new Date(week[0].date)
        const m = d.getMonth()
        if (m !== lastMonth) {
            starts.push({ label: d.toLocaleString('en', { month: 'short' }), x: LEFT + i * step.value })
            lastMonth = m
        }
    })
    const drawn: { label: string; x: number; anchor: 'start' | 'end'; right: number }[] = []
    starts.forEach(({ label, x }, i) => {
        const textWidth = label.length * LABEL_CHAR_PX
        if (x + textWidth <= svgWidth.value) {
            const next = starts[i + 1]
            if (!next || next.x - x >= textWidth + 4) drawn.push({ label, x, anchor: 'start', right: x + textWidth })
            return
        }
        const previous = drawn[drawn.length - 1]
        if (!previous || previous.right + 4 <= svgWidth.value - textWidth) {
            drawn.push({ label, x: svgWidth.value, anchor: 'end', right: svgWidth.value })
        }
    })
    return drawn
})

// Rows of the weekday letters (Monday first): Monday, Wednesday, Friday.
const weekdayRows = [
    { label: 'M', row: 0 },
    { label: 'W', row: 2 },
    { label: 'F', row: 4 },
]

// Latency scale, from fast to slow, shared by the cells and the legend. The tints come from the chart palette
// (sage, then coral, then the error red); only their lightness is set, per theme, so that the contrast with the
// background grows with the latency (darker on the light theme, lighter on the dark one) and two neighbouring
// steps stay far apart in lightness (OKLCH L, light/dark: 0.85/0.45, 0.75/0.56, 0.66/0.66, 0.55/0.76, 0.45/0.85).
// `--piste` is a day without data.
const NO_DATA_FILL = 'var(--piste)'
const tone = (tint: string, light: number, dark: number, chroma = 1): string =>
    `light-dark(oklch(from ${tint} ${light} calc(c * ${chroma}) h), oklch(from ${tint} ${dark} calc(c * ${chroma}) h))`
const levels = [
    { below: 200, fill: tone('var(--teinte-sauge)', 0.85, 0.45, 0.8) },
    { below: 500, fill: tone('var(--teinte-sauge)', 0.75, 0.56) },
    { below: 1000, fill: tone('var(--teinte-corail)', 0.66, 0.66) },
    { below: 2000, fill: tone('var(--teinte-corail)', 0.55, 0.76) },
    { below: Infinity, fill: tone('var(--etat-erreur)', 0.45, 0.85) },
]
const legendFills = [NO_DATA_FILL, ...levels.map((level) => level.fill)]

const cellFill = (ms: number | null): string => {
    if (ms === null) return NO_DATA_FILL
    return levels.find((level) => ms < level.below)!.fill
}

const showTooltip = (e: MouseEvent, cell: { date: string; ms: number | null }) => {
    const formatted = formatDate(cell.date)
    const rect = (e.target as SVGElement).getBoundingClientRect()
    const tooltipWidth = 180
    const tooltipHeight = 28
    const margin = 8
    const rawLeft = rect.left + 6
    const rawTop = rect.top - tooltipHeight - 4
    const clampedLeft = Math.min(Math.max(margin, rawLeft), window.innerWidth - tooltipWidth - margin)
    const clampedTop = Math.min(Math.max(margin, rawTop), window.innerHeight - tooltipHeight - margin)
    tooltip.value = {
        show: true,
        x: clampedLeft,
        y: clampedTop,
        text: cell.ms !== null ? `${formatted}: ${cell.ms}ms avg` : `${formatted}: No data`,
    }
}

const hideTooltip = () => { tooltip.value.show = false }

const ariaLabel = computed(() => {
    const values = weeks.value.flat().map((cell) => cell.ms).filter((ms): ms is number => ms !== null)
    if (values.length === 0) return `Daily average latency heatmap for the last ${props.days} days: no data.`
    const min = Math.min(...values)
    const max = Math.max(...values)
    return `Daily average latency heatmap for the last ${props.days} days: ${values.length} days with data, from ${min} ms to ${max} ms.`
})
</script>

<template>
    <div ref="el" class="relative min-w-0">
        <svg
            :width="svgWidth"
            :height="svgHeight"
            :viewBox="`0 0 ${svgWidth} ${svgHeight}`"
            class="block max-w-full"
            role="img"
            :aria-label="ariaLabel"
        >
            <text v-for="m in months" :key="m.x" :x="m.x" y="12" :text-anchor="m.anchor" style="font-size: var(--taille-xs); fill: var(--faible)">{{ m.label }}</text>
            <text
                v-for="d in weekdayRows"
                :key="d.label"
                x="0"
                :y="TOP + d.row * step + cellSize / 2 + 4"
                style="font-size: var(--taille-xs); fill: var(--faible)"
            >{{ d.label }}</text>
            <template v-for="(week, wi) in weeks" :key="wi">
                <rect v-for="cell in week" :key="cell.date"
                    :x="LEFT + wi * step"
                    :y="TOP + cell.day * step"
                    :width="cellSize" :height="cellSize" rx="2"
                    :fill="cellFill(cell.ms)"
                    class="cursor-pointer transition-opacity hover:opacity-80"
                    @mouseenter="showTooltip($event, cell)"
                    @mouseleave="hideTooltip" />
            </template>
        </svg>
        <Teleport to="body">
            <div v-if="tooltip.show" class="fixed z-50 px-2 py-1 rounded text-xs bg-[var(--surface)] text-[var(--texte)] border border-[var(--bord)] pointer-events-none whitespace-nowrap"
                :style="{ left: `${tooltip.x}px`, top: `${tooltip.y}px` }">
                {{ tooltip.text }}
            </div>
        </Teleport>
        <div class="flex items-center gap-2 mt-3 text-xs text-[var(--faible)]">
            <span>Less</span>
            <div v-for="fill in legendFills" :key="fill" class="legend-swatch w-3 h-3 rounded-sm" :data-fill="fill" :style="{ background: fill }" />
            <span>More</span>
        </div>
    </div>
</template>
