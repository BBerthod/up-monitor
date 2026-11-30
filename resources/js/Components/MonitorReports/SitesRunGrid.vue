<script setup lang="ts">
// "Sites over time": one row per site, one column per full run (oldest left).
// A cell is coloured by the site's status in that run, but colour is never the
// only cue: every cell has a title and screen-reader text (alias, date, status),
// the warning cell is outlined where the others are filled, and a legend sits
// under the grid. The grid scrolls in its own container; the alias column
// stays on the left, and each column header opens the run.
import { Link } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
    cellKind,
    formatRunDate,
    runDayOfMonth,
    runMonth,
    runMonthYear,
    statusLabel,
    type CellKind,
    type ReportGrid,
} from '@/Types/monitorReports'

const props = defineProps<{
    grid: ReportGrid
}>()

const CELL_CLASS: Record<CellKind, string> = {
    crit: 'bg-[var(--danger)]',
    high: 'bg-[var(--alerte)]',
    warn: 'border-2 border-[var(--etat-avert)] bg-[color-mix(in_srgb,var(--etat-avert)_25%,transparent)]',
    ok: 'bg-[color-mix(in_srgb,var(--succes)_55%,transparent)]',
    other: 'bg-[color-mix(in_srgb,var(--faible)_45%,transparent)]',
    // Dashed and clearly drawn, so the legend swatch is still told apart from the filled 'other' cell.
    none: 'border border-dashed border-[color-mix(in_srgb,var(--faible)_70%,transparent)]',
}

const legend: Array<{ kind: CellKind; label: string }> = [
    { kind: 'crit', label: 'Critical' },
    { kind: 'high', label: 'High' },
    { kind: 'warn', label: 'Warning' },
    { kind: 'ok', label: 'OK' },
    { kind: 'other', label: 'Other status' },
    { kind: 'none', label: 'Not in the run' },
]

const columns = computed(() =>
    props.grid.runs.map((run) => ({
        id: run.id,
        href: route('monitor-reports.show', run.id),
        day: runDayOfMonth(run.run_at),
        label: `Open the run of ${formatRunDate(run.run_at)}`,
    })),
)

// Month headers span the consecutive runs of the same month.
const months = computed(() => {
    const groups: Array<{ key: string; label: string; span: number }> = []
    for (const run of props.grid.runs) {
        const key = runMonthYear(run.run_at)
        const last = groups[groups.length - 1]
        if (last && last.key === key) last.span += 1
        else groups.push({ key, label: runMonth(run.run_at), span: 1 })
    }
    return groups
})

const rows = computed(() =>
    props.grid.sites.map((site) => ({
        alias: site.alias,
        href: site.site_id === null ? null : route('sites.show', site.site_id),
        cells: site.statuses.map((status, i) => {
            const kind = cellKind(status)
            const date = formatRunDate(props.grid.runs[i]?.run_at ?? '')
            const label = status === null ? `${site.alias}, ${date}: not in this run` : `${site.alias}, ${date}: ${statusLabel(status)}`
            return { key: `${site.alias}-${props.grid.runs[i]?.id ?? i}`, kind, label, className: CELL_CLASS[kind] }
        }),
    })),
)

// The newest runs are on the right: open the grid scrolled all the way right, and say so
// when older runs sit out of view. The alias column is sticky, so it stays put.
const region = ref<HTMLElement | null>(null)
const siteCol = ref<HTMLElement | null>(null)
const overflowing = ref(false)
// Width of the sticky "Site" column (it follows the longest alias): month labels and the
// focus scrolling keep clear of it through this CSS variable and the same number.
const siteColWidth = ref(0)
let observer: ResizeObserver | null = null
let focusFrame = 0

function measure() {
    const el = region.value
    overflowing.value = el !== null && el.scrollWidth > el.clientWidth + 1
    siteColWidth.value = siteCol.value?.offsetWidth ?? 0
}

const regionStyle = computed(() => ({
    '--site-col-w': `${siteColWidth.value}px`,
    scrollPaddingLeft: 'var(--site-col-w)',
}))

// A focused link must be fully visible: not cut on the right, not under the sticky "Site" column.
// The browser's own scroll on focus leaves it short, so this settles it a frame later, from the
// rectangles (the listener is on the scroll container only: it goes with it).
function revealFocused(event: FocusEvent) {
    const el = region.value
    const link = event.target
    if (!el || !(link instanceof HTMLElement) || link === el || link.closest('th[scope="row"]')) return
    cancelAnimationFrame(focusFrame)
    focusFrame = requestAnimationFrame(() => {
        const box = el.getBoundingClientRect()
        const rect = link.getBoundingClientRect()
        const left = box.left + el.clientLeft + siteColWidth.value
        const right = box.left + el.clientLeft + el.clientWidth
        if (rect.left < left) el.scrollLeft -= left - rect.left
        else if (rect.right > right) el.scrollLeft += rect.right - right
    })
}

function showNewest() {
    const el = region.value
    if (el) el.scrollLeft = el.scrollWidth
    measure()
}

onMounted(() => {
    showNewest()
    if (region.value && typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(measure)
        observer.observe(region.value)
        if (siteCol.value) observer.observe(siteCol.value)
    }
    measure()
})
onBeforeUnmount(() => {
    observer?.disconnect()
    cancelAnimationFrame(focusFrame)
})
// A new period brings a new set of runs.
watch(() => props.grid, () => { void nextTick(showNewest) })

// The "Site" column is as wide as the longest alias, capped at 7 / 11 / 18 rem (whole column:
// the cap leaves out the 12 px right padding and the 1 px border). Longer aliases are truncated.
const aliasCap = 'max-w-[calc(7rem_-_13px)] sm:max-w-[calc(11rem_-_13px)] lg:max-w-[calc(18rem_-_13px)]'

// Drawn inside the element (negative offset): the scroll container clips an outside ring on the left,
// and the day header sits 28 px wide between the month label and the cells. The ring itself comes from
// the global :focus-visible rule of app.css, which is unlayered and wins over a plain utility: hence "!".
const focusRing = 'focus-visible:-outline-offset-2!'
</script>

<template>
    <div class="min-w-0">
        <div
            ref="region"
            :class="['relative overflow-x-auto', focusRing]"
            :style="regionStyle"
            role="region"
            aria-label="Site status per run, scrolls horizontally"
            tabindex="0"
            @focusin="revealFocused"
        >
            <table class="border-separate border-spacing-0 text-xs">
                <caption class="sr-only">Status of each site in the latest full runs, oldest run first</caption>
                <thead>
                    <tr>
                        <th ref="siteCol" scope="col" rowspan="2" class="sticky left-0 z-10 border-r border-border bg-[var(--verre-repli)] py-1 pr-3 text-left align-bottom font-medium text-text-muted">
                            Site
                        </th>
                        <th
                            v-for="month in months"
                            :key="month.key"
                            scope="colgroup"
                            :colspan="month.span"
                            :title="month.key"
                            :class="month.span > 1 ? 'px-1.5 text-left' : 'px-0 text-center text-xs'"
                            class="whitespace-nowrap border-l border-border pb-0.5 font-medium text-text-muted"
                        >
                            <!-- Several columns: the label sticks right of the "Site" column while any of them is in view. -->
                            <span v-if="month.span > 1" class="sticky inline-block left-[calc(var(--site-col-w)_+_6px)]">{{ month.label }}</span>
                            <template v-else>{{ month.label }}</template>
                        </th>
                    </tr>
                    <tr>
                        <th v-for="column in columns" :key="column.id" scope="col" class="p-0 font-normal">
                            <Link
                                :href="column.href"
                                :aria-label="column.label"
                                :title="column.label"
                                :class="['block px-0.5 py-1 text-center font-mono tabular-nums text-text-secondary hover:text-text-primary hover:underline', focusRing]"
                            >{{ column.day }}</Link>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.alias">
                        <th scope="row" class="sticky left-0 z-10 border-r border-border bg-[var(--verre-repli)] py-0.5 pr-3 text-left font-medium">
                            <Link
                                v-if="row.href"
                                :href="row.href"
                                :title="row.alias"
                                :class="['block truncate px-1 py-0.5 font-mono text-text-primary hover:underline', aliasCap, focusRing]"
                            >{{ row.alias }}</Link>
                            <span v-else :class="['block truncate px-1 py-0.5 font-mono text-text-secondary', aliasCap]" :title="row.alias">{{ row.alias }}</span>
                        </th>
                        <td v-for="cell in row.cells" :key="cell.key" :title="cell.label" class="p-0.5">
                            <span class="block h-6 w-6 rounded-sm" :class="cell.className" aria-hidden="true" />
                            <span class="sr-only">{{ cell.label }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="overflowing" class="mt-2 text-xs text-text-muted">Showing the newest runs. Scroll sideways for earlier ones.</p>

        <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-secondary" aria-label="Legend">
            <li v-for="item in legend" :key="item.kind" class="flex items-center gap-1.5">
                <span class="block h-3 w-3 shrink-0 rounded-sm" :class="CELL_CLASS[item.kind]" aria-hidden="true" />
                {{ item.label }}
            </li>
        </ul>
    </div>
</template>
