<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Tiroir } from '../../../theme/src/vue'
import AlertActions from '@/Components/Triage/AlertActions.vue'
import AlertDetail from '@/Components/Triage/AlertDetail.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const props = defineProps<{ item: TriageItemData | null }>()
const ouvert = defineModel<boolean>('ouvert', { default: false })

const headline = computed(() => props.item?.display_title ?? props.item?.title ?? 'Alert')
const actionsRef = ref<InstanceType<typeof AlertActions> | null>(null)

// A vanished item or a closed drawer takes the send dialog with it, so it never reopens by itself later.
watch(() => !ouvert.value || !props.item, (gone) => {
    if (gone) actionsRef.value?.closeSend()
})
</script>

<template>
    <Tiroir
        v-model:ouvert="ouvert"
        :titre="headline"
        libelle-fermer="Close"
    >
        <AlertDetail v-if="item" :item="item" />

        <template #pied>
            <AlertActions
                v-if="item"
                ref="actionsRef"
                :item="item"
                @acknowledged="ouvert = false"
            />
        </template>
    </Tiroir>
</template>
