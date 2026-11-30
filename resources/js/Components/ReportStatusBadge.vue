<script setup lang="ts">
// Status of a site in one /monitor report. The script sends exactly crit, high,
// warn or ok; the badge always carries the word (colour is never the only cue).
// Any other value, and the report's global verdict used as a fallback, is shown
// as plain text in neutral. Rendering: the theme Etiquette; vocabulary: lib/state.ts.
import { computed } from 'vue'
import { Etiquette } from '../../theme/src/vue'
import { reportState, type StateView, etiquetteTon } from '@/lib/state'

const props = defineProps<{
    /** The site's own status in the report. */
    status: string | null
    /** Free-text verdict of the whole run, shown neutrally when the site has no status. */
    verdict?: string | null
}>()

const view = computed<StateView | null>(() => {
    if (props.status?.trim()) return reportState(props.status)
    const verdict = props.verdict?.trim()
    return verdict ? { tone: 'neutral', label: verdict } : null
})
</script>

<template>
    <Etiquette v-if="view" :ton="etiquetteTon(view.tone)" point>{{ view.label }}</Etiquette>
    <span v-else class="text-xs text-text-muted">No status</span>
</template>
