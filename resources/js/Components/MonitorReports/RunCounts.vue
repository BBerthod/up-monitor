<script setup lang="ts">
// The four counters of a run (Critical, High, Warnings, Info). Colour only
// flags a counter that is above zero; the label always names it.
import { computed } from 'vue'
import type { MonitorCounts } from '@/Types/monitorReports'

const props = defineProps<{
    counts: MonitorCounts
}>()

const items = computed(() => [
    { key: 'crit', label: 'Critical', value: props.counts.crit, color: props.counts.crit > 0 ? 'var(--danger)' : undefined },
    { key: 'high', label: 'High', value: props.counts.high, color: props.counts.high > 0 ? 'var(--alerte)' : undefined },
    { key: 'warn', label: 'Warnings', value: props.counts.warn, color: undefined },
    { key: 'info', label: 'Info', value: props.counts.info, color: undefined },
])
</script>

<template>
    <dl class="grid max-w-xl grid-cols-4 gap-x-4 sm:gap-x-8">
        <div v-for="item in items" :key="item.key" class="min-w-0">
            <dt class="truncate text-xs text-text-muted">{{ item.label }}</dt>
            <dd class="font-mono text-2xl font-semibold tabular-nums text-text-primary" :style="item.color ? { color: item.color } : undefined">
                {{ item.value }}
            </dd>
        </div>
    </dl>
</template>
