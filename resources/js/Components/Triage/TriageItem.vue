<script setup lang="ts">
import { computed, ref, onMounted, onUnmounted } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, Etiquette, Icone, type NomIcone } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { timeAgo } from '@/lib/format'
import { severityState, etiquetteTon } from '@/lib/state'

export interface TriageItemData {
    id: number
    severity: 'critical' | 'warning' | 'info'
    type: string
    domain: 'availability' | 'seo_business' | 'infrastructure' | 'alerting'
    title: string
    /** Type label from InsightType::label(), e.g. "Health drop". */
    label?: string
    /** Readable headline: the detector's title, or label + entity when that title is a raw slug. */
    display_title?: string
    site?: { id: number; name: string } | null
    server?: { id: number; name: string } | null
    monitor_id?: number | null
    detected_at: string
    impact_score?: number | null
    fix_url?: string | null
    acknowledge_url?: string | null
    /** Board send action: Tascinx when enabled for the team, else Vikunja (historical name). */
    vikunja_url?: string | null
    /** Name of the board vikunja_url sends to. */
    board_name?: string | null
    /** "Envoyer à Claude / Codex" action; null while the feature is off. */
    agent_url?: string | null
    snooze_url?: string | null
}

const props = defineProps<{ item: TriageItemData }>()
const emit = defineEmits<{ acknowledged: [id: number] }>()

// ─── Vikunja ──────────────────────────────────────────────────────────────────
const sendingToVikunja = ref(false)
const boardLabel = computed(() => props.item?.board_name ?? 'Vikunja')

// ─── Snooze dropdown ──────────────────────────────────────────────────────────
const snoozeOpen = ref(false)

const snoozeDurations: Array<{ label: string; value: string; serverHealthOnly?: boolean }> = [
    { label: '1 hour',          value: '1h' },
    { label: '1 day',           value: '1d' },
    { label: '7 days',          value: '7d' },
    { label: 'Until recovery',  value: 'recovery', serverHealthOnly: true },
]

const visibleDurations = computed(() =>
    snoozeDurations.filter(d => !d.serverHealthOnly || props.item?.type === 'server_health')
)

function snooze(duration: string) {
    const url = props.item?.snooze_url
    if (!url) return
    snoozeOpen.value = false
    router.post(url, { duration }, { preserveScroll: true })
}

// Close on Escape or outside click
function onKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape') snoozeOpen.value = false
}

function onOutsideClick(e: MouseEvent) {
    const el = snoozeWrapRef.value
    if (el && !el.contains(e.target as Node)) snoozeOpen.value = false
}

const snoozeWrapRef = ref<HTMLElement | null>(null)

onMounted(() => {
    document.addEventListener('keydown', onKeydown)
    document.addEventListener('mousedown', onOutsideClick)
})

onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown)
    document.removeEventListener('mousedown', onOutsideClick)
})

// ─── Severity / domain helpers ────────────────────────────────────────────────
const domainIcon = computed((): NomIcone => {
    const map: Record<string, NomIcone> = {
        availability: 'activite', seo_business: 'page-web', infrastructure: 'serveur', alerting: 'cloche',
    }
    return map[props.item?.domain] ?? 'grille'
})

const severity = computed(() => severityState(props.item?.severity))
const entityLabel = computed(() => props.item?.site?.name ?? props.item?.server?.name ?? null)

function sendToVikunja() {
    const url = props.item?.vikunja_url
    if (!url) return
    sendingToVikunja.value = true
    router.post(url, {}, {
        preserveScroll: true,
        onFinish: () => { sendingToVikunja.value = false },
    })
}

const sendingToAgent = ref(false)

function sendToAgent(agent: 'claude' | 'codex') {
    const url = props.item?.agent_url
    if (!url) return
    sendingToAgent.value = true
    router.post(url, { agent }, {
        preserveScroll: true,
        onFinish: () => { sendingToAgent.value = false },
    })
}

function acknowledge() {
    const url = props.item?.acknowledge_url
    if (!url) return
    router.post(url, {}, { preserveScroll: true, onSuccess: () => emit('acknowledged', props.item.id) })
}
</script>

<template>
    <div class="group flex items-start sm:items-center gap-3 py-2 px-4 hover:bg-[var(--color-surface-1)] transition-colors">
        <!-- Below 640px the left column is the state dot alone, top-aligned with the title; the domain icon comes back from 640px. -->
        <StateDot :tone="severity.tone" :label="severity.label" size="sm" decorative class="max-sm:mt-[6px]" />
        <span class="hidden sm:flex flex-shrink-0 w-6 h-6 items-center justify-center rounded text-[var(--color-text-muted)]">
            <Icone :nom="domainIcon" taille="sm" />
        </span>
        <div class="flex-1 min-w-0">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <div class="min-w-0 flex items-center gap-2 flex-wrap">
                    <p class="max-sm:w-full max-sm:break-words max-sm:line-clamp-2 sm:truncate text-sm font-medium text-[var(--color-text-primary)] leading-snug">{{ item?.display_title ?? item?.title }}</p>
                    <span v-if="entityLabel" class="text-xs text-[var(--color-text-muted)] font-mono truncate">{{ entityLabel }}</span>
                    <span class="text-xs text-[var(--color-text-faint)]">{{ timeAgo(item?.detected_at) }}</span>
                    <span v-if="item?.impact_score != null" class="text-xs font-mono text-[var(--color-text-faint)]">impact {{ item.impact_score }}</span>
                </div>
                <Etiquette :ton="etiquetteTon(severity.tone)" class="flex-shrink-0">{{ severity.label }}</Etiquette>
            </div>
            <div class="flex flex-wrap items-center gap-2 mt-1">
                <Bouton v-if="item?.fix_url" :href="item.fix_url" taille="petit">
                    <template #icone-avant>
                        <Icone nom="baguette" taille="sm" />
                    </template>
                    Fix
                </Bouton>
                <Bouton v-if="item?.acknowledge_url" taille="petit" @click="acknowledge">Acknowledge</Bouton>

                <!-- Manual promotion to the board (Tascinx or Vikunja): the automatic path only
                     fires for CRITICAL problems that persist, so anything else that
                     is worth doing has to be sent by hand. -->
                <Bouton
                    v-if="item?.vikunja_url"
                    taille="petit"
                    :desactive="sendingToVikunja"
                    @click="sendToVikunja"
                >
                    <template #icone-avant>
                        <Icone nom="colonnes" taille="sm" />
                    </template>
                    {{ sendingToVikunja ? 'Sending…' : boardLabel }}
                </Bouton>

                <!-- Hand the problem to an agent: a card on the @claude board that the relay on the Mac picks up. -->
                <template v-if="item?.agent_url">
                    <Bouton taille="petit" :desactive="sendingToAgent" @click="sendToAgent('claude')">Envoyer à Claude</Bouton>
                    <Bouton taille="petit" :desactive="sendingToAgent" @click="sendToAgent('codex')">Envoyer à Codex</Bouton>
                </template>

                <!-- Snooze dropdown -->
                <div v-if="item?.snooze_url" ref="snoozeWrapRef" class="relative">
                    <Bouton taille="petit" @click.stop="snoozeOpen = !snoozeOpen">
                        <template #icone-avant>
                            <Icone nom="horloge" taille="sm" />
                        </template>
                        Snooze
                        <template #icone-apres>
                            <Icone nom="chevron-bas" taille="sm" class="transition-transform" :class="snoozeOpen ? 'rotate-180' : ''" />
                        </template>
                    </Bouton>

                    <div
                        v-if="snoozeOpen"
                        class="absolute bottom-full left-0 mb-1.5 z-50 min-w-[140px] rounded-lg bg-surface-2 border border-white/10 shadow-xl overflow-hidden"
                    >
                        <button
                            v-for="d in visibleDurations"
                            :key="d.value"
                            type="button"
                            class="w-full text-left px-3 py-2 text-xs text-zinc-300 hover:bg-white/8 hover:text-white transition-colors"
                            @click="snooze(d.value)"
                        >
                            {{ d.label }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
