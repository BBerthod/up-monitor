<script setup lang="ts">
import { ModaleConfirmation } from '../../theme/src/vue'

const props = withDefaults(defineProps<{
    show: boolean
    title: string
    message: string
    confirmLabel?: string
    variant?: 'danger' | 'warning'
}>(), {
    confirmLabel: 'Delete',
    variant: 'danger',
})

const emit = defineEmits<{
    confirm: []
    cancel: []
    'update:show': [value: boolean]
}>()

const handleConfirm = () => {
    if (!props.show) return
    emit('confirm')
    emit('update:show', false)
}

// ModaleConfirmation emits `cancel` itself on every renunciation (Escape, Close, Cancel, backdrop).
const onUpdateOuvert = (value: boolean) => {
    if (!value) emit('update:show', false)
}
</script>

<template>
    <ModaleConfirmation
        :ouvert="show"
        :titre="title"
        :message="message"
        :libelle-confirmer="confirmLabel"
        libelle-annuler="Cancel"
        libelle-fermer="Close"
        :danger="variant === 'danger'"
        @confirmer="handleConfirm"
        @cancel="emit('cancel')"
        @update:ouvert="onUpdateOuvert"
    />
</template>
