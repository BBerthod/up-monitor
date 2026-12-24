<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, useId } from 'vue'
import { formatMemMb, type ContainerEventRow, type ContainerHistoryPoint } from '@/Types/containers'
import { couleur } from '../../../theme/src/graphiques'

const seriesColor = couleur(undefined, 0)

const props = defineProps<{
    history: ContainerHistoryPoint[]
    events: ContainerEventRow[]
    limitMb: number | null
    period: '24h' | '7d' | '30d'
}>()

const uid = useId()
const DEFAULT_W = 640
const VIEW_H = 230
const PAD_L = 60
const PAD_R = 8
const PAD_T = 22
const PAD_B = 28
const CHART_H = VIEW_H - PAD_T - PAD_B
const CLUSTER_PX = 14
const LABEL_W = 70
const LABEL_H = 18

const rootEl = ref<HTMLElement | null>(null)
const viewW = ref(DEFAULT_W)
let observer: ResizeObserver | null = null

onMounted(() => {
    if (!rootEl.value || typeof ResizeObserver === 'undefined') return
    observer = new ResizeObserver((entries) => {
        const w = entries[0]?.contentRect.width
        if (w && w > 0) viewW.value = Math.round(w)
    })
    observer.observe(rootEl.value)
})

onUnmounted(() => {
    observer?.disconnect()
})

const chartW = computed(() => Math.max(1, viewW.value - PAD_L - PAD_R))

const points = computed(() => {
    if (props.history.length === 0) return []
    const times = props.history.map((p) => new Date(p.t).getTime())
    const minTs = Math.min(...times)
    const maxTs = Math.max(...times)
    const mems = props.history.map((p) => p.mem)
    const limit = props.limitMb ?? props.history.reduce((acc, p) => (p.limit != null && p.limit > acc ? p.limit : acc), 0)
    const maxVal = Math.max(...mems, limit, 1)
    return props.history.map((p, i) => {
        const ts = times[i]
        const x = maxTs === minTs ? PAD_L + chartW.value / 2 : PAD_L + ((ts - minTs) / (maxTs - minTs)) * chartW.value
        const y = PAD_T + CHART_H - (p.mem / maxVal) * CHART_H
        return { x, y, t: p.t, mem: p.mem, ts }
    })
})

const maxVal = computed(() => {
    const mems = props.history.map((p) => p.mem)
    const limit = props.limitMb ?? props.history.reduce((acc, p) => (p.limit != null && p.limit > acc ? p.limit : acc), 0)
    return Math.max(...mems, limit, 1)
})

function yOf(mem: number): number {
    return PAD_T + CHART_H - (mem / maxVal.value) * CHART_H
}

function xOfTs(ts: number): number {
    if (points.value.length === 0) return PAD_L
    const times = points.value.map((p) => p.ts)
    const minTs = Math.min(...times)
    const maxTs = Math.max(...times)
    if (maxTs === minTs) return PAD_L + chartW.value / 2
    return PAD_L + ((ts - minTs) / (maxTs - minTs)) * chartW.value
}

function smoothPath(pts: { x: number; y: number }[]): string {
    if (pts.length === 0) return ''
    if (pts.length === 1) return `M ${pts[0].x.toFixed(1)},${pts[0].y.toFixed(1)}`
    let d = `M ${pts[0].x.toFixed(1)},${pts[0].y.toFixed(1)}`
    for (let i = 1; i < pts.length; i++) {
        const cp = (pts[i - 1].x + pts[i].x) / 2
        d += ` C ${cp.toFixed(1)},${pts[i - 1].y.toFixed(1)} ${cp.toFixed(1)},${pts[i].y.toFixed(1)} ${pts[i].x.toFixed(1)},${pts[i].y.toFixed(1)}`
    }
    return d
}

const linePath = computed(() => smoothPath(points.value))

const areaPath = computed(() => {
    if (points.value.length === 0) return ''
    const bottom = PAD_T + CHART_H
    const last = points.value[points.value.length - 1]
    const first = points.value[0]
    return `${linePath.value} L ${last.x.toFixed(1)},${bottom} L ${first.x.toFixed(1)},${bottom} Z`
})

const limitY = computed(() => (props.limitMb != null && props.limitMb > 0 ? yOf(props.limitMb) : null))

const grid = computed(() => {
    const top = maxVal.value
    const steps = top >= 400 ? [0, Math.round(top / 2), Math.round(top)] : [0, Math.round(top)]
    return [...new Set(steps)].map((mem) => ({
        y: yOf(mem),
        label: mem >= 1024 ? formatMemMb(mem) : `${Math.round(mem)}`,
    }))
})

const xLabels = computed(() => {
    if (points.value.length === 0) return []
    const times = points.value.map((p) => p.ts)
    const minTs = Math.min(...times)
    const maxTs = Math.max(...times)
    const count = Math.min(props.period === '24h' ? 6 : 7, Math.max(2, points.value.length))
    const out: { x: number; label: string; anchor: 'start' | 'middle' | 'end' }[] = []
    for (let i = 0; i < count; i++) {
        const ratio = count > 1 ? i / (count - 1) : 0.5
        const ts = minTs + (maxTs - minTs) * ratio
        const date = new Date(ts)
        let label: string
        if (props.period === '24h') {
            label = `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
        } else if (props.period === '7d') {
            label = date.toLocaleDateString('en-GB', { weekday: 'short' })
        } else {
            label = date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })
        }
        const x = PAD_L + chartW.value * ratio
        const anchor: 'start' | 'middle' | 'end' = i === 0 ? 'start' : i === count - 1 ? 'end' : 'middle'
        out.push({ x, label, anchor })
    }
    return out
})

const range = computed(() => {
    if (points.value.length === 0) return { min: 0, max: 0 }
    return { min: Math.min(...points.value.map((p) => p.ts)), max: Math.max(...points.value.map((p) => p.ts)) }
})

function inRange(ts: number): boolean {
    if (points.value.length === 0) return false
    const pad = (range.value.max - range.value.min) * 0.02
    return ts >= range.value.min - pad && ts <= range.value.max + pad
}

function clusterXs(marks: { id: number; x: number; ts: number }[]): { x: number; ids: number[]; ts: number }[] {
    const sorted = [...marks].sort((a, b) => a.x - b.x)
    const groups: { x: number; ids: number[]; ts: number }[] = []
    for (const mark of sorted) {
        const last = groups[groups.length - 1]
        if (last && Math.abs(mark.x - last.x) <= CLUSTER_PX) {
            last.ids.push(mark.id)
            if (mark.ts > last.ts) {
                last.ts = mark.ts
                last.x = mark.x
            }
            continue
        }
        groups.push({ x: mark.x, ids: [mark.id], ts: mark.ts })
    }
    return groups
}

const oomMarks = computed(() =>
    clusterXs(
        props.events
            .filter((event) => event.type === 'oom')
            .map((event) => ({ id: event.id, ts: new Date(event.occurred_at).getTime() }))
            .filter((event) => inRange(event.ts))
            .map((event) => ({ ...event, x: xOfTs(event.ts) })),
    ),
)

const deployMarks = computed(() =>
    props.events
        .filter((event) => event.type === 'deploy')
        .map((event) => ({ id: event.id, ts: new Date(event.occurred_at).getTime() }))
        .filter((event) => inRange(event.ts))
        .map((event) => ({ id: event.id, x: xOfTs(event.ts), ts: event.ts }))
        .sort((a, b) => a.ts - b.ts),
)

const deployLabel = computed(() => {
    if (deployMarks.value.length === 0) return null
    const latest = deployMarks.value[deployMarks.value.length - 1]
    let x = latest.x + 6
    if (x + LABEL_W > viewW.value - 4) {
        x = latest.x - LABEL_W - 6
    }
    if (x < 2 || x + LABEL_W > viewW.value - 2) return null

    const ly = 10
    const rect = { x, y: ly, w: LABEL_W, h: LABEL_H }
    if (limitY.value != null && limitY.value < ly + LABEL_H + 16) {
        const limitTextLeft = PAD_L
        const limitTextRight = limitTextLeft + 110
        const limitTop = limitY.value - 18
        const overlapX = rect.x < limitTextRight && rect.x + rect.w > limitTextLeft
        const overlapY = rect.y < limitY.value && rect.y + rect.h > limitTop
        if (overlapX && overlapY) return null
    }
    for (const oom of oomMarks.value) {
        if (Math.abs(oom.x - latest.x) < 18 && (limitY.value ?? PAD_T) < ly + LABEL_H + 10) {
            return null
        }
    }
    return { x: rect.x, y: ly, w: LABEL_W, h: LABEL_H }
})

const ariaLabel = computed(() => {
    const last = props.history[props.history.length - 1]
    const lastMem = last ? formatMemMb(last.mem) : 'no samples'
    const limit = props.limitMb != null ? ` Limit ${formatMemMb(props.limitMb)}.` : ' No memory limit.'
    return `Memory over ${props.period}, last sample ${lastMem}.${limit} ${oomMarks.value.length} OOM marker${oomMarks.value.length === 1 ? '' : 's'}, ${deployMarks.value.length} deploy${deployMarks.value.length === 1 ? '' : 's'}.`
})
</script>

<template>
    <div ref="rootEl" class="flex min-w-0 flex-col gap-2">
        <svg
            :viewBox="`0 0 ${viewW} ${VIEW_H}`"
            class="h-auto w-full max-w-full"
            role="img"
            :aria-label="ariaLabel"
        >
            <defs>
                <linearGradient :id="`mem-area-${uid}`" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" :stop-color="seriesColor" stop-opacity="0.45" />
                    <stop offset="1" :stop-color="seriesColor" stop-opacity="0.02" />
                </linearGradient>
            </defs>
            <g v-for="line in grid" :key="line.label">
                <line :x1="PAD_L" :y1="line.y" :x2="viewW - PAD_R" :y2="line.y" stroke="var(--bord-champ)" stroke-dasharray="2 4" />
                <text
                    x="0"
                    :y="line.y + 4"
                    fill="var(--faible)"
                    font-family="IBM Plex Mono, ui-monospace, monospace"
                    font-size="12"
                >{{ line.label }}</text>
            </g>
            <text
                v-for="label in xLabels"
                :key="label.label + label.x"
                :x="label.x"
                :y="VIEW_H - 8"
                :text-anchor="label.anchor"
                fill="var(--faible)"
                font-family="Inter, ui-sans-serif, sans-serif"
                font-size="12"
            >{{ label.label }}</text>
            <path v-if="areaPath" :d="areaPath" :fill="`url(#mem-area-${uid})`" />
            <path
                v-if="linePath"
                :d="linePath"
                fill="none"
                :stroke="seriesColor"
                stroke-width="2"
                stroke-linejoin="round"
            />
            <template v-if="limitY != null">
                <line
                    :x1="PAD_L"
                    :y1="limitY"
                    :x2="viewW - PAD_R"
                    :y2="limitY"
                    stroke="var(--etat-erreur)"
                    stroke-width="1.5"
                    stroke-dasharray="6 4"
                />
            </template>
            <g v-for="mark in deployMarks" :key="`dep-${mark.id}`">
                <title>deployed</title>
                <line
                    :x1="mark.x"
                    y1="10"
                    :x2="mark.x"
                    :y2="PAD_T + CHART_H"
                    stroke="var(--info)"
                    stroke-dasharray="3 3"
                />
            </g>
            <g v-if="deployLabel">
                <rect
                    :x="deployLabel.x"
                    :y="deployLabel.y"
                    :width="deployLabel.w"
                    :height="deployLabel.h"
                    rx="4"
                    fill="color-mix(in srgb, var(--info) 16%, var(--surface))"
                    stroke="var(--info)"
                />
                <text
                    :x="deployLabel.x + deployLabel.w / 2"
                    :y="deployLabel.y + 13"
                    text-anchor="middle"
                    fill="var(--info)"
                    font-family="Inter, ui-sans-serif, sans-serif"
                    font-size="12"
                >deployed</text>
            </g>
            <g v-for="mark in oomMarks" :key="`oom-${mark.ids.join('-')}`">
                <title>{{ mark.ids.length > 1 ? `${mark.ids.length} OOM` : 'OOM' }}</title>
                <line
                    :x1="mark.x"
                    :y1="limitY ?? PAD_T"
                    :x2="mark.x"
                    :y2="PAD_T + CHART_H"
                    stroke="color-mix(in srgb, var(--etat-erreur) 50%, transparent)"
                />
                <circle
                    :cx="mark.x"
                    :cy="limitY ?? PAD_T"
                    r="5.5"
                    fill="var(--etat-erreur)"
                    stroke="var(--surface)"
                    stroke-width="2"
                />
            </g>
            <template v-if="limitY != null">
                <text
                    :x="PAD_L + 6"
                    :y="limitY - 6"
                    fill="var(--danger)"
                    stroke="var(--surface)"
                    stroke-width="8"
                    stroke-linejoin="round"
                    paint-order="stroke"
                    font-family="IBM Plex Mono, ui-monospace, monospace"
                    font-size="12"
                >limit {{ formatMemMb(limitMb as number) }}</text>
            </template>
            <circle
                v-if="points.length > 0"
                :cx="points[points.length - 1].x"
                :cy="points[points.length - 1].y"
                r="4.5"
                fill="var(--texte)"
            />
            <text
                v-if="history.length === 0"
                :x="viewW / 2"
                :y="VIEW_H / 2"
                text-anchor="middle"
                fill="var(--doux)"
                font-size="13"
            >No history for this period</text>
        </svg>
        <div class="flex min-w-0 flex-wrap gap-4 text-xs text-doux">
            <span class="inline-flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-full bg-etat-erreur" />
                Killed by memory
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="h-0 w-3 border-t border-dashed border-info" />
                Deploy (not a failure)
            </span>
        </div>
    </div>
</template>
