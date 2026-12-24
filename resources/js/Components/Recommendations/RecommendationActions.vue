<script setup lang="ts">
// The buttons of one recommendation, shared by the site sheet and the Week page:
// Done / Dismiss while it is open, Reopen once closed, and the Kanban card
// (button, or a discreet "Card #n" once it exists). Writes go through
// RecommendationController; only the props named in `reload` (and the flash)
// are fetched again, and the busy state is kept per row.
import { router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton } from '../../../theme/src/vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import type { KanbanProvider, Recommendation, RecommendationStatus } from '@/Types/recommendations'

const props = withDefaults(defineProps<{
    recommendation: Recommendation
    kanbanEnabled?: boolean
    /** Board the card goes to: names the button. Unknown reads as the generic Kanban. */
    kanbanProvider?: KanbanProvider | null
    /** "Envoyer à Claude / Codex" offered: Tascinx on, @claude board and sphere set. */
    agentEnabled?: boolean
    /** Inertia props to reload after a write: the one that carries the recommendations. */
    reload: string[]
}>(), { kanbanEnabled: false, kanbanProvider: null, agentEnabled: false })

const busy = ref(false)
const showDismissDialog = ref(false)

const isOpen = computed(() => ['open', 'measuring'].includes(props.recommendation.status))
const card = computed(() => props.recommendation.card)
const hasCard = computed(() => card.value !== null)
const showKanban = computed(() => props.kanbanEnabled && !hasCard.value)
const kanbanLabel = computed(() => (props.kanbanProvider === 'tascinx' ? 'Tascinx card' : 'Kanban card'))
const title = computed(() => props.recommendation.title)
// A Tascinx id is a uuid: "Tascinx" and its first 8 characters tell cards apart.
// A Vikunja id is a short number, kept whole.
const cardLabel = computed(() =>
    card.value?.provider === 'tascinx' ? `Tascinx ${String(card.value.id).slice(0, 8)}` : `Card #${card.value?.id}`)

const visitOptions = computed(() => ({
    preserveScroll: true,
    only: [...props.reload, 'flash'],
    onFinish: () => { busy.value = false },
}))

function setStatus(status: RecommendationStatus) {
    busy.value = true
    router.patch(route('recommendations.update', props.recommendation.id), { status }, visitOptions.value)
}

function sendToKanban() {
    busy.value = true
    router.post(route('recommendations.kanban', props.recommendation.id), {}, visitOptions.value)
}

function sendToAgent(agent: 'claude' | 'codex') {
    busy.value = true
    router.post(route('recommendations.agent', props.recommendation.id), { agent }, visitOptions.value)
}
</script>

<template>
    <template v-if="isOpen">
        <Bouton variante="secondaire" taille="petit" :charge="busy" :aria-label="`Mark as done: ${title}`" @click="setStatus('done')">Done</Bouton>
        <Bouton variante="discret" taille="petit" :desactive="busy" :aria-label="`Dismiss: ${title}`" @click="showDismissDialog = true">Dismiss</Bouton>
    </template>
    <Bouton v-else variante="secondaire" taille="petit" :charge="busy" :aria-label="`Reopen: ${title}`" @click="setStatus('open')">Reopen</Bouton>

    <Bouton v-if="showKanban" variante="discret" taille="petit" :desactive="busy" :aria-label="`Create a ${kanbanLabel}: ${title}`" @click="sendToKanban">{{ kanbanLabel }}</Bouton>
    <template v-else-if="card">
        <a v-if="card.url" :href="card.url" target="_blank" rel="noopener noreferrer" :title="`Open the card: ${title}`" class="inline-flex items-center rounded-sm px-1 text-xs text-text-secondary underline underline-offset-4 transition-colors hover:text-text-primary max-sm:min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">{{ cardLabel }}</a>
        <span v-else class="inline-flex items-center px-1 text-xs text-text-muted">{{ cardLabel }}</span>
    </template>

    <template v-if="agentEnabled">
        <Bouton variante="discret" taille="petit" :desactive="busy" :aria-label="`Envoyer à Claude : ${title}`" @click="sendToAgent('claude')">Envoyer à Claude</Bouton>
        <Bouton variante="discret" taille="petit" :desactive="busy" :aria-label="`Envoyer à Codex : ${title}`" @click="sendToAgent('codex')">Envoyer à Codex</Bouton>
    </template>

    <ConfirmDialog
        v-if="isOpen"
        v-model:show="showDismissDialog"
        title="Dismiss recommendation"
        :message="`Dismiss '${title}'? The next analysis will not bring it back.`"
        confirm-label="Dismiss"
        variant="warning"
        @confirm="setStatus('dismissed')"
    />
</template>
