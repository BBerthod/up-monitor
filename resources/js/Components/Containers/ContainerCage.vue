<script setup lang="ts">
import { computed, useId } from 'vue'
import { formatMemMb, type ContainerRow } from '@/Types/containers'

const props = defineProps<{
    memUsedMb: number
    memLimitMb: number | null
    status: ContainerRow['status']
}>()

const uid = useId()
const hasLimit = computed(() => props.memLimitMb != null && props.memLimitMb > 0)

const A = 2.6
const cx = 150
const base = 205
const s = 2.4
const d = 1.3
const limH = 150

function pt(x: number, y: number, z: number): [number, number] {
    return [
        cx + ((x - y) * 20 * A) / 2.6,
        base + ((x + y) * 10 * A) / 2.6 - z,
    ]
}

function P(x: number, y: number, z: number): string {
    const q = pt(x, y, z)
    return `${q[0].toFixed(1)},${q[1].toFixed(1)}`
}

const geometry = computed(() => {
    const usedH = hasLimit.value
        ? Math.round(limH * Math.min(1, props.memUsedMb / (props.memLimitMb as number)))
        : Math.min(limH, Math.max(24, Math.round(6 + 1.25 * Math.sqrt(Math.max(0, props.memUsedMb))) * 1.4))
    const corners = (z: number) => [P(-s, -d, z), P(s, -d, z), P(s, d, z), P(-s, d, z)]
    const c0 = corners(0)
    const cu = corners(usedH)
    const cl = corners(limH)
    const ribs = [-1.2, 0, 1.2]
        .map((x) => {
            const a = pt(x, d, 4)
            const b = pt(x, d, Math.max(8, usedH - 4))
            return `M${a[0].toFixed(1)} ${a[1].toFixed(1)} L${b[0].toFixed(1)} ${b[1].toFixed(1)}`
        })
        .join(' ')
    const cage = [
        `M${P(-s, d, 0)} L${P(-s, d, limH)}`,
        `M${P(s, d, 0)} L${P(s, d, limH)}`,
        `M${P(s, -d, 0)} L${P(s, -d, limH)}`,
        `M${P(-s, -d, usedH)} L${P(-s, -d, limH)}`,
    ].join(' ')
    // Labels sit off every stroke: the limit above the cage's top vertex, the used value right of the
    // rightmost vertical edge (x of pt(s, -d, _)), so no dashed edge crosses the text.
    const limTop = pt(-s, -d, limH)
    const usePt = pt(s, -d, usedH / 2)
    return {
        floor: c0.join(' '),
        fl: [P(-s, d, 0), P(s, d, 0), P(s, d, usedH), P(-s, d, usedH)].join(' '),
        fr: [P(s, -d, 0), P(s, d, 0), P(s, d, usedH), P(s, -d, usedH)].join(' '),
        ft: cu.join(' '),
        ct: cl.join(' '),
        cage,
        ribs,
        lx: cx,
        ly: Math.max(11, limTop[1] - 6),
        ux: usePt[0] + 10,
        uy: usePt[1] + 4,
    }
})

const fillToken = computed(() => {
    if (props.status === 'critical') return 'var(--etat-erreur)'
    if (props.status === 'warning') return 'var(--etat-avert)'
    if (props.status === 'stopped' || props.status === 'stale') return 'var(--faible)'
    return 'var(--etat-ok)'
})

const textToken = computed(() => {
    if (props.status === 'critical') return 'var(--danger)'
    if (props.status === 'warning') return 'var(--alerte)'
    if (props.status === 'stopped' || props.status === 'stale') return 'var(--faible)'
    return 'var(--succes)'
})

const ariaLabel = computed(() => {
    if (!hasLimit.value) {
        return `Container using ${formatMemMb(props.memUsedMb)}, no memory limit.`
    }
    return `Container drawn to scale: dashed cage is the ${formatMemMb(props.memLimitMb as number)} limit, solid block is ${formatMemMb(props.memUsedMb)} used.`
})
</script>

<template>
    <div class="flex min-w-0 flex-col items-center gap-2">
        <svg
            viewBox="0 0 300 250"
            class="h-auto w-full max-w-[300px]"
            role="img"
            :aria-label="ariaLabel"
        >
            <defs>
                <linearGradient :id="`cage-l-${uid}`" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" :stop-color="fillToken" stop-opacity="0.95" />
                    <stop offset="1" :stop-color="fillToken" stop-opacity="0.7" />
                </linearGradient>
                <linearGradient :id="`cage-r-${uid}`" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" :stop-color="fillToken" stop-opacity="0.75" />
                    <stop offset="1" :stop-color="fillToken" stop-opacity="0.5" />
                </linearGradient>
                <radialGradient :id="`cage-glow-${uid}`" cx="0.5" cy="0.5" r="0.5">
                    <stop offset="0" :stop-color="fillToken" stop-opacity="0.35" />
                    <stop offset="1" :stop-color="fillToken" stop-opacity="0" />
                </radialGradient>
            </defs>
            <ellipse cx="150" cy="200" rx="135" ry="42" :fill="`url(#cage-glow-${uid})`" />
            <polygon :points="geometry.floor" fill="var(--surface-2)" stroke="var(--bord)" />
            <polygon :points="geometry.fl" :fill="`url(#cage-l-${uid})`" />
            <polygon :points="geometry.fr" :fill="`url(#cage-r-${uid})`" />
            <polygon :points="geometry.ft" :fill="fillToken" fill-opacity="0.85" />
            <path :d="geometry.ribs" stroke="color-mix(in srgb, var(--fond) 18%, transparent)" stroke-width="1.5" fill="none" />
            <template v-if="hasLimit">
                <polygon
                    :points="geometry.ct"
                    fill="none"
                    :stroke="fillToken"
                    stroke-width="1.5"
                    stroke-dasharray="5 4"
                    :class="status === 'critical' ? 'cage-pulse' : ''"
                />
                <path
                    :d="geometry.cage"
                    fill="none"
                    :stroke="fillToken"
                    stroke-width="1.2"
                    stroke-dasharray="5 4"
                    opacity="0.75"
                />
                <text
                    :x="geometry.lx"
                    :y="geometry.ly"
                    text-anchor="middle"
                    :fill="textToken"
                    stroke="var(--surface)"
                    stroke-width="4"
                    paint-order="stroke"
                    font-family="IBM Plex Mono, ui-monospace, monospace"
                    font-size="12"
                >limit {{ formatMemMb(memLimitMb as number) }}</text>
            </template>
            <text
                :x="geometry.ux"
                :y="geometry.uy"
                fill="var(--texte)"
                font-family="IBM Plex Mono, ui-monospace, monospace"
                font-size="12"
            >{{ formatMemMb(memUsedMb) }}</text>
        </svg>
        <p v-if="!hasLimit" class="text-xs font-medium text-alerte">no limit</p>
    </div>
</template>

<style scoped>
.cage-pulse {
    animation: cage-pulse 1.6s ease-in-out infinite;
}
@keyframes cage-pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.25; }
}
@media (prefers-reduced-motion: reduce) {
    .cage-pulse { animation: none; }
}
</style>
