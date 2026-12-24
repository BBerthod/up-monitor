<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../theme/src/vue'
import SendToTascinxDialog from '@/Components/Triage/SendToTascinxDialog.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const props = defineProps<{ item: TriageItemData }>()
const emit = defineEmits<{ acknowledged: [] }>()

const canSend = computed(() => !!props.item.vikunja_url || !!props.item.agent_url)
const boardLabel = computed(() => props.item.board_name ?? (props.item.vikunja_url ? 'Vikunja' : 'Tascinx'))

// Created on first use and kept so focus returns to the trigger button when closed.
const sendMounted = ref(false)
const sendOpen = ref(false)

watch(() => props.item.id, () => {
    sendOpen.value = false
})

function openSend() {
    sendMounted.value = true
    sendOpen.value = true
}

function closeSend() {
    sendOpen.value = false
}

function acknowledge() {
    const url = props.item.acknowledge_url
    if (!url) return
    router.post(url, {}, { preserveScroll: true, onSuccess: () => emit('acknowledged') })
}

defineExpose({ closeSend })
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <Bouton v-if="item.fix_url" :href="item.fix_url" variante="primaire">
            <template #icone-avant>
                <Icone nom="baguette" taille="sm" />
            </template>
            Fix
        </Bouton>
        <Bouton v-if="canSend" variante="secondaire" @click="openSend">
            <template #icone-avant>
                <Icone nom="envoyer" taille="sm" />
            </template>
            Send to {{ boardLabel }}
        </Bouton>
        <Bouton v-if="item.acknowledge_url" variante="secondaire" @click="acknowledge">Acknowledge</Bouton>

        <SendToTascinxDialog
            v-if="sendMounted"
            v-model:ouvert="sendOpen"
            :item="item"
        />
    </div>
</template>
