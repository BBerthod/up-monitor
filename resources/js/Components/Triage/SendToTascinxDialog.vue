<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, ChampTexte, Etiquette, ListeDeroulante, Modale } from '../../../theme/src/vue'
import { etiquetteTon, severityState } from '@/lib/state'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

// Mirrors TascinxTaskService::MAX_TITLE: the server truncates the card title there.
const MAX_TITLE = 500

const props = defineProps<{ item: TriageItemData }>()
const ouvert = defineModel<boolean>('ouvert', { default: false })

type Bot = 'none' | 'claude' | 'codex'

const boardLabel = computed(() => props.item.board_name ?? (props.item.vikunja_url ? 'Vikunja' : 'Tascinx'))
const dialogTitle = computed(() => `Send to ${boardLabel.value}`)
const severity = computed(() => severityState(props.item.severity))

// The server writes the card itself (title, description, priority): what follows is a preview of it, not an input.
const subject = computed(() => props.item.site?.name ?? props.item.server?.name ?? null)
const cardTitle = computed(() => {
    const title = props.item.title
    return (subject.value ? `[${subject.value}] ${title}` : title).slice(0, MAX_TITLE)
})
const projectHint = computed(() => (props.item.site ? 'Deduced from the site.' : props.item.server ? 'Deduced from the server.' : undefined))
const priority = computed(() => (props.item.severity === 'critical' ? 'High' : props.item.severity === 'warning' ? 'Normal' : 'Low'))

const priorityOptions = [
    { valeur: 'High', libelle: 'High' },
    { valeur: 'Normal', libelle: 'Normal' },
    { valeur: 'Low', libelle: 'Low' },
]
const botOptions = computed(() => [
    ...(props.item.vikunja_url ? [{ libelle: 'No bot, card only', valeur: 'none' }] : []),
    ...(props.item.agent_url ? [{ libelle: 'Claude', valeur: 'claude' }, { libelle: 'Codex', valeur: 'codex' }] : []),
])
const defaultBot = (): Bot => (props.item.vikunja_url ? 'none' : 'claude')
const bot = ref<Bot>(defaultBot())
const sending = ref(false)

watch(ouvert, (isOpen) => {
    if (isOpen) bot.value = defaultBot()
})

const canSend = computed(() => botOptions.value.length > 0)

function send() {
    const url = bot.value === 'none' ? props.item.vikunja_url : props.item.agent_url
    if (!url || sending.value) return
    sending.value = true
    const options = {
        preserveScroll: true,
        onSuccess: () => { ouvert.value = false },
        onFinish: () => { sending.value = false },
    }
    if (bot.value === 'none') router.post(url, {}, options)
    else router.post(url, { agent: bot.value }, options)
}
</script>

<template>
    <Modale
        v-model:ouvert="ouvert"
        :titre="dialogTitle"
        libelle-fermer="Close"
    >
        <form
            class="space-y-4"
            @submit.prevent="send"
        >
            <div class="flex items-start gap-2 min-w-0">
                <Etiquette :ton="etiquetteTon(severity.tone)" class="flex-shrink-0">{{ severity.label }}</Etiquette>
                <p class="text-sm text-[var(--texte)] min-w-0 break-words">{{ item.display_title ?? item.title }}</p>
            </div>

            <ChampTexte
                :model-value="cardTitle"
                libelle="Title"
                readonly
            />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <ChampTexte
                    :model-value="subject ?? '-'"
                    libelle="Project"
                    :aide="projectHint"
                    readonly
                />
                <ListeDeroulante
                    :model-value="priority"
                    libelle="Priority"
                    aide="Set from the severity."
                    :options="priorityOptions"
                    lecture-seule
                />
            </div>

            <ListeDeroulante
                v-model="bot"
                libelle="Bot"
                :options="botOptions"
                :desactive="!canSend || sending"
            />

            <p class="text-sm text-[var(--doux)]">
                Up writes the card description (the fix prompt) and creates it on the {{ boardLabel }} board.
            </p>
            <!-- Enter inside a field submits the form. -->
            <button
                type="submit"
                class="hidden"
                tabindex="-1"
                aria-hidden="true"
            />
        </form>

        <template #pied>
            <Bouton @click="ouvert = false">Cancel</Bouton>
            <Bouton
                variante="primaire"
                :charge="sending"
                :desactive="!canSend"
                @click="send"
            >Create card</Bouton>
        </template>
    </Modale>
</template>
