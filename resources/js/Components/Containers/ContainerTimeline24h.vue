<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import type { ContainerEventRow } from '@/Types/containers'

const props = defineProps<{
    events: ContainerEventRow[]
}>()

const DEFAULT_W = 640
const VIEW_H = 156
const X0 = 110
const PAD_R = 18
const DAY_MS = 24 * 60 * 60 * 1000
const CLUSTER_PX = 28
const COMPACT_W = 480
const MIN_TICK_GAP = 64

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

const now = computed(() => Date.now())
const compact = computed(() => viewW.value < COMPACT_W)
const x1 = computed(() => viewW.value - PAD_R)
const span = computed(() => Math.max(1, x1.value - X0))
const binHours = computed(() => (compact.value ? 6 : 3))
const binMs = computed(() => binHours.value * 3600_000)
const binCount = computed(() => DAY_MS / binMs.value)

const recent = computed(() => {
    const cutoff = now.value - DAY_MS
    return props.events.filter((event) => new Date(event.occurred_at).getTime() >= cutoff)
})

function xOf(ts: number): number {
    const age = Math.min(DAY_MS, Math.max(0, now.value - ts))
    return Math.round(x1.value - (age / DAY_MS) * span.value)
}

function estimateLabelW(text: string): number {
    return Math.min(200, 8 + text.length * 6.2)
}

function textAnchorFor(x: number, text: string): 'start' | 'middle' | 'end' {
    const w = estimateLabelW(text)
    // The last hour ends on the "now" line: a label stops before it.
    if (x + w / 2 > x1.value - 4) return 'end'
    if (x - w / 2 < 4) return 'start'
    return 'middle'
}

function labelBounds(x: number, text: string, anchor: 'start' | 'middle' | 'end'): { left: number; right: number } {
    const w = estimateLabelW(text)
    if (anchor === 'end') return { left: x - w, right: x }
    if (anchor === 'start') return { left: x, right: x + w }
    return { left: x - w / 2, right: x + w / 2 }
}

interface Mark {
    x: number
    y: number
    r: number
    kind: 'deploy' | 'fail'
    label: string
    title: string
    ty: number
    anchor: 'start' | 'middle' | 'end'
    showLabel: boolean
}

function labelsOverlap(a: Mark, b: Mark): boolean {
    const ga = labelBounds(a.x, a.label, a.anchor)
    const gb = labelBounds(b.x, b.label, b.anchor)
    return ga.left < gb.right + 6 && gb.left < ga.right + 6
}

// Keeps the first and the last tick and, between them, every `step`-th one: the smallest step that
// divides the interval count and leaves MIN_TICK_GAP px between two labels.
function thinHours(hours: number[], gapPx: number): number[] {
    const intervals = hours.length - 1
    if (intervals < 2) return hours
    let step = intervals
    for (let candidate = 1; candidate <= intervals; candidate++) {
        if (intervals % candidate === 0 && gapPx * candidate >= MIN_TICK_GAP) {
            step = candidate
            break
        }
    }
    return hours.filter((_, index) => index % step === 0)
}

const ticks = computed(() => {
    const all = compact.value ? [24, 18, 12, 6, 0] : [24, 21, 18, 15, 12, 9, 6, 3, 0]
    const spacing = (span.value * (all[0] - all[1])) / 24
    const hours = thinHours(all, spacing)
    return hours.map((h) => {
        const x = xOf(now.value - h * 3600_000)
        const label = h === 0 ? 'now' : `−${h} h`
        const anchor: 'start' | 'middle' | 'end' = h === 0 ? 'end' : h === 24 ? 'start' : 'middle'
        return { x, label, anchor }
    })
})

function clusterByAnchor(events: ContainerEventRow[]): ContainerEventRow[][] {
    const sorted = [...events].sort(
        (a, b) => new Date(a.occurred_at).getTime() - new Date(b.occurred_at).getTime(),
    )
    const groups: ContainerEventRow[][] = []
    for (const event of sorted) {
        const x = xOf(new Date(event.occurred_at).getTime())
        const last = groups[groups.length - 1]
        if (last) {
            const firstX = xOf(new Date(last[0].occurred_at).getTime())
            if (Math.abs(x - firstX) <= CLUSTER_PX) {
                last.push(event)
                continue
            }
        }
        groups.push([event])
    }
    return groups
}

function failLabel(cluster: ContainerEventRow[]): { label: string; title: string } {
    const title = cluster
        .map((item) => {
            const kind = item.type === 'oom' ? 'OOM' : item.type
            return `${kind} · ${item.container_name}`
        })
        .join('\n')
    if (cluster.length === 1) {
        const kind = cluster[0].type === 'oom' ? 'OOM' : 'crash'
        return { label: `${kind} · ${cluster[0].container_name}`, title }
    }
    const types = new Set(cluster.map((item) => item.type))
    if (types.size === 1 && types.has('oom')) {
        return { label: `${cluster.length} OOM`, title }
    }
    if (types.size === 1 && types.has('crash')) {
        return { label: `${cluster.length} crashes`, title }
    }
    return { label: `${cluster.length} events`, title }
}

function hideOverlappingLabels(row: Mark[]): void {
    const ordered = [...row].sort((a, b) => b.r - a.r || a.x - b.x)
    const kept: Mark[] = []
    for (const mark of ordered) {
        if (kept.some((other) => labelsOverlap(mark, other))) {
            mark.showLabel = false
            continue
        }
        kept.push(mark)
    }
}

const marks = computed<Mark[]>(() => {
    const deploys = recent.value.filter((event) => event.type === 'deploy')
    const fails = recent.value.filter((event) => event.type === 'oom' || event.type === 'crash')
    const out: Mark[] = []
    const size = binMs.value
    const nBins = binCount.value
    const bins = new Map<number, ContainerEventRow[]>()
    const binWidth = span.value / nBins

    for (const event of deploys) {
        const t = new Date(event.occurred_at).getTime()
        const age = Math.min(DAY_MS, Math.max(0, now.value - t))
        let idx = Math.floor(age / size)
        if (idx >= nBins) idx = nBins - 1
        const list = bins.get(idx)
        if (list) list.push(event)
        else bins.set(idx, [event])
    }

    for (const [idx, cluster] of bins) {
        const x = xOf(now.value - (idx + 0.5) * size)
        const names = cluster.map((item) => item.container_name)
        const title = names.join('\n')
        let label: string
        if (cluster.length === 1) {
            const name = names[0]
            label = estimateLabelW(name) <= binWidth - 8 ? name : '1'
        } else {
            label = String(cluster.length)
        }
        const r = Math.min(10, 5 + Math.min(cluster.length, 5))
        out.push({
            x,
            y: 40,
            r,
            kind: 'deploy',
            label,
            title,
            ty: 40 + r + 12,
            anchor: textAnchorFor(x, label),
            showLabel: true,
        })
    }

    for (const cluster of clusterByAnchor(fails)) {
        const xs = cluster.map((item) => xOf(new Date(item.occurred_at).getTime()))
        const x = Math.round(xs.reduce((acc, value) => acc + value, 0) / xs.length)
        const { label, title } = failLabel(cluster)
        const r = Math.min(11, 6 + cluster.length)
        out.push({
            x,
            y: 100,
            r,
            kind: 'fail',
            label,
            title,
            ty: 124,
            anchor: textAnchorFor(x, label),
            showLabel: true,
        })
    }

    hideOverlappingLabels(out.filter((m) => m.kind === 'deploy'))
    hideOverlappingLabels(out.filter((m) => m.kind === 'fail'))

    return out
})

const ariaLabel = computed(() => {
    const deploys = marks.value.filter((m) => m.kind === 'deploy').length
    const fails = marks.value.filter((m) => m.kind === 'fail').length
    return `Last 24 hours: ${deploys} deploy waves and ${fails} crash or OOM events. A deploy is never counted as a crash.`
})
</script>

<template>
    <div ref="rootEl" class="min-w-0 w-full">
        <svg
            :viewBox="`0 0 ${viewW} ${VIEW_H}`"
            class="h-auto w-full max-w-full"
            role="img"
            :aria-label="ariaLabel"
        >
            <line
                v-for="tick in ticks"
                :key="tick.label"
                :x1="tick.x"
                y1="18"
                :x2="tick.x"
                y2="128"
                stroke="var(--bord-champ)"
                stroke-dasharray="2 4"
            />
            <text
                v-for="tick in ticks"
                :key="`l-${tick.label}`"
                :x="tick.x"
                y="150"
                :text-anchor="tick.anchor"
                fill="var(--faible)"
                font-family="IBM Plex Mono, ui-monospace, monospace"
                font-size="12"
            >{{ tick.label }}</text>
            <text x="0" y="44" fill="var(--doux)" font-size="12" font-family="Inter, ui-sans-serif, sans-serif">Deploys</text>
            <text x="0" y="104" fill="var(--doux)" font-size="12" font-family="Inter, ui-sans-serif, sans-serif">Crashes and OOM</text>
            <line :x1="X0" y1="40" :x2="x1" y2="40" stroke="color-mix(in srgb, var(--info) 18%, transparent)" />
            <line :x1="X0" y1="100" :x2="x1" y2="100" stroke="color-mix(in srgb, var(--etat-erreur) 18%, transparent)" />
            <g v-for="(mark, i) in marks" :key="`${mark.kind}-${i}`">
                <title>{{ mark.title }}</title>
                <circle
                    :cx="mark.x"
                    :cy="mark.y"
                    :r="mark.r"
                    :fill="mark.kind === 'fail' ? 'var(--etat-erreur)' : 'color-mix(in srgb, var(--info) 35%, transparent)'"
                    :stroke="mark.kind === 'fail' ? 'var(--etat-erreur)' : 'var(--info)'"
                    stroke-width="1.5"
                />
                <text
                    v-if="mark.showLabel"
                    :x="mark.x"
                    :y="mark.ty"
                    :text-anchor="mark.anchor"
                    :fill="mark.kind === 'fail' ? 'var(--danger)' : 'var(--info)'"
                    font-size="12"
                    font-family="Inter, ui-sans-serif, sans-serif"
                >{{ mark.label }}</text>
            </g>
            <line :x1="x1" y1="14" :x2="x1" y2="128" stroke="var(--etat-ok)" stroke-dasharray="3 3" />
        </svg>
    </div>
</template>
