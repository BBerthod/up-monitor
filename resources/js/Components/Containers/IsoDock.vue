<script setup lang="ts">
import { computed } from 'vue'
import { layoutDock } from '@/lib/isoDock'
import {
    formatCpuPercent,
    formatMemMb,
    isContainerRunning,
    type ContainerRow,
} from '@/Types/containers'

const props = defineProps<{
    containers: ContainerRow[]
    colorBy: 'state' | 'memory' | 'cpu' | 'nolimit'
}>()

const emit = defineEmits<{
    select: [id: number]
}>()

type Tone = 'ok' | 'warn' | 'crit' | 'off' | 'info' | 'mute'

const MAX_CALLOUTS = 5
const CALLOUT_H = 22
const CALLOUT_GAP = 8

const layout = computed(() => layoutDock(props.containers))

const groupFill: Record<string, string> = {
    dokploy: 'color-mix(in srgb, var(--info) 12%, transparent)',
    databases: 'color-mix(in srgb, var(--categorie-2) 14%, transparent)',
    apps: 'color-mix(in srgb, var(--accent-trait) 12%, transparent)',
    compose: 'color-mix(in srgb, var(--violet) 12%, transparent)',
}

const groupStroke: Record<string, string> = {
    dokploy: 'color-mix(in srgb, var(--info) 45%, transparent)',
    databases: 'color-mix(in srgb, var(--categorie-2) 50%, transparent)',
    apps: 'color-mix(in srgb, var(--accent-trait) 45%, transparent)',
    compose: 'color-mix(in srgb, var(--violet) 40%, transparent)',
}

const groupText: Record<string, string> = {
    dokploy: 'var(--info)',
    databases: 'var(--pastille-or-texte)',
    apps: 'var(--accent-trait)',
    compose: 'var(--pastille-violet-texte)',
}

function toneOf(row: ContainerRow): Tone {
    if (!isContainerRunning(row) || row.status === 'stopped') return 'off'
    if (props.colorBy === 'nolimit') return row.mem_limit_mb == null ? 'warn' : 'mute'
    if (props.colorBy === 'cpu') {
        if (row.cpu_percent >= 80) return 'crit'
        if (row.cpu_percent >= 40) return 'warn'
        if (row.cpu_percent >= 8) return 'info'
        return 'ok'
    }
    if (props.colorBy === 'memory') {
        if (row.status === 'critical') return 'crit'
        if (row.mem_limit_mb == null) return 'warn'
        if ((row.mem_ratio ?? 0) >= 0.8) return 'warn'
        return 'ok'
    }
    if (row.status === 'critical') return 'crit'
    if (row.status === 'warning') return 'warn'
    if (row.status === 'stale') return 'mute'
    return 'ok'
}

function palette(tone: Tone): { t: string; l: string; r: string; line: string } {
    const token = {
        ok: 'var(--etat-ok)',
        warn: 'var(--etat-avert)',
        crit: 'var(--etat-erreur)',
        info: 'var(--info)',
        off: 'var(--faible)',
        mute: 'var(--faible)',
    }[tone]
    if (tone === 'off' || tone === 'mute') {
        return {
            t: 'color-mix(in srgb, var(--texte) 4%, transparent)',
            l: 'color-mix(in srgb, var(--texte) 4%, transparent)',
            r: 'color-mix(in srgb, var(--texte) 3%, transparent)',
            line: 'color-mix(in srgb, var(--faible) 40%, transparent)',
        }
    }
    return {
        t: `color-mix(in srgb, ${token} 55%, var(--texte))`,
        l: token,
        r: `color-mix(in srgb, ${token} 70%, var(--fond))`,
        line: 'color-mix(in srgb, var(--fond) 35%, transparent)',
    }
}

function boxStroke(running: boolean): { stroke: string; dash: string | undefined } {
    if (running) {
        return { stroke: 'color-mix(in srgb, var(--fond) 35%, transparent)', dash: undefined }
    }
    return { stroke: 'var(--faible)', dash: '3 3' }
}

function calloutPaint(tone: Tone): { stroke: string; fill: string; dot: string; text: string } {
    if (tone === 'crit') {
        return {
            stroke: 'var(--etat-erreur)',
            fill: 'var(--danger-fond)',
            dot: 'var(--etat-erreur)',
            text: 'var(--etat-erreur)',
        }
    }
    if (tone === 'warn') {
        return {
            stroke: 'var(--etat-avert)',
            fill: 'var(--alerte-fond)',
            dot: 'var(--etat-avert)',
            text: 'var(--etat-avert)',
        }
    }
    if (tone === 'info') {
        return {
            stroke: 'var(--info)',
            fill: 'color-mix(in srgb, var(--info) 18%, var(--surface))',
            dot: 'var(--info)',
            text: 'var(--texte)',
        }
    }
    return {
        stroke: 'var(--bord)',
        fill: 'var(--surface-2)',
        dot: 'var(--faible)',
        text: 'var(--texte)',
    }
}

function boxTitle(row: ContainerRow): string {
    const limit = row.mem_limit_mb == null
        ? 'no memory limit'
        : `${Math.round((row.mem_ratio ?? 0) * 100)}% of limit`
    return `${row.name} · ${formatMemMb(row.mem_used_mb)} · ${limit} · CPU ${formatCpuPercent(row.cpu_percent)}`
}

function selectBox(id: number) {
    emit('select', id)
}

function onBoxKey(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        selectBox(id)
    }
}

function displayText(text: string): string {
    return text.length > 42 ? `${text.slice(0, 40)}…` : text
}

function calloutWidth(text: string): number {
    return Math.min(280, 16 + displayText(text).length * 6.4)
}

function byMemDesc<T extends { row: ContainerRow }>(a: T, b: T): number {
    return b.row.mem_used_mb - a.row.mem_used_mb || a.row.name.localeCompare(b.row.name)
}

const paintedBoxes = computed(() =>
    layout.value.boxes.map((box) => {
        const running = isContainerRunning(box.row)
        const stroke = boxStroke(running)
        return {
            ...box,
            pal: palette(toneOf(box.row)),
            stroke: stroke.stroke,
            dash: stroke.dash,
            left: `0,10 40,30 40,${30 + box.h} 0,${10 + box.h}`,
            right: `60,20 40,30 40,${30 + box.h} 60,${20 + box.h}`,
        }
    }),
)

const callouts = computed(() => {
    const boxes = layout.value.boxes
    const labeled = new Set<number>()
    type Raw = { boxX: number; boxY: number; text: string; tone: Tone }
    const raw: Raw[] = []

    const push = (boxX: number, boxY: number, text: string, tone: Tone) => {
        raw.push({ boxX, boxY, text, tone })
    }

    for (const box of [...boxes].filter((b) => b.row.status === 'critical').sort(byMemDesc)) {
        labeled.add(box.row.id)
        push(box.x, box.y, `${box.row.name} · ${box.row.alert_title || 'critical'}`, 'crit')
    }
    for (const box of [...boxes].filter((b) => b.row.status === 'warning').sort(byMemDesc)) {
        labeled.add(box.row.id)
        push(box.x, box.y, `${box.row.name} · ${box.row.alert_title || 'warning'}`, 'warn')
    }

    const redeployed = [...boxes]
        .filter((b) => b.row.recently_deployed && !labeled.has(b.row.id))
        .sort(byMemDesc)
    if (redeployed.length >= 1) {
        const n = redeployed.length
        const anchor = redeployed[0]
        push(
            anchor.x,
            anchor.y,
            n === 1 ? '1 service redeployed' : `${n} services redeployed`,
            'info',
        )
    }

    let heaviest: (typeof boxes)[number] | null = null
    for (const box of boxes) {
        if (!heaviest || box.row.mem_used_mb > heaviest.row.mem_used_mb) heaviest = box
    }
    if (heaviest && heaviest.row.mem_used_mb > 0 && !labeled.has(heaviest.row.id)) {
        push(
            heaviest.x,
            heaviest.y,
            `heaviest · ${formatMemMb(heaviest.row.mem_used_mb)}`,
            'mute',
        )
    }

    const chosen = raw.slice(0, MAX_CALLOUTS)
    type Placed = Raw & { x: number; y: number; w: number; h: number; display: string; paint: ReturnType<typeof calloutPaint> }
    const placed: Placed[] = []
    const ordered = [...chosen].sort((a, b) => a.boxX - b.boxX || a.boxY - b.boxY)

    const overlaps = (x: number, y: number, w: number, h: number) =>
        placed.some((p) =>
            x < p.x + p.w + CALLOUT_GAP
            && x + w + CALLOUT_GAP > p.x
            && y < p.y + p.h + CALLOUT_GAP
            && y + h + CALLOUT_GAP > p.y,
        )

    for (const item of ordered) {
        const display = displayText(item.text)
        const w = calloutWidth(item.text)
        const h = CALLOUT_H
        let x = item.boxX + 18
        let y = item.boxY - 46
        if (x + w > layout.value.width - 4) x = item.boxX + 30 - w
        if (x < 4) x = 4
        let guard = 0
        while (overlaps(x, y, w, h) && guard < 18) {
            y -= h + CALLOUT_GAP
            if (overlaps(x, y, w, h)) x += 14
            guard += 1
        }
        placed.push({
            ...item,
            x,
            y,
            w,
            h,
            display,
            paint: calloutPaint(item.tone),
        })
    }

    return placed
})

const frame = computed(() => {
    let minx = 0
    let miny = 0
    let maxx = layout.value.width
    let maxy = layout.value.height
    const grow = (x: number, y: number) => {
        minx = Math.min(minx, x)
        miny = Math.min(miny, y)
        maxx = Math.max(maxx, x)
        maxy = Math.max(maxy, y)
    }
    for (const callout of callouts.value) {
        grow(callout.x - 4, callout.y - 4)
        grow(callout.x + callout.w + 4, callout.y + callout.h + 4)
        grow(callout.boxX + 30, callout.boxY + 8)
    }
    for (const box of layout.value.boxes) {
        if (box.row.status !== 'critical') continue
        grow(box.x - 12, box.y - 8)
        grow(box.x + 72, box.y + 38)
    }
    const pad = 10
    return {
        minx: minx - pad,
        miny: miny - pad,
        width: Math.ceil(maxx - minx + pad * 2),
        height: Math.ceil(maxy - miny + pad * 2),
    }
})

const ariaLabel = computed(() => {
    const n = props.containers.length
    const critical = props.containers.filter((c) => c.status === 'critical').length
    const warning = props.containers.filter((c) => c.status === 'warning').length
    return `3D dock of ${n} service${n === 1 ? '' : 's'}; box height follows memory used. ${critical} critical, ${warning} warning.`
})

const legend = computed(() => {
    if (props.colorBy === 'memory') {
        return [
            { tone: 'ok' as Tone, label: 'Under 80% of limit', dashed: false },
            { tone: 'warn' as Tone, label: '≥ 80% or no limit', dashed: false },
            { tone: 'crit' as Tone, label: 'Critical', dashed: false },
            { tone: 'off' as Tone, label: 'Stopped', dashed: true },
        ]
    }
    if (props.colorBy === 'cpu') {
        return [
            { tone: 'ok' as Tone, label: 'Low CPU', dashed: false },
            { tone: 'info' as Tone, label: 'Active', dashed: false },
            { tone: 'warn' as Tone, label: 'Busy', dashed: false },
            { tone: 'off' as Tone, label: 'Stopped', dashed: true },
        ]
    }
    if (props.colorBy === 'nolimit') {
        return [
            { tone: 'warn' as Tone, label: 'No memory limit', dashed: false },
            { tone: 'mute' as Tone, label: 'Limited', dashed: false },
            { tone: 'off' as Tone, label: 'Stopped', dashed: true },
        ]
    }
    return [
        { tone: 'ok' as Tone, label: 'Healthy', dashed: false },
        { tone: 'warn' as Tone, label: 'Warning', dashed: false },
        { tone: 'crit' as Tone, label: 'Critical (pulses)', dashed: false },
        { tone: 'off' as Tone, label: 'Stopped', dashed: true },
        { tone: 'info' as Tone, label: 'Blue label = recent deploy', dashed: false },
    ]
})
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3">
        <div class="flex min-w-0 justify-center overflow-x-clip">
            <svg
                class="iso-dock mx-auto block h-auto max-w-full"
                :viewBox="`${frame.minx} ${frame.miny} ${frame.width} ${frame.height}`"
                role="img"
                :aria-label="ariaLabel"
                preserveAspectRatio="xMidYMid meet"
                :style="{ width: `${frame.width}px`, maxWidth: '100%', height: 'auto' }"
            >
                <polygon
                    v-for="(floor, i) in layout.floors"
                    :key="`floor-${floor.group}-${i}`"
                    :points="floor.points"
                    :fill="groupFill[floor.group]"
                    :stroke="groupStroke[floor.group]"
                    stroke-dasharray="4 4"
                />
                <g
                    v-for="box in paintedBoxes"
                    :key="box.id"
                    :transform="`translate(${box.x} ${box.y})`"
                    role="button"
                    tabindex="0"
                    :aria-label="boxTitle(box.row)"
                    class="iso-box cursor-pointer"
                    @click="selectBox(box.row.id)"
                    @keydown="onBoxKey($event, box.row.id)"
                >
                    <title>{{ boxTitle(box.row) }}</title>
                    <polygon
                        points="20,0 60,20 40,30 0,10"
                        :fill="box.pal.t"
                        :stroke="box.stroke"
                        stroke-width="0.8"
                        :stroke-dasharray="box.dash"
                    />
                    <polygon
                        :points="box.left"
                        :fill="box.pal.l"
                        :stroke="box.stroke"
                        stroke-width="0.8"
                        :stroke-dasharray="box.dash"
                    />
                    <polygon
                        :points="box.right"
                        :fill="box.pal.r"
                        :stroke="box.stroke"
                        stroke-width="0.8"
                        :stroke-dasharray="box.dash"
                    />
                    <path
                        :d="`M10 15 L10 ${15 + box.h} M20 20 L20 ${20 + box.h} M30 25 L30 ${25 + box.h} M50 25 L50 ${25 + box.h}`"
                        :stroke="box.pal.line"
                        stroke-width="1"
                        fill="none"
                    />
                    <polygon
                        class="iso-focus"
                        points="20,0 60,20 40,30 0,10"
                    />
                </g>
                <polygon
                    v-for="box in layout.boxes.filter((b) => b.row.status === 'critical')"
                    :key="`ring-${box.id}`"
                    :points="`${box.x + 20},${box.y - 6} ${box.x + 70},${box.y + 20} ${box.x + 40},${box.y + 36} ${box.x - 10},${box.y + 10}`"
                    fill="none"
                    stroke="var(--etat-erreur)"
                    stroke-width="2"
                    class="iso-ring"
                />
                <text
                    v-for="(label, i) in layout.labels"
                    :key="`label-${label.group}-${i}`"
                    :x="label.x"
                    :y="label.y"
                    :fill="groupText[label.group]"
                    :font-size="label.text.includes('·') ? 12 : 10.5"
                    :font-weight="label.text.includes('·') ? 600 : 500"
                    font-family="IBM Plex Sans, ui-sans-serif, system-ui, sans-serif"
                    :transform="`rotate(26.57 ${label.x} ${label.y})`"
                >
                    {{ label.text }}
                </text>
                <g v-for="(callout, i) in callouts" :key="`callout-${i}`">
                    <line
                        :x1="callout.boxX + 30"
                        :y1="callout.boxY + 8"
                        :x2="callout.x + 10"
                        :y2="callout.y + callout.h"
                        :stroke="callout.paint.stroke"
                        stroke-width="1.5"
                    />
                    <rect
                        :x="callout.x"
                        :y="callout.y"
                        :width="callout.w"
                        :height="callout.h"
                        rx="4"
                        :fill="callout.paint.fill"
                        :stroke="callout.paint.stroke"
                    />
                    <circle
                        :cx="callout.x + 10"
                        :cy="callout.y + 11"
                        r="3.5"
                        :fill="callout.paint.dot"
                    />
                    <text
                        :x="callout.x + 18"
                        :y="callout.y + 15"
                        :fill="callout.paint.text"
                        font-size="11.5"
                        font-weight="500"
                        font-family="IBM Plex Sans, ui-sans-serif, system-ui, sans-serif"
                    >
                        {{ callout.display }}
                    </text>
                </g>
            </svg>
        </div>
        <div class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2 text-xs text-doux">
            <span
                v-for="item in legend"
                :key="item.label"
                class="inline-flex items-center gap-1.5"
            >
                <span
                    class="h-3 w-3 rounded-sm"
                    :class="item.dashed ? 'border border-dashed border-faible bg-transparent' : ''"
                    :style="item.dashed ? undefined : { background: palette(item.tone).l }"
                />
                {{ item.label }}
            </span>
            <span class="ml-auto text-faible">Height: √ memory (50 MiB ≈ 15 px · 1 GiB ≈ 46 px)</span>
        </div>
    </div>
</template>

<style scoped>
.iso-ring {
    animation: iso-pulse 1.6s ease-in-out infinite;
}
.iso-box {
    outline: none;
}
.iso-focus {
    fill: none;
    stroke: var(--focus);
    stroke-width: 2.4;
    opacity: 0;
    pointer-events: none;
}
.iso-box:focus-visible .iso-focus {
    opacity: 1;
}
@keyframes iso-pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.25; }
}
@media (prefers-reduced-motion: reduce) {
    .iso-ring { animation: none; }
}
</style>
