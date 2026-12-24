<script setup lang="ts">
import { ref, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Alerte, Bouton, GroupeRadio, Modale, type OptionFormulaire } from '../../theme/src/vue'

const props = defineProps<{
    show: boolean
    monitorId?: number | null
    monitorName?: string
    target: 'checks' | 'incidents' | 'lighthouse'
}>()

const emit = defineEmits<{
    'update:show': [value: boolean]
}>()

const showModel = computed({
    get: () => props.show,
    set: (v) => emit('update:show', v),
})

const period = ref<string>('90d')

const targetLabels: Record<string, string> = {
    checks: 'Check history',
    incidents: 'Incidents',
    lighthouse: 'Lighthouse scores',
}

const periodOptions: OptionFormulaire[] = [
    { valeur: '30d', libelle: 'Older than 30 days' },
    { valeur: '90d', libelle: 'Older than 90 days' },
    { valeur: '1y', libelle: 'Older than 1 year' },
    { valeur: 'all', libelle: 'All data' },
]

const periodLabel = computed(() => periodOptions.find(p => p.valeur === period.value)?.libelle ?? '')
const targetLabel = computed(() => targetLabels[props.target] ?? props.target)
const isGlobal = computed(() => !props.monitorId)

const form = useForm({})

const submit = () => {
    const url = props.monitorId ? route('monitors.purge', props.monitorId) : route('settings.purge')

    form.transform(() => ({
        target: props.target,
        period: period.value,
    })).delete(url, {
        preserveScroll: true,
        onSuccess: () => close(),
    })
}

const close = () => {
    showModel.value = false
}
</script>

<template>
    <Modale
        v-model:ouvert="showModel"
        :titre="`Purge ${targetLabel}`"
        :surtitre="isGlobal ? 'All monitors' : monitorName"
        taille="moyenne"
        libelle-fermer="Close"
    >
        <div class="space-y-4">
            <GroupeRadio
                v-model="period"
                libelle="Period"
                :options="periodOptions"
            />

            <Alerte ton="alerte">
                This action is <strong>permanent and cannot be undone</strong>.
                {{ targetLabel }} {{ periodLabel.toLowerCase() }} will be deleted
                {{ isGlobal ? 'across all monitors' : `for ${monitorName}` }}.
            </Alerte>
        </div>

        <template #pied>
            <Bouton variante="secondaire" @click="close">
                Cancel
            </Bouton>
            <Bouton variante="danger" :charge="form.processing" @click="submit">
                Purge data
            </Bouton>
        </template>
    </Modale>
</template>
