<script setup lang="ts">
import { computed, defineAsyncComponent, ref, onMounted, onUnmounted } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { timeAgo } from '@/lib/format'
import { TONE_TEXT, severityState } from '@/lib/state'
import { shortenUrls } from '@/lib/urlBreaks'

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

// `openable`: the headline becomes a button that emits `open` (the page then shows the detail drawer).
const props = defineProps<{ item: TriageItemData; openable?: boolean }>()
const emit = defineEmits<{ acknowledged: [id: number]; open: [item: TriageItemData] }>()

// ─── Send to the board ────────────────────────────────────────────────────────
// The dialog is created on first use and kept, so it can hand the focus back when it closes.
// Downloaded on the first click: every page with an alert list carries this component.
const SendToTascinxDialog = defineAsyncComponent(() => import('@/Components/Triage/SendToTascinxDialog.vue'))
const sendMounted = ref(false)
const sendOpen = ref(false)
const canSend = computed(() => !!props.item?.vikunja_url || !!props.item?.agent_url)
// Agent cards live on Tascinx, so an item with only `agent_url` still names it.
const boardLabel = computed(() => props.item?.board_name ?? (props.item?.vikunja_url ? 'Vikunja' : 'Tascinx'))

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

// ─── Headline and severity ────────────────────────────────────────────────
const severity = computed(() => severityState(props.item?.severity))
// URLs are shortened to their path; the full headline stays in the tooltip.
const fullTitle = computed(() => props.item?.display_title ?? props.item?.title ?? '')
const headline = computed(() => shortenUrls(fullTitle.value))
const entityLabel = computed(() => props.item?.site?.name ?? props.item?.server?.name ?? null)

function openSend() {
    sendMounted.value = true
    sendOpen.value = true
}

function acknowledge() {
    const url = props.item?.acknowledge_url
    if (!url) return
    router.post(url, {}, { preserveScroll: true, onSuccess: () => emit('acknowledged', props.item.id) })
}
</script>

<template>
    <!-- One reading order at every width: the state dot, the headline, then who, how bad and since when; the
         actions sit on the right from 1024px and go under the text below that. -->
    <div class="flex items-start gap-3 px-4 py-3 transition-colors hover:bg-[var(--color-surface-1)]">
        <StateDot :tone="severity.tone" :label="severity.label" decorative class="mt-1.5" />
        <div class="flex min-w-0 flex-1 flex-col gap-x-6 gap-y-2.5 lg:flex-row lg:items-center">
            <div class="min-w-0 flex-1">
                <!-- The headline opens the alert's detail drawer (owned by the page). -->
                <button
                    v-if="openable"
                    type="button"
                    class="line-clamp-2 max-w-full rounded-sm text-left text-sm font-medium leading-snug text-[var(--color-text-primary)] [overflow-wrap:anywhere] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)]"
                    :title="fullTitle"
                    @click="emit('open', item)"
                >{{ headline }}</button>
                <p v-else class="line-clamp-2 text-pretty text-sm font-medium leading-snug text-[var(--color-text-primary)] [overflow-wrap:anywhere]" :title="fullTitle">{{ headline }}</p>
                <p class="mt-1 text-[13px] leading-snug text-[var(--doux)] [overflow-wrap:anywhere]">
                    <!-- The dot stays with the part it follows, so a line that wraps never starts with it. -->
                    <span class="font-medium" :class="TONE_TEXT[severity.tone]">{{ severity.label }}</span><template v-if="entityLabel">&nbsp;· {{ entityLabel }}</template>&nbsp;· <span class="whitespace-nowrap">{{ timeAgo(item?.detected_at) }}</span>
                </p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <Bouton v-if="item?.fix_url" :href="item.fix_url" taille="petit">
                    <template #icone-avant>
                        <Icone nom="baguette" taille="sm" />
                    </template>
                    Fix
                </Bouton>
                <Bouton v-if="item?.acknowledge_url" taille="petit" @click="acknowledge">Acknowledge</Bouton>

                <!-- Manual promotion to the board (Tascinx or Vikunja): the automatic path only
                     fires for CRITICAL problems that persist, so anything else that
                     is worth doing has to be sent by hand.
                     The dialog also offers to hand the card to an agent (Claude / Codex), picked up by the relay on the Mac. -->
                <Bouton
                    v-if="canSend"
                    taille="petit"
                    @click="openSend"
                >
                    <template #icone-avant>
                        <Icone nom="envoyer" taille="sm" />
                    </template>
                    Send to {{ boardLabel }}
                </Bouton>

                <!-- Snooze dropdown -->
                <div v-if="item?.snooze_url" ref="snoozeWrapRef" class="relative">
                    <Bouton taille="petit" :aria-expanded="snoozeOpen" @click.stop="snoozeOpen = !snoozeOpen">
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
                        class="surface-flottante absolute bottom-full right-0 z-50 mb-1.5 min-w-[140px] overflow-hidden rounded-lg border border-[var(--bord)] max-lg:left-0 max-lg:right-auto"
                    >
                        <button
                            v-for="d in visibleDurations"
                            :key="d.value"
                            type="button"
                            class="w-full px-3 py-2 text-left text-sm text-[var(--texte)] transition-colors hover:bg-[var(--survol)] max-sm:min-h-11"
                            @click="snooze(d.value)"
                        >
                            {{ d.label }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <SendToTascinxDialog v-if="sendMounted" v-model:ouvert="sendOpen" :item="item" />
    </div>
</template>
