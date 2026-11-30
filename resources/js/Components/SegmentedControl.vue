<script setup lang="ts">
// Rectangular segmented control for period pickers (response-time chart,
// Lighthouse history, ...). Replaces the pill-button row: a single hairline
// container with a sober active marker, no saturated colour — the direction
// applied across the console redesign (colour flags a problem, not a state).
import { SEGMENT_ACTIVE } from '@/lib/state'

defineProps<{
    options: string[]
    modelValue: string
}>()

defineEmits<{ 'update:modelValue': [value: string] }>()
</script>

<template>
    <div role="radiogroup" class="inline-flex items-center gap-0.5 surface-pleine p-0.5">
        <button
            v-for="option in options"
            :key="option"
            type="button"
            role="radio"
            :aria-checked="modelValue === option"
            @click="$emit('update:modelValue', option)"
            :class="[
                'puce-tactile rounded-[4px] px-3 py-1.5 text-sm font-medium font-mono transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]',
                modelValue === option ? SEGMENT_ACTIVE : 'text-[var(--doux)] hover:text-[var(--texte)]',
            ]"
        >
            {{ option }}
        </button>
    </div>
</template>
