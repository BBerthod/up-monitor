<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import { EtatVide, Etiquette, Icone, Pagination } from '../../../theme/src/vue'
import { paginationLabels } from '@/lib/radiank-labels'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import StateDot from '@/Components/StateDot.vue'
import { formatDateTime } from '@/lib/format'

interface LogEntry {
    id: number
    monitor_id: number
    monitor_name: string
    channel_name: string | null
    channel_type: string
    event: string
    status: string
    error_message: string | null
    sent_at: string
}

interface PaginatedLogs {
    data: LogEntry[]
    links: { url: string | null; label: string; active: boolean }[]
    current_page: number
    last_page: number
}

const props = defineProps<{
    logs: PaginatedLogs
    monitors: { id: number; name: string }[]
    channelTypes: { value: string; label: string }[]
    filters: Record<string, string>
}>()

const channelType = ref(props.filters.channel_type ?? '')
const monitorId = ref(props.filters.monitor_id ?? '')
const event = ref(props.filters.event ?? '')
const status = ref(props.filters.status ?? '')

const applyFilters = () => {
    router.get(route('notification-logs.index'), {
        channel_type: channelType.value || undefined,
        monitor_id: monitorId.value || undefined,
        event: event.value || undefined,
        status: status.value || undefined,
    }, { preserveState: true, replace: true })
}

const goToPage = (page: number) => {
    router.get(route('notification-logs.index'), {
        channel_type: channelType.value || undefined,
        monitor_id: monitorId.value || undefined,
        event: event.value || undefined,
        status: status.value || undefined,
        page,
    }, { preserveState: true })
}

watch([channelType, monitorId, event, status], applyFilters)
</script>

<template>
    <Head title="Notification History" />

    <div class="space-y-6">
        <PageHeader title="Notification History" description="Log of all sent notifications" />

        <GlassCard :padding="0">
            <!-- Filters -->
            <div class="flex flex-wrap gap-3 p-4 border-b border-[var(--bord)]">
                <div class="rk-saisie-selection">
                    <select v-model="channelType" aria-label="Channel type" class="rk-saisie rk-saisie-s max-sm:min-h-11">
                        <option value="">All channels</option>
                        <option v-for="ct in channelTypes" :key="ct.value" :value="ct.value">{{ ct.label }}</option>
                    </select>
                </div>
                <div class="rk-saisie-selection">
                    <select v-model="monitorId" aria-label="Monitor" class="rk-saisie rk-saisie-s max-sm:min-h-11">
                        <option value="">All monitors</option>
                        <option v-for="m in monitors" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                </div>
                <div class="rk-saisie-selection">
                    <select v-model="event" aria-label="Event" class="rk-saisie rk-saisie-s max-sm:min-h-11">
                        <option value="">All events</option>
                        <option value="down">Down</option>
                        <option value="up">Up</option>
                    </select>
                </div>
                <div class="rk-saisie-selection">
                    <select v-model="status" aria-label="Status" class="rk-saisie rk-saisie-s max-sm:min-h-11">
                        <option value="">All statuses</option>
                        <option value="sent">Sent</option>
                        <option value="failed">Failed</option>
                    </select>
                </div>
            </div>

            <!-- List -->
            <div v-if="logs.data.length" class="divide-y divide-[var(--bord)]">
                <div
                    v-for="log in logs.data"
                    :key="log.id"
                    class="flex flex-wrap sm:flex-nowrap items-center gap-x-3 gap-y-1.5 sm:gap-4 px-4 py-3 hover:bg-[var(--surface-2)] transition-colors"
                >
                    <!-- Status dot -->
                    <StateDot :tone="log.status === 'sent' ? 'ok' : 'danger'" :label="log.status === 'sent' ? 'Sent' : 'Failed'" />

                    <!-- Monitor -->
                    <Link
                        :href="route('monitors.show', log.monitor_id)"
                        class="text-sm font-medium text-[var(--texte)] hover:text-accent transition-colors min-w-0 truncate sm:w-40"
                    >
                        {{ log.monitor_name }}
                    </Link>

                    <!-- Channel -->
                    <Etiquette ton="neutre" class="w-fit shrink-0">{{ log.channel_type }}</Etiquette>
                    <span class="text-xs text-[var(--doux)] truncate max-w-28 sm:w-24">{{ log.channel_name ?? 'Deleted' }}</span>

                    <!-- Event -->
                    <Etiquette :ton="log.event === 'down' ? 'danger' : 'neutre'" class="w-fit shrink-0">{{ log.event }}</Etiquette>

                    <!-- Error (if failed) -->
                    <span
                        v-if="log.error_message"
                        class="text-xs text-[var(--danger)]/70 truncate w-full sm:w-auto sm:flex-1"
                        :title="log.error_message"
                    >
                        {{ log.error_message }}
                    </span>
                    <span v-else class="hidden sm:block flex-1" />

                    <!-- Timestamp -->
                    <span class="text-xs text-[var(--doux)] font-mono tabular-nums shrink-0 ml-auto sm:ml-0">
                        {{ formatDateTime(log.sent_at) }}
                    </span>
                </div>
            </div>

            <EtatVide
                v-else
                titre="No notification logs"
                texte="Notifications will appear here once monitors trigger alerts."
            >
                <template #icone><Icone nom="cloche" taille="lg" /></template>
            </EtatVide>

            <!-- Pagination -->
            <div v-if="logs.last_page > 1" class="px-[var(--espace-4)] py-[var(--espace-3)] border-t border-[var(--bord)]">
                <Pagination
                    :page="logs.current_page"
                    :nombre-pages="logs.last_page"
                    libelle="Notification history"
                    v-bind="paginationLabels"
                    @update:page="goToPage"
                />
            </div>
        </GlassCard>
    </div>
</template>
