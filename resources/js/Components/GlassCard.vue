<script setup lang="ts">
import { computed } from 'vue'
import { Carte } from '../../theme/src/vue'

// Wrapper around the design system's `Carte` preserving Up's prop/slot API
// (`title`, `padding`, `notch`, `#actions`). A titled card is a `<section>` named by its
// title (`<h2>`, `.rk-carte-titre`, under the page's `<h1>`); an untitled one stays a
// neutral `<div>`, so `role="status"` banners and cards inside lists keep their role.
const props = withDefaults(defineProps<{
    title?: string
    padding?: number
    notch?: string
}>(), {
    padding: 6,
})

const paddingClass = computed(() => {
    const paddings: Record<number, string> = {
        0: 'p-0',
        2: 'p-2',
        3: 'p-3',
        4: 'p-4',
        5: 'p-5',
        6: 'p-6',
        8: 'p-8',
        12: 'p-12',
    }
    return paddings[props.padding] ?? 'p-6'
})
</script>

<template>
    <Carte :as="title ? 'section' : 'div'" :titre="title" :encoche="notch" :class="paddingClass">
        <template v-if="$slots.actions" #entete-droite>
            <slot name="actions" />
        </template>
        <slot />
    </Carte>
</template>
