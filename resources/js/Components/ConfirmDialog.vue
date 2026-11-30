<script setup lang="ts">
import { ref, watch, computed, toRef, useId } from 'vue'
import { Bouton, Icone } from '../../theme/src/vue'
import { useFocusTrap } from '@/Composables/useFocusTrap'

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

const dialogRef = ref<HTMLElement | null>(null)
// Stable ids so aria-labelledby/-describedby point at the rendered title/message.
const titleId = `dialog-title-${useId()}`
const descId = `dialog-desc-${useId()}`
const showRef = toRef(props, 'show')

useFocusTrap(dialogRef, showRef)

const handleConfirm = () => {
    emit('confirm')
    emit('update:show', false)
}

const handleCancel = () => {
    emit('cancel')
    emit('update:show', false)
}

const handleKeydown = (e: KeyboardEvent) => {
    if (e.key === 'Escape' && props.show) {
        handleCancel()
    }
}

const variantConfig = computed(() => {
    const configs = {
        danger: {
            iconBg: 'border-red-500/30 bg-red-500/10',
            iconText: 'text-[var(--danger)]',
            confirmVariante: 'danger' as const,
        },
        warning: {
            iconBg: 'border-amber-500/30 bg-amber-500/10',
            iconText: 'text-amber-400',
            confirmVariante: 'primaire' as const,
        },
    }
    return configs[props.variant]
})

watch(() => props.show, (val) => {
    if (val) {
        document.addEventListener('keydown', handleKeydown)
    } else {
        document.removeEventListener('keydown', handleKeydown)
    }
})
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition ease-in duration-150"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div v-if="show" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-black/70" @click="handleCancel" />

                <Transition
                    enter-active-class="transition ease-out duration-200"
                    enter-from-class="opacity-0 scale-95"
                    enter-to-class="opacity-100 scale-100"
                    leave-active-class="transition ease-in duration-150"
                    leave-from-class="opacity-100 scale-100"
                    leave-to-class="opacity-0 scale-95"
                >
                    <div
                        v-if="show"
                        ref="dialogRef"
                        class="relative bg-zinc-950 border border-zinc-800 rounded-md p-6 w-full max-w-sm shadow-[var(--shadow-popup)]"
                        role="alertdialog"
                        aria-modal="true"
                        :aria-labelledby="titleId"
                        :aria-describedby="descId"
                    >
                        <div class="flex items-center justify-center w-10 h-10 mx-auto mb-4 rounded-md border" :class="variantConfig.iconBg">
                            <Icone v-if="variant === 'danger'" nom="alerte" taille="md" :class="variantConfig.iconText" />
                            <Icone v-else nom="exclamation" taille="md" :class="variantConfig.iconText" />
                        </div>

                        <h3 :id="titleId" class="text-base font-semibold text-zinc-100 text-center mb-2">{{ title }}</h3>
                        <p :id="descId" class="text-sm text-zinc-400 text-center mb-6">{{ message }}</p>

                        <div class="flex gap-3">
                            <Bouton class="flex-1" @click="handleCancel">
                                Cancel
                            </Bouton>
                            <Bouton ref="confirmButton" :variante="variantConfig.confirmVariante" class="flex-1" @click="handleConfirm">
                                {{ confirmLabel }}
                            </Bouton>
                        </div>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>
