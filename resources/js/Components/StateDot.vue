<script setup lang="ts">
// The dot of a state, for dense rows. Never a mute dot: `label` is read by screen
// readers (visually hidden), and the shape carries the state with the colour:
// filled for ok, warning, danger and info, a hollow ring for neutral and muted.
// Colours come from the theme tokens (see lib/state.ts).
import { TONE_DOT, type Tone } from '@/lib/state'

withDefaults(defineProps<{
    tone: Tone
    /** Text read by assistive technology, e.g. "Status: Down". */
    label: string
    size?: 'sm' | 'md'
    /** A halo that pulses, off when the user asks for reduced motion. Reserve it for a failure. */
    pulse?: boolean
    /** The label is already written next to the dot (an Etiquette or a text): hide the dot from assistive technology. */
    decorative?: boolean
}>(), {
    size: 'md',
    pulse: false,
    decorative: false,
})

const BOX = { sm: 'h-1.5 w-1.5', md: 'h-2 w-2' } as const
</script>

<template>
    <span class="relative inline-flex shrink-0 items-center justify-center" :class="BOX[size]">
        <span
            v-if="pulse"
            class="absolute inset-0 rounded-full opacity-60 motion-safe:animate-ping"
            :class="TONE_DOT[tone]"
            aria-hidden="true"
        />
        <span class="relative block rounded-full" :class="[BOX[size], TONE_DOT[tone]]" aria-hidden="true" />
        <span v-if="!decorative" class="sr-only">{{ label }}</span>
    </span>
</template>
