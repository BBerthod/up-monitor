<script setup lang="ts">
import { computed, ref } from 'vue'
import { Bouton } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { TONE_TEXT, containerState } from '@/lib/state'
import {
    CONTAINER_GROUP_LABELS,
    formatMemMb,
    type ContainerRow,
} from '@/Types/containers'

const props = defineProps<{
    containers: ContainerRow[]
}>()

const emit = defineEmits<{
    select: [id: number]
}>()

// Trouble first, then the largest: a critical service that uses no memory must not close the list.
const RANK: Record<string, number> = { critical: 0, warning: 1, stale: 2, stopped: 3 }
const rows = computed(() =>
    [...props.containers].sort((a, b) =>
        (RANK[a.status] ?? 4) - (RANK[b.status] ?? 4) || b.mem_used_mb - a.mem_used_mb || a.name.localeCompare(b.name)),
)

// Dozens of rows would bury what follows on a phone; every row in trouble stays in sight.
const PREVIEW = 10
const expanded = ref(false)
const visible = computed(() => {
    if (expanded.value) return rows.value
    const troubled = rows.value.filter((row) => row.status in RANK).length
    return rows.value.slice(0, Math.max(PREVIEW, troubled))
})

function memColor(row: ContainerRow): string {
    if ((row.mem_ratio ?? 0) >= 0.8) return 'var(--alerte)'
    return 'var(--texte)'
}

function subtitle(row: ContainerRow): string {
    const where = row.project ?? CONTAINER_GROUP_LABELS[row.group]
    if (row.mem_limit_mb == null) return `${where} · no memory limit`
    if (row.mem_ratio != null) return `${where} · ${Math.round(row.mem_ratio * 100)}% of its limit`
    return where
}

function onKey(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        emit('select', id)
    }
}
</script>

<template>
    <div class="flex min-w-0 flex-col overflow-hidden carte p-0">
        <div
            v-for="row in visible"
            :key="row.id"
            class="flex min-w-0 items-stretch border-t border-bord first:border-t-0"
        >
            <button
                type="button"
                class="grid min-h-12 min-w-0 flex-1 grid-cols-[10px_minmax(0,1fr)_64px] items-center gap-2.5 px-3.5 py-2.5 text-left focus-visible:-outline-offset-2"
                @click="emit('select', row.id)"
                @keydown="onKey($event, row.id)"
            >
                <StateDot
                    :tone="containerState(row.status, row.state).tone"
                    :label="`Status: ${containerState(row.status, row.state).label}`"
                />
                <span class="flex min-w-0 flex-col">
                    <span class="font-mono text-[12.5px] text-texte [overflow-wrap:anywhere]">{{ row.name }}</span>
                    <span class="text-xs text-doux [overflow-wrap:anywhere]">
                        <span
                            v-if="containerState(row.status, row.state).tone !== 'ok'"
                            class="font-medium"
                            :class="TONE_TEXT[containerState(row.status, row.state).tone]"
                        >{{ containerState(row.status, row.state).label }} · </span>{{ subtitle(row) }}
                    </span>
                </span>
                <span class="text-right font-mono text-[12.5px]" :style="{ color: memColor(row) }">
                    {{ formatMemMb(row.mem_used_mb) }}
                </span>
            </button>
        </div>
        <div v-if="visible.length < rows.length" class="border-t border-bord p-2 text-center">
            <Bouton variante="discret" @click="expanded = true">Show all {{ rows.length }} services</Bouton>
        </div>
        <p v-if="rows.length === 0" class="px-3.5 py-4 text-sm text-doux">No services.</p>
    </div>
</template>
