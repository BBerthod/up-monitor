<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import { Bouton, EtatVide, Etiquette, Icone } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlobalScopeNote from '@/Components/GlobalScopeNote.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import SkeletonChannelList from '@/Components/SkeletonChannelList.vue'
import StateDot from '@/Components/StateDot.vue'
import { activeState } from '@/lib/state'
import { usePageLoading } from '@/Composables/usePageLoading'

interface Channel {
    id: number
    name: string
    type: string
    is_active: boolean
    summary: string
}

const props = defineProps<{
    channels: Channel[]
}>()

const { isLoading } = usePageLoading()

const showDeleteDialog = ref(false)
const channelToDelete = ref<Channel | null>(null)

const deleteChannel = (channel: Channel) => {
    channelToDelete.value = channel
    showDeleteDialog.value = true
}

const confirmDelete = () => {
    if (channelToDelete.value) {
        router.delete(route('channels.destroy', channelToDelete.value.id))
    }
}

const testChannel = (channel: Channel) => {
    router.post(route('channels.test', channel.id))
}
</script>

<template>
    <Head title="Notification Channels" />

    <SkeletonChannelList v-if="isLoading" />

    <div v-else class="space-y-6">
        <!-- Global scope note: notification channels are not filtered by site scope -->
        <GlobalScopeNote />

        <PageHeader title="Notification Channels" description="Manage how you receive alerts when monitors go down.">
            <template #actions>
                <Bouton :href="route('channels.create')" variante="primaire">
                    <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                    Add Channel
                </Bouton>
            </template>
        </PageHeader>

        <div v-if="channels.length > 0" class="space-y-4">
            <div v-for="channel in channels" :key="channel.id" class="glass p-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <StateDot :tone="activeState(channel.is_active).tone" :label="`Channel ${activeState(channel.is_active).label.toLowerCase()}`" />
                        <div class="min-w-0">
                            <p class="text-[var(--texte)] font-medium truncate">{{ channel.name }}</p>
                            <Etiquette ton="neutre" class="w-fit mt-1">{{ channel.type }}</Etiquette>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        <Bouton taille="petit" aria-label="Send a test notification" @click="testChannel(channel)">Test</Bouton>
                        <Bouton :href="route('channels.edit', channel.id)" taille="petit" aria-label="Edit channel settings">Edit</Bouton>
                        <Bouton variante="danger" taille="petit" aria-label="Delete this channel" @click="deleteChannel(channel)">Delete</Bouton>
                    </div>
                </div>
            </div>
        </div>

        <div v-else class="glass overflow-clip rounded-carte">
            <EtatVide titre="No notification channels yet" texte="Set up channels to receive alerts when monitors go down.">
                <template #icone><Icone nom="cloche" taille="lg" /></template>
                <template #action>
                    <Bouton :href="route('channels.create')" variante="primaire">Create Your First Channel</Bouton>
                </template>
            </EtatVide>
        </div>
    </div>

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Channel"
        :message="`Are you sure you want to delete '${channelToDelete?.name}'? This action cannot be undone.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="confirmDelete"
    />
</template>
