<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Bouton, Etiquette, Icone, Tiroir } from '../../../theme/src/vue'
import SeverityBadge from '@/Components/SeverityBadge.vue'
import { formatDateTimeYear } from '@/lib/format'
import { etiquetteTon, incidentState } from '@/lib/state'

/** One row of the incidents list (monitor_incidents.* plus the joined monitor and check columns). */
export interface IncidentRow {
    id: number
    monitor_id: number
    monitor_name: string
    monitor_type?: string | null
    monitor_url?: string | null
    functional_check_name?: string | null
    cause: string
    cause_label?: string | null
    severity?: string | null
    started_at: string
    resolved_at: string | null
    notes?: string | null
    response_body_excerpt?: string | null
    network_error_detail?: { type?: string | null; errno?: number | null; message?: string | null } | null
}

const props = defineProps<{
    incident: IncidentRow | null
    /** Pre-formatted duration; the page owns the ticking clock, so an active incident keeps counting. */
    duration: string
}>()
const ouvert = defineModel<boolean>('ouvert', { default: false })

const TYPE_LABELS: Record<string, string> = { http: 'HTTP', ping: 'Ping', port: 'Port', dns: 'DNS' }

const state = computed(() => incidentState(props.incident?.resolved_at))
const resolved = computed(() => !!props.incident?.resolved_at)
const typeLabel = computed(() => {
    const type = props.incident?.monitor_type
    return type ? TYPE_LABELS[type] ?? type : null
})
const causeLabel = computed(() => props.incident?.cause_label ?? props.incident?.cause?.replace(/_/g, ' ') ?? '')
const errorMessage = computed(() => props.incident?.network_error_detail?.message || props.incident?.notes || null)
const errorType = computed(() => props.incident?.network_error_detail?.type ?? null)
</script>

<template>
    <Tiroir
        v-model:ouvert="ouvert"
        :titre="incident?.monitor_name ?? 'Incident'"
        libelle-fermer="Close"
    >
        <div v-if="incident" class="space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <Etiquette :ton="etiquetteTon(state.tone)" point>{{ resolved ? 'Resolved' : 'Active' }}</Etiquette>
                <SeverityBadge v-if="incident.severity" :severity="incident.severity" />
            </div>

            <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                <dt class="text-[var(--doux)]">Monitor</dt>
                <dd class="min-w-0 break-words">
                    <Link
                        :href="route('monitors.show', incident.monitor_id)"
                        class="text-[var(--accent)] hover:underline"
                    >{{ incident.monitor_name }}</Link>
                    <span v-if="typeLabel" class="ml-2 font-mono text-xs text-[var(--doux)]">{{ typeLabel }}</span>
                </dd>

                <template v-if="incident.monitor_url">
                    <dt class="text-[var(--doux)]">URL</dt>
                    <dd class="min-w-0 break-all font-mono text-xs">{{ incident.monitor_url }}</dd>
                </template>

                <dt class="text-[var(--doux)]">Cause</dt>
                <dd class="min-w-0 break-words">
                    {{ causeLabel }}
                    <span v-if="incident.functional_check_name" class="block font-mono text-xs text-[var(--doux)]">{{ incident.functional_check_name }}</span>
                </dd>

                <dt class="text-[var(--doux)]">Started</dt>
                <dd>{{ formatDateTimeYear(incident.started_at) }}</dd>

                <dt class="text-[var(--doux)]">Ended</dt>
                <dd>{{ incident.resolved_at ? formatDateTimeYear(incident.resolved_at) : 'Still down' }}</dd>

                <dt class="text-[var(--doux)]">Duration</dt>
                <dd class="font-mono" :class="resolved ? '' : 'text-[var(--danger)]'">{{ duration }}</dd>
            </dl>

            <section v-if="errorMessage" aria-labelledby="incident-drawer-error" class="space-y-1">
                <h3 id="incident-drawer-error" class="text-sm font-medium">
                    Error<span v-if="errorType" class="ml-2 font-mono text-xs text-[var(--doux)]">{{ errorType }}</span>
                </h3>
                <p class="text-sm break-words text-[var(--doux)]">{{ errorMessage }}</p>
            </section>

            <section v-if="incident.response_body_excerpt" aria-labelledby="incident-drawer-body" class="space-y-1">
                <h3 id="incident-drawer-body" class="text-sm font-medium">Response excerpt</h3>
                <pre class="max-h-60 overflow-auto whitespace-pre-wrap break-words rounded-lg border border-[var(--bord)] p-3 font-mono text-xs">{{ incident.response_body_excerpt }}</pre>
            </section>
        </div>

        <template #pied>
            <template v-if="incident">
                <Bouton :href="route('monitors.show', incident.monitor_id)">Open monitor</Bouton>
                <Bouton :href="route('incidents.fix', incident.id)" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="baguette" taille="sm" />
                    </template>
                    Fix with Claude
                </Bouton>
            </template>
        </template>
    </Tiroir>
</template>
