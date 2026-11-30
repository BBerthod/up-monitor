<script setup lang="ts">
import { ref, computed } from 'vue'
import { Icone } from '../../theme/src/vue'

const props = withDefaults(defineProps<{
    text: string
    size?: 'sm' | 'md'
}>(), {
    size: 'sm',
})

const copied = ref(false)

const copy = async () => {
    try {
        await navigator.clipboard.writeText(props.text)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        // Fallback silently
    }
}

const iconTaille = computed(() => props.size === 'md' ? 'md' : 'sm')
const buttonPad = computed(() => props.size === 'md' ? 'p-2' : 'p-1.5')
</script>

<template>
    <button
        @click="copy"
        class="inline-flex items-center justify-center rounded-md text-[var(--doux)] hover:text-white hover:bg-white/10 transition-colors duration-150 max-sm:min-h-11 max-sm:min-w-11"
        :class="buttonPad"
        :aria-label="copied ? 'Copied!' : 'Copy to clipboard'"
    >
        <Transition
            enter-active-class="transition ease-out duration-150"
            enter-from-class="opacity-0 scale-75"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="transition ease-in duration-100"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-75"
            mode="out-in"
        >
            <Icone v-if="copied" key="check" nom="coche" :taille="iconTaille" class="text-[var(--succes)]" />
            <Icone v-else key="clipboard" nom="copier" :taille="iconTaille" />
        </Transition>
    </button>
</template>
