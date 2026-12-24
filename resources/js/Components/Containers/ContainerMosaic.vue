<script setup lang="ts">
import { computed, ref } from 'vue'
import {
    CONTAINER_GROUP_LABELS,
    CONTAINER_GROUP_ORDER,
    formatCpuPercent,
    formatMemMb,
    isContainerRunning,
    type ContainerRow,
    type ContainerStatus,
} from '@/Types/containers'
import { splitName } from '@/lib/truncate'
import { GROUP_TINT } from './groupTints'

const props = defineProps<{
    containers: ContainerRow[]
}>()

const emit = defineEmits<{
    select: [id: number]
}>()

type FilterKey = 'all' | 'critical' | 'warning' | 'nolimit' | 'stopped'
type SortKey = 'group-memory' | 'memory' | 'cpu' | 'ratio'

const filter = ref<FilterKey>('all')
const sort = ref<SortKey>('group-memory')
const query = ref('')

function matchesFilter(row: ContainerRow, key: FilterKey): boolean {
    if (key === 'all') return true
    if (key === 'critical') return row.status === 'critical'
    if (key === 'warning') return row.status === 'warning'
    if (key === 'nolimit') return row.mem_limit_mb == null
    return !isContainerRunning(row) || row.status === 'stopped'
}

function matchesQuery(row: ContainerRow, q: string): boolean {
    if (!q) return true
    const hay = `${row.name} ${row.project ?? ''} ${row.key} ${row.image ?? ''}`.toLowerCase()
    return hay.includes(q)
}

const normalizedQuery = computed(() => query.value.trim().toLowerCase())

const visible = computed(() => {
    const q = normalizedQuery.value
    const list = props.containers.filter(
        (row) => matchesFilter(row, filter.value) && matchesQuery(row, q),
    )
    const sorted = [...list]
    if (sort.value === 'cpu') {
        sorted.sort((a, b) => b.cpu_percent - a.cpu_percent || a.name.localeCompare(b.name))
    } else if (sort.value === 'ratio') {
        sorted.sort((a, b) => {
            const ar = a.mem_ratio
            const br = b.mem_ratio
            if (ar == null && br == null) return b.mem_used_mb - a.mem_used_mb
            if (ar == null) return 1
            if (br == null) return -1
            return br - ar
        })
    } else {
        sorted.sort((a, b) => b.mem_used_mb - a.mem_used_mb || a.name.localeCompare(b.name))
    }
    return sorted
})

const counts = computed(() => ({
    all: props.containers.length,
    critical: props.containers.filter((row) => row.status === 'critical').length,
    warning: props.containers.filter((row) => row.status === 'warning').length,
    nolimit: props.containers.filter((row) => row.mem_limit_mb == null).length,
    stopped: props.containers.filter((row) => !isContainerRunning(row) || row.status === 'stopped').length,
}))

function statusRank(status: ContainerStatus): number {
    if (status === 'critical') return 4
    if (status === 'warning') return 3
    if (status === 'stale') return 2
    if (status === 'stopped') return 1
    return 0
}

function worstOf(rows: ContainerRow[]): { label: string; tone: 'ok' | 'warn' | 'crit' } {
    let worst: ContainerStatus = 'ok'
    let warnN = 0
    for (const row of rows) {
        if (statusRank(row.status) > statusRank(worst)) worst = row.status
        if (row.status === 'warning') warnN += 1
        if (!isContainerRunning(row)) warnN += 1
    }
    if (worst === 'critical') return { label: 'Worst: critical', tone: 'crit' }
    if (worst === 'warning' || warnN > 0) {
        const n = rows.filter((row) => row.status === 'warning' || !isContainerRunning(row)).length
        return { label: n > 0 ? `Worst: warning (${n})` : 'Worst: warning', tone: 'warn' }
    }
    return { label: 'All healthy', tone: 'ok' }
}

const groups = computed(() => {
    return CONTAINER_GROUP_ORDER.map((group) => {
        const rows = visible.value.filter((row) => row.group === group)
        const running = rows.filter((row) => isContainerRunning(row))
        const stopped = rows.length - running.length
        const mem = running.reduce((acc, row) => acc + row.mem_used_mb, 0)
        const cpu = running.reduce((acc, row) => acc + row.cpu_percent, 0)
        const nolimit = running.filter((row) => row.mem_limit_mb == null).length
        const worst = worstOf(rows)
        return {
            group,
            label: CONTAINER_GROUP_LABELS[group],
            color: GROUP_TINT[group],
            rows,
            mem,
            cpu,
            nolimit,
            running: running.length,
            stopped,
            worst,
        }
    }).filter((group) => group.rows.length > 0)
})

function tileStyle(row: ContainerRow): {
    bg: string
    border: string
    dashed: boolean
    memColor: string
    bar: number
    barColor: string
} {
    const ratio = row.mem_ratio
    const stopped = !isContainerRunning(row)
    const warn = (ratio ?? 0) >= 0.8
    const crit = row.status === 'critical'
    let bg = 'transparent'
    let border = 'var(--bord)'
    let memColor = 'var(--doux)'
    let barColor = 'var(--doux)'
    let dashed = false
    if (warn) {
        bg = 'color-mix(in srgb, var(--etat-avert) 10%, transparent)'
        border = 'color-mix(in srgb, var(--etat-avert) 60%, transparent)'
        memColor = 'var(--alerte)'
        barColor = 'var(--etat-avert)'
    }
    if (crit) {
        bg = 'color-mix(in srgb, var(--etat-erreur) 10%, transparent)'
        border = 'var(--etat-erreur)'
        memColor = 'var(--danger)'
        barColor = 'var(--etat-erreur)'
    }
    if (stopped) {
        bg = 'transparent'
        border = 'color-mix(in srgb, var(--faible) 60%, transparent)'
        dashed = true
        memColor = 'var(--faible)'
        barColor = 'var(--faible)'
    }
    if (row.mem_limit_mb == null && !stopped) {
        barColor = 'color-mix(in srgb, var(--etat-avert) 55%, transparent)'
    }
    const bar = stopped
        ? 0
        : row.mem_limit_mb != null && row.mem_limit_mb > 0
            ? Math.min(100, Math.round((ratio ?? 0) * 100))
            : Math.min(100, Math.round((row.mem_used_mb / Math.max(1, maxMem.value)) * 100))
    return { bg, border, dashed, memColor, bar, barColor }
}

const maxMem = computed(() => {
    let max = 1
    for (const row of props.containers) if (row.mem_used_mb > max) max = row.mem_used_mb
    return max
})

// The CPU line already says "stopped": a stopped service has no second line.
function memParts(row: ContainerRow): { amount: string; ratio: string } | null {
    if (!isContainerRunning(row)) return null
    const ratio = row.mem_limit_mb != null && row.mem_ratio != null
        ? `${Math.round(row.mem_ratio * 100)}%`
        : 'no limit'
    return { amount: formatMemMb(row.mem_used_mb), ratio }
}

// The project may be ellipsised in a narrow tile; the CPU value never is. A service named after its
// project ("velo-lumen-web" in "velo-lumen") does not repeat it.
function cpuParts(row: ContainerRow): { project: string | null; value: string } {
    const value = isContainerRunning(row) ? `CPU ${formatCpuPercent(row.cpu_percent)}` : 'stopped'
    return row.project && !row.name.startsWith(row.project) ? { project: row.project, value: `· ${value}` } : { project: null, value }
}

function onTileKey(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        emit('select', id)
    }
}

const chips: { key: FilterKey; label: string }[] = [
    { key: 'all', label: 'All' },
    { key: 'critical', label: 'Critical' },
    { key: 'warning', label: 'Warning' },
    { key: 'nolimit', label: 'No limit' },
    { key: 'stopped', label: 'Stopped' },
]

const sortOptions: { key: SortKey; label: string }[] = [
    { key: 'group-memory', label: 'Group, then memory' },
    { key: 'memory', label: 'Memory' },
    { key: 'cpu', label: 'CPU' },
    { key: 'ratio', label: 'Memory / limit' },
]
</script>

<template>
    <div class="flex min-w-0 flex-col gap-4 overflow-x-clip">
        <div class="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
            <button
                v-for="chip in chips"
                :key="chip.key"
                type="button"
                class="puce-tactile inline-flex h-8 items-center gap-2 rounded-controle border px-3 text-sm transition-opacity"
                :class="filter === chip.key
                    ? 'border-accent bg-accent-fond text-accent'
                    : 'border-bord bg-transparent text-texte'"
                :aria-pressed="filter === chip.key"
                @click="filter = chip.key"
            >
                <span
                    class="h-2 w-2 rounded-full"
                    :style="{
                        background: chip.key === 'critical'
                            ? 'var(--etat-erreur)'
                            : chip.key === 'warning'
                                ? 'var(--etat-avert)'
                                : chip.key === 'nolimit'
                                    ? 'color-mix(in srgb, var(--etat-avert) 55%, transparent)'
                                    : chip.key === 'stopped'
                                        ? 'var(--faible)'
                                        : 'var(--doux)',
                    }"
                />
                {{ chip.label }}
                <span class="font-mono" :class="filter === chip.key ? 'text-texte' : 'text-doux'">{{ counts[chip.key] }}</span>
            </button>
            </div>
            <div class="flex min-w-0 flex-wrap items-center gap-2">
                <label for="container-mosaic-sort" class="text-xs text-doux">Sort by</label>
                <select
                    id="container-mosaic-sort"
                    v-model="sort"
                    class="h-8 rounded-controle border border-bord bg-surface px-2 text-sm text-texte max-sm:min-h-11"
                >
                    <option v-for="option in sortOptions" :key="option.key" :value="option.key">
                        {{ option.label }}
                    </option>
                </select>
                <input
                    v-model="query"
                    type="search"
                    placeholder="Filter a service"
                    aria-label="Filter a service"
                    class="h-8 w-40 min-w-0 rounded-controle border border-bord bg-surface px-2.5 text-sm text-texte max-sm:min-h-11"
                >
            </div>
        </div>

        <div class="flex min-w-0 flex-col gap-4">
            <section
                v-for="group in groups"
                :key="group.group"
                class="flex min-w-0 flex-col gap-3 carte p-3 sm:p-4"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="h-2.5 w-2.5 rounded-sm" :style="{ background: group.color }" />
                    <h2 class="text-[15px] font-semibold text-texte">{{ group.label }}</h2>
                    <span class="text-[12.5px] text-doux">
                        services
                        <span class="font-mono text-texte">
                            {{ group.running }}<template v-if="group.stopped"> + {{ group.stopped }} stopped</template>
                        </span>
                    </span>
                    <span class="text-[12.5px] text-doux">
                        memory <span class="font-mono text-texte">{{ formatMemMb(group.mem) }}</span>
                    </span>
                    <span class="text-[12.5px] text-doux">
                        CPU <span class="font-mono text-texte">{{ Math.round(group.cpu) }}%</span>
                    </span>
                    <span class="text-[12.5px] text-doux">
                        no limit
                        <span class="font-mono" :class="group.nolimit ? 'text-alerte' : 'text-doux'">{{ group.nolimit }}</span>
                    </span>
                    <span
                        class="ml-auto inline-flex items-center rounded-sm px-2 py-0.5 text-xs font-medium"
                        :class="{
                            'bg-danger-fond text-danger': group.worst.tone === 'crit',
                            'bg-alerte-fond text-alerte': group.worst.tone === 'warn',
                            'bg-succes-fond text-succes': group.worst.tone === 'ok',
                        }"
                    >{{ group.worst.label }}</span>
                </div>
                <div class="grid min-w-0 grid-cols-[repeat(auto-fill,minmax(min(100%,7.5rem),1fr))] gap-1.5">
                    <button
                        v-for="row in group.rows"
                        :key="row.id"
                        type="button"
                        class="relative flex h-[86px] min-w-0 flex-col gap-1 overflow-hidden rounded-sm px-1.5 pt-1.5 pb-2.5 text-left leading-none text-texte"
                        :style="{
                            background: tileStyle(row).bg,
                            border: `${tileStyle(row).dashed ? '1px dashed' : '1px solid'} ${tileStyle(row).border}`,
                        }"
                        :title="`${row.project ? `${row.project} / ` : ''}${row.name} · ${formatMemMb(row.mem_used_mb)}${row.mem_limit_mb ? ` of ${formatMemMb(row.mem_limit_mb)}` : ' · no limit'} · CPU ${formatCpuPercent(row.cpu_percent)}`"
                        @click="emit('select', row.id)"
                        @keydown="onTileKey($event, row.id)"
                    >
                        <!-- Two lines: the services of a project share the first one and differ on the second. -->
                        <span class="block min-w-0 font-mono text-xs font-medium leading-tight text-texte" :title="row.name">
                            <span v-if="splitName(row.name).head" class="block truncate">{{ splitName(row.name).head }}</span>
                            <span class="block truncate">{{ splitName(row.name).tail }}</span>
                        </span>
                        <span class="flex min-w-0 gap-1 text-xs leading-none text-doux">
                            <span v-if="cpuParts(row).project" class="min-w-0 truncate">{{ cpuParts(row).project }}</span>
                            <span class="shrink-0 tabular-nums">{{ cpuParts(row).value }}</span>
                        </span>
                        <span
                            v-if="memParts(row)"
                            class="flex min-w-0 justify-between gap-1 whitespace-nowrap text-xs leading-none tabular-nums"
                            :style="{ color: tileStyle(row).memColor }"
                        >
                            <span>{{ memParts(row)?.amount }}</span>
                            <span>{{ memParts(row)?.ratio }}</span>
                        </span>
                        <span class="absolute inset-x-0 bottom-0 h-1 bg-piste">
                            <span
                                class="block h-1"
                                :style="{ width: `${tileStyle(row).bar}%`, background: tileStyle(row).barColor }"
                            />
                        </span>
                    </button>
                </div>
            </section>
            <p v-if="groups.length === 0" class="text-sm text-doux">No services match these filters.</p>
        </div>
    </div>
</template>
