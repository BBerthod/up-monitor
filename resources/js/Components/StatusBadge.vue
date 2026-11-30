<script setup lang="ts">
// Monitor status. The public API is kept; the rendering is Etiquette (StateDot alone) and
// the vocabulary lives in lib/state.ts. Calm when up, loud only on failure: down
// is the only state that pulses (and only if motion is allowed).
import { computed } from 'vue'
import { Etiquette } from '../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import { monitorState, etiquetteTon } from '@/lib/state'

const props = withDefaults(defineProps<{
    status: 'up' | 'down' | 'paused'
    size?: 'sm' | 'md'
    showLabel?: boolean
}>(), {
    size: 'sm',
    showLabel: true,
})

const view = computed(() => monitorState(props.status))
const pulse = computed(() => view.value.tone === 'danger')
</script>

<template>
    <StateDot v-if="!showLabel" :tone="view.tone" :label="`Status: ${view.label}`" :pulse="pulse" />
    <Etiquette
        v-else
        :ton="etiquetteTon(view.tone)"
        point
        class="font-mono"
    >{{ view.label }}</Etiquette>
</template>
