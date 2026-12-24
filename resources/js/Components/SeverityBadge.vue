<script setup lang="ts">
// Severity of an incident (critical, major, minor, warning) or of an insight
// (critical, warning, opportunity, info). Rendering: the theme Etiquette; vocabulary:
// lib/state.ts. Any other value is shown as plain text in neutral.
import { computed } from 'vue'
import { Etiquette } from '../../theme/src/vue'
import { severityState, etiquetteTon } from '@/lib/state'

export type Severity = 'critical' | 'major' | 'minor' | 'warning'

const props = defineProps<{
    severity: Severity | string
}>()

const view = computed(() => severityState(props.severity))
</script>

<template>
    <Etiquette :ton="etiquetteTon(view.tone)" point>{{ view.label }}</Etiquette>
</template>
