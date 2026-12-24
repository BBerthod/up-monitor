<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { squarify } from '@/lib/treemap'
import {
    CONTAINER_GROUP_LABELS,
    CONTAINER_GROUP_ORDER,
    formatMemMb,
    type ContainerGroup,
    type ContainerRow,
} from '@/Types/containers'
import { GROUP_TINT } from './groupTints'

const props = defineProps<{
    containers: ContainerRow[]
}>()

const emit = defineEmits<{
    select: [id: number]
}>()

const rootEl = ref<HTMLElement | null>(null)
const size = ref({ w: 640, h: 360 })
let observer: ResizeObserver | null = null

onMounted(() => {
    if (!rootEl.value || typeof ResizeObserver === 'undefined') return
    observer = new ResizeObserver((entries) => {
        const entry = entries[0]
        if (!entry) return
        const w = entry.contentRect.width
        const h = entry.contentRect.height
        if (w > 0 && h > 0) size.value = { w, h }
    })
    observer.observe(rootEl.value)
})

onUnmounted(() => {
    observer?.disconnect()
})

const groupFill = Object.fromEntries(
    CONTAINER_GROUP_ORDER.map((group) => [
        group,
        `color-mix(in srgb, ${GROUP_TINT[group]} 22%, transparent)`,
    ]),
) as Record<ContainerGroup, string>

interface TileMeta {
    id: string
    name: string
    value: number
    group: ContainerGroup
    limit: number | null
    ratio: number | null
    critical: boolean
    warning: boolean
    others: number
}

const MIN_VISIBLE = 12
const OTHERS_CAP_RATIO = 0.15
/** Advance of a 12px IBM Plex Mono character, and the padding plus border of a tile. */
const CHAR_W = 7.2
const TILE_PADDING = 20

const tiles = computed(() => {
    const ranked = [...props.containers]
        .filter((row) => row.mem_used_mb > 0)
        .sort((a, b) => b.mem_used_mb - a.mem_used_mb)

    const total = ranked.reduce((acc, row) => acc + row.mem_used_mb, 0)
    const pinned = new Set(
        ranked
            .filter((row) => row.status === 'critical' || row.status === 'warning')
            .map((row) => row.id),
    )

    const visible: ContainerRow[] = []
    const visibleIds = new Set<number>()
    for (const row of ranked) {
        if (visible.length < MIN_VISIBLE || pinned.has(row.id)) {
            visible.push(row)
            visibleIds.add(row.id)
        }
    }

    let rest = ranked.filter((row) => !visibleIds.has(row.id))
    const restSum = () => rest.reduce((acc, row) => acc + row.mem_used_mb, 0)
    const largestVisible = () => Math.max(0, ...visible.map((row) => row.mem_used_mb))

    while (rest.length > 0) {
        const sum = restSum()
        const largest = largestVisible()
        if (sum < largest || sum <= total * OTHERS_CAP_RATIO) break
        const next = rest[0]
        visible.push(next)
        visibleIds.add(next.id)
        rest = rest.slice(1)
    }

    const items: TileMeta[] = visible.map((row) => ({
        id: String(row.id),
        name: row.name,
        value: row.mem_used_mb,
        group: row.group,
        limit: row.mem_limit_mb,
        ratio: row.mem_ratio,
        critical: row.status === 'critical',
        warning: row.status === 'warning',
        others: 0,
    }))

    if (rest.length > 0) {
        items.push({
            id: 'others',
            name: `${rest.length} others`,
            value: restSum(),
            group: rest[0].group,
            limit: null,
            ratio: null,
            critical: false,
            warning: false,
            others: rest.length,
        })
    }

    const rects = squarify(
        items.map((item) => ({ id: item.id, value: item.value })),
        size.value.w,
        size.value.h,
    )
    const byId = new Map(items.map((item) => [item.id, item]))
    const gap = 3

    return rects.map((rect) => {
        const meta = byId.get(rect.id)!
        const isOthers = meta.others > 0
        const noLimit = !isOthers && meta.limit == null
        const warn = !isOthers && (meta.warning || (meta.ratio ?? 0) >= 0.8)
        const bg = isOthers
            ? 'var(--surface-2)'
            : groupFill[meta.group]
        let border = '1px solid var(--bord)'
        let note = ''
        if (noLimit) {
            border = `1.5px dashed ${GROUP_TINT[meta.group]}`
            note = 'no limit'
        }
        if (warn) {
            border = '2px solid var(--etat-avert)'
            note = meta.warning && (meta.ratio ?? 0) < 0.8
                ? 'warning'
                : `${Math.round((meta.ratio ?? 0) * 100)}% of limit`
        }
        if (meta.critical) {
            border = '2px solid var(--etat-erreur)'
            note = 'critical'
        }
        const w = Math.max(0, rect.w - gap)
        const h = Math.max(0, rect.h - gap)
        const show = w > 64 && h > 34
        const usedLabel = formatMemMb(meta.value)
        const limitLabel = meta.limit != null && meta.limit > 0 ? ` / ${formatMemMb(meta.limit)}` : ''
        // A figure is written whole or not at all: with its limit, alone, or left to the tooltip.
        const fits = (label: string) => label.length * CHAR_W <= w - TILE_PADDING
        const valueLabel = fits(usedLabel + limitLabel) ? usedLabel + limitLabel : usedLabel
        // Two lines need 52 px with the padding: below that, the name alone.
        const showValue = show && h > 52 && fits(valueLabel)
        const showNote = Boolean(note) && w > 100 && h > 92
        // The name takes the lines left over, so services of one project can be told apart. A tile too
        // narrow for its longest word would cut it in two: one line there.
        const wordsFit = meta.name.split(/(?<=-)|\s/).every(fits)
        const nameLines = !wordsFit ? 1 : Math.max(1, Math.min(3, Math.floor((h - TILE_PADDING - (showValue ? 18 : 0) - (showNote ? 18 : 0)) / 18)))
        return {
            ...rect,
            w,
            h,
            meta,
            bg,
            border,
            note,
            show,
            showValue,
            showNote,
            isOthers,
            fs: w > 150 && h > 60 ? 13 : 12,
            valueLabel,
            nameLines,
            title: isOthers
                ? `${meta.name} · ${formatMemMb(meta.value)}`
                : `${meta.name} · ${formatMemMb(meta.value)}${noLimit ? ' · no limit' : meta.limit ? ` of ${formatMemMb(meta.limit)}` : ''}`,
        }
    })
})

const overflowPills = computed(() =>
    tiles.value
        .filter((tile) =>
            !tile.isOthers
            && (tile.meta.critical || tile.meta.warning)
            && (tile.w < 64 || tile.h < 36),
        )
        .map((tile) => {
            const used = formatMemMb(tile.meta.value)
            const mem = tile.meta.limit != null && tile.meta.limit > 0
                ? `${used} / ${formatMemMb(tile.meta.limit)}`
                : used
            const tone = tile.meta.critical ? 'Critical' : 'Warning'
            return {
                id: tile.meta.id,
                critical: tile.meta.critical,
                label: `${tone} · ${tile.meta.name} · ${mem}`,
            }
        }),
)

function selectTile(id: string) {
    const n = Number(id)
    if (!Number.isFinite(n)) return
    emit('select', n)
}

function onTileClick(isOthers: boolean, id: string) {
    if (isOthers) return
    selectTile(id)
}

function onTileKey(event: KeyboardEvent, isOthers: boolean, id: string) {
    if (isOthers) return
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        selectTile(id)
    }
}

// The legend names only the colours on screen.
const groups = computed(() => CONTAINER_GROUP_ORDER.filter((group) => tiles.value.some((tile) => !tile.isOthers && tile.meta.group === group)))

const totalMem = computed(() => props.containers.reduce((acc, row) => acc + Math.max(0, row.mem_used_mb), 0))

const ariaLabel = computed(() => {
    const top = [...props.containers].sort((a, b) => b.mem_used_mb - a.mem_used_mb)[0]
    const biggest = top ? `${top.name} ${formatMemMb(top.mem_used_mb)}` : 'none'
    return `Memory treemap of ${props.containers.length} service${props.containers.length === 1 ? '' : 's'}, ${formatMemMb(totalMem.value)} total. Largest: ${biggest}.`
})
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3">
        <div class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1">
            <p class="text-xs text-faible">area = memory used · {{ formatMemMb(totalMem) }}</p>
            <div class="ml-auto flex min-w-0 flex-wrap gap-3 text-xs text-doux">
                <span
                    v-for="group in groups"
                    :key="group"
                    class="inline-flex items-center gap-1.5"
                >
                    <span class="h-2.5 w-2.5 rounded-sm" :style="{ background: GROUP_TINT[group] }" />
                    {{ CONTAINER_GROUP_LABELS[group] }}
                </span>
            </div>
        </div>
        <div
            ref="rootEl"
            class="relative w-full min-w-0"
            style="aspect-ratio: 16 / 9; min-height: 180px"
            role="img"
            :aria-label="ariaLabel"
        >
            <div
                v-for="tile in tiles"
                :key="tile.meta.id"
                class="absolute box-border flex flex-col gap-0.5 overflow-hidden rounded-sm p-1.5 sm:p-2"
                :style="{
                    left: `${tile.x}px`,
                    top: `${tile.y}px`,
                    width: `${tile.w}px`,
                    height: `${tile.h}px`,
                    background: tile.bg,
                    border: tile.border,
                }"
                :title="tile.title"
                :role="tile.isOthers ? undefined : 'button'"
                :tabindex="tile.isOthers ? undefined : 0"
                @click="onTileClick(tile.isOthers, tile.meta.id)"
                @keydown="onTileKey($event, tile.isOthers, tile.meta.id)"
            >
                <span
                    v-if="tile.show"
                    class="line-clamp-(--lignes) shrink-0 font-mono leading-[18px] text-texte"
                    :style="{ fontSize: `${tile.fs}px`, '--lignes': tile.nameLines }"
                    :class="[tile.isOthers ? 'text-doux' : '', tile.nameLines > 1 ? '[overflow-wrap:anywhere]' : 'break-all']"
                >{{ tile.meta.name }}</span>
                <span v-if="tile.showValue" class="block shrink-0 whitespace-nowrap font-mono text-xs text-doux">{{ tile.valueLabel }}</span>
                <span v-if="tile.showNote" class="mt-auto truncate text-xs text-doux">{{ tile.note }}</span>
            </div>
        </div>
        <div v-if="overflowPills.length > 0" class="flex min-w-0 flex-wrap gap-2">
            <button
                v-for="pill in overflowPills"
                :key="`pill-${pill.id}`"
                type="button"
                class="inline-flex min-w-0 items-center rounded-controle border px-2.5 py-1 text-left text-xs"
                :class="pill.critical
                    ? 'border-etat-erreur bg-danger-fond text-danger'
                    : 'border-etat-avert bg-alerte-fond text-alerte'"
                @click="selectTile(pill.id)"
            >
                {{ pill.label }}
            </button>
        </div>
        <p class="text-xs text-faible">
            Dashed outline: no memory limit. Amber outline: above 80% of the limit. Red outline: critical alert.
        </p>
    </div>
</template>
