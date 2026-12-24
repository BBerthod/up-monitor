<script setup lang="ts">
import { Icone } from '../../theme/src/vue'
// Keyboard-accessible selectable card: a real <button> exposed as a checkbox
// (multi-select list) or a radio (exclusive choice inside a role="radiogroup").
// Layout classes (flex, gap, text-center…) come from the caller via class.
withDefaults(defineProps<{
    checked: boolean
    role?: 'checkbox' | 'radio'
    /** Draw the trailing check box (checkbox lists). */
    indicator?: boolean
}>(), {
    role: 'checkbox',
    indicator: false,
})
</script>

<template>
    <button
        type="button"
        :role="role"
        :aria-checked="checked"
        :class="['p-3 rounded-lg cursor-pointer transition-colors border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent-trait',
            checked ? 'bg-accent-fond border-accent-trait' : 'bg-white/5 border-white/10 hover:bg-white/10']"
    >
        <slot />
        <span v-if="indicator" aria-hidden="true" :class="['w-5 h-5 rounded border-2 flex items-center justify-center', checked ? 'bg-accent-plein border-accent-plein' : 'border-slate-500']">
            <Icone v-if="checked" nom="coche" taille="xs" class="text-[var(--sur-accent-plein)]" />
        </span>
    </button>
</template>
