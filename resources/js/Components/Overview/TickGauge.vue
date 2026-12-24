<script setup lang="ts">
// Linear gauge drawn as graduations (the 1.0 mockup's `.ticks`): the filled ticks stay in the text
// colour while the value is calm, and take the state colour from the warning and critical thresholds.
// The value is written next to the label, so the bar is decorative for assistive technology
// besides the `meter` role, which carries the numbers.
import { computed } from 'vue'
import { formatPercent } from '@/lib/format'

const props = defineProps<{
    label: string
    percent: number
    warning: number
    critical: number
}>()

const clamped = computed(() => Math.min(100, Math.max(0, Number.isFinite(props.percent) ? props.percent : 0)))

const fill = computed(() =>
    props.percent >= props.critical ? 'var(--etat-erreur)' : props.percent >= props.warning ? 'var(--etat-avert)' : 'var(--texte)',
)
</script>

<template>
    <div
        class="grid gap-1"
        role="meter"
        :aria-valuenow="Math.round(clamped)"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-label="`${label}: ${formatPercent(percent)}`"
    >
        <div class="flex justify-between text-sm">
            <span class="text-[var(--doux)]">{{ label }}</span>
            <span class="font-mono tabular-nums">{{ formatPercent(percent) }}</span>
        </div>
        <div
            class="relative h-2.5"
            aria-hidden="true"
            style="background: repeating-linear-gradient(90deg, var(--piste) 0 2px, transparent 2px 5px)"
        >
            <i
                class="absolute inset-y-0 left-0"
                :style="{
                    width: `${clamped}%`,
                    background: `repeating-linear-gradient(90deg, ${fill} 0 2px, transparent 2px 5px)`,
                }"
            />
        </div>
    </div>
</template>
