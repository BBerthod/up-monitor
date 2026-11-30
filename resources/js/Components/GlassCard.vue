<script setup lang="ts">
import { computed } from 'vue'

// `notch` draws the small colour bar on the right edge (`.encoche`): either a
// state/category keyword from the design system (ok, avert, erreur, cat-1 to
// cat-5) or any CSS colour.
const props = withDefaults(defineProps<{
    title?: string
    padding?: number
    notch?: string
}>(), {
    padding: 6,
})

const NOTCH_KEYWORD = /^(ok|avert|erreur|cat-[1-5])$/

const notchClass = computed(() => {
    if (!props.notch) return ''
    return NOTCH_KEYWORD.test(props.notch) ? `encoche encoche-${props.notch}` : 'encoche'
})
const notchStyle = computed(() =>
    props.notch && !NOTCH_KEYWORD.test(props.notch) ? { '--encoche': props.notch } : undefined,
)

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
    <div class="carte" :class="[paddingClass, notchClass]" :style="notchStyle">
        <div v-if="title || $slots.actions" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 mb-4">
            <h3 v-if="title" class="section-label">{{ title }}</h3>
            <slot name="actions" />
        </div>
        <slot />
    </div>
</template>
