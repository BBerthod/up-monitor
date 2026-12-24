<script setup lang="ts">
// Grouped ingest issues: one row per fingerprint with its occurrence count,
// first/last sighting and the resolve / ignore / reopen actions.
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, Etiquette } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { eventLevelState, etiquetteTon } from '@/lib/state'
import { formatNumber, timeAgo } from '@/lib/format'

export interface IssueItem {
    id: number
    source_id: number
    source_name: string
    type: string
    level: string
    title: string
    sample_message: string | null
    occurrences: number
    first_seen_at: string
    last_seen_at: string
    status: 'open' | 'resolved' | 'ignored'
    resolved_at: string | null
}

/** Live values pushed over the websocket, shown until the next server payload. */
export type IssueOverride = { occurrences: number; last_seen_at: string }

defineProps<{
    issues: IssueItem[]
    overrides?: Record<number, IssueOverride>
}>()

const emit = defineEmits<{ open: [issue: IssueItem] }>()

const STATUS_LABEL: Record<string, string> = {
    open: 'Open',
    resolved: 'Resolved',
    ignored: 'Ignored',
}

const isUrgent = (level: string): boolean => level === 'critical' || level === 'emergency'

const busyId = ref<number | null>(null)

const setStatus = (issue: IssueItem, status: IssueItem['status']) => {
    busyId.value = issue.id
    router.patch(
        route('events.issues.update', issue.id),
        { status },
        {
            preserveScroll: true,
            onFinish: () => {
                busyId.value = null
            },
        }
    )
}
</script>

<template>
    <ul>
        <li
            v-for="issue in issues"
            :key="issue.id"
            class="flex flex-col gap-2 border-b border-[var(--bord)] px-4 py-3 last:border-b-0 sm:flex-row sm:items-center sm:gap-4"
            :class="{ 'border-l-2 border-l-[var(--etat-erreur)] bg-[color-mix(in_srgb,var(--danger-fond)_30%,transparent)] pl-3.5': issue.status === 'open' && isUrgent(issue.level) }"
        >
            <button
                type="button"
                class="min-w-0 flex-1 rounded-md text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
                :aria-label="`View events of issue ${issue.title}`"
                @click="emit('open', issue)"
            >
                <span class="mb-1 flex flex-wrap items-center gap-2">
                    <StateDot
                        :tone="eventLevelState(issue.level).tone"
                        :label="eventLevelState(issue.level).label"
                        :pulse="issue.status === 'open' && isUrgent(issue.level)"
                        decorative
                    />
                    <!-- On a tinted urgent row the badge keeps an inset outline, so its fill does not melt into the row. -->
                    <Etiquette
                        :ton="etiquetteTon(eventLevelState(issue.level).tone)"
                        :class="issue.status === 'open' && isUrgent(issue.level) ? 'outline outline-1 -outline-offset-1 outline-[var(--etat-erreur)]' : ''"
                    >{{ eventLevelState(issue.level).label }}</Etiquette>
                    <span class="text-xs font-medium text-[var(--doux)]">{{ issue.source_name }}</span>
                    <span v-if="issue.status !== 'open'" class="text-xs font-medium text-[var(--doux)]">· {{ STATUS_LABEL[issue.status] ?? issue.status }}</span>
                </span>
                <span class="line-clamp-2 break-words text-sm sm:line-clamp-none sm:truncate text-[var(--texte)]" :title="issue.title">{{ issue.title }}</span>
                <span class="mt-0.5 block text-xs text-[var(--doux)]">
                    First seen {{ timeAgo(issue.first_seen_at) }} · Last seen {{ timeAgo(overrides?.[issue.id]?.last_seen_at ?? issue.last_seen_at) }}
                </span>
            </button>

            <div class="flex shrink-0 items-center justify-between gap-3 sm:justify-end">
                <span class="whitespace-nowrap font-mono text-base font-semibold tabular-nums text-[var(--texte)]">
                    {{ formatNumber(overrides?.[issue.id]?.occurrences ?? issue.occurrences, ' ×') }}
                </span>
                <span class="flex items-center gap-2">
                    <template v-if="issue.status === 'open'">
                        <Bouton taille="petit" :desactive="busyId === issue.id" @click="setStatus(issue, 'resolved')">Resolve</Bouton>
                        <Bouton taille="petit" variante="discret" :desactive="busyId === issue.id" @click="setStatus(issue, 'ignored')">Ignore</Bouton>
                    </template>
                    <Bouton v-else taille="petit" :desactive="busyId === issue.id" @click="setStatus(issue, 'open')">Reopen</Bouton>
                </span>
            </div>
        </li>
    </ul>
</template>
