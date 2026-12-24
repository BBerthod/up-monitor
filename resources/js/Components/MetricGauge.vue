<script setup lang="ts">
// A resource in percent: label, value, thin bar with a notch at the warning and critical levels, detail.
import { computed } from 'vue'

const props = defineProps<{
    label: string
    percent: number
    warning: number
    critical: number
    detail?: string
}>()

// Console rule: colour signals a problem, not a state. A calm resource
// usage below the warning threshold stays neutral — it is not an
// achievement worth a green highlight.
const level = computed<'critical' | 'warning' | 'neutral'>(() => {
    if (props.percent >= props.critical) return 'critical'
    if (props.percent >= props.warning) return 'warning'
    return 'neutral'
})

const FILL = { critical: 'var(--etat-erreur)', warning: 'var(--etat-avert)', neutral: 'var(--doux)' }
const TEXT = { critical: 'text-[var(--danger)]', warning: 'text-[var(--alerte)]', neutral: 'text-[var(--texte)]' }

const formattedPercent = computed(() => `${props.percent.toFixed(1)}%`)
const width = computed(() => `${Math.min(100, Math.max(0, props.percent))}%`)
</script>

<template>
    <div
        class="min-w-0"
        role="progressbar"
        :aria-valuenow="Math.round(percent)"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-label="`${label}: ${formattedPercent}`"
        :title="`Warning at ${warning}%, critical at ${critical}%`"
    >
        <div class="flex items-baseline justify-between gap-2 text-sm">
            <span class="text-[var(--doux)]">{{ label }}</span>
            <span class="font-medium tabular-nums" :class="TEXT[level]" data-testid="gauge-value">{{ formattedPercent }}</span>
        </div>
        <div class="relative mt-1.5 h-1.5 overflow-hidden rounded-full bg-[var(--piste)]" aria-hidden="true">
            <span class="absolute inset-y-0 left-0 rounded-full" :style="{ width, background: FILL[level] }" data-testid="gauge-fill" />
            <span v-for="mark in [warning, critical]" :key="mark" class="absolute inset-y-0 w-0.5 bg-[var(--surface)]" :style="{ left: `${mark}%` }" />
        </div>
        <p v-if="detail" class="mt-1 text-xs tabular-nums text-[var(--doux)]">{{ detail }}</p>
    </div>
</template>
