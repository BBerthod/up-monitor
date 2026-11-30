<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { Etiquette } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { containerState, etiquetteTon } from '@/lib/state'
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

const rows = computed(() =>
    [...props.containers].sort((a, b) => b.mem_used_mb - a.mem_used_mb || a.name.localeCompare(b.name)),
)

function memColor(row: ContainerRow): string {
    if (row.mem_limit_mb == null || (row.mem_ratio ?? 0) >= 0.8 || row.status === 'warning' || row.status === 'critical') {
        return 'var(--etat-avert)'
    }
    return 'var(--texte)'
}

function subtitle(row: ContainerRow): string {
    const group = CONTAINER_GROUP_LABELS[row.group]
    const project = row.project ? ` · ${row.project}` : ''
    if (row.mem_limit_mb == null) return `${group}${project} · no limit`
    if (row.mem_ratio != null) return `${group}${project} · ${Math.round(row.mem_ratio * 100)}%`
    return `${group}${project}`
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
            v-for="row in rows"
            :key="row.id"
            class="flex min-w-0 items-stretch border-t border-bord first:border-t-0"
        >
            <button
                type="button"
                class="grid min-h-12 min-w-0 flex-1 grid-cols-[10px_minmax(0,1fr)_64px] items-center gap-2.5 px-3.5 text-left focus-visible:-outline-offset-2"
                @click="emit('select', row.id)"
                @keydown="onKey($event, row.id)"
            >
                <StateDot
                    :tone="containerState(row.status, row.state).tone"
                    :label="`Status: ${containerState(row.status, row.state).label}`"
                />
                <span class="flex min-w-0 flex-col">
                    <span class="flex min-w-0 items-baseline gap-2">
                        <span class="min-w-0 truncate font-mono text-[12.5px] text-texte">{{ row.name }}</span>
                        <Etiquette
                            v-if="containerState(row.status, row.state).tone !== 'ok'"
                            :ton="etiquetteTon(containerState(row.status, row.state).tone)"
                            class="shrink-0 text-xs"
                        >{{ containerState(row.status, row.state).label }}</Etiquette>
                    </span>
                    <span class="truncate text-xs text-faible">{{ subtitle(row) }}</span>
                </span>
                <span class="text-right font-mono text-[12.5px]" :style="{ color: memColor(row) }">
                    {{ formatMemMb(row.mem_used_mb) }}
                </span>
            </button>
            <Link
                v-if="row.site"
                :href="route('sites.show', row.site.id)"
                class="flex min-h-12 max-w-[35%] shrink-0 items-center truncate pr-3.5 text-xs text-doux underline hover:text-texte"
                :title="`Serves ${row.site.name || row.site.domain}`"
            >{{ row.site.name || row.site.domain }}</Link>
        </div>
        <p v-if="rows.length === 0" class="px-3.5 py-4 text-sm text-doux">No services.</p>
    </div>
</template>
