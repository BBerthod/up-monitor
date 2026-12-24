<script setup lang="ts">
import { computed } from 'vue'
import type { ContainerSummary } from '@/Types/containers'

const props = defineProps<{
    summary: ContainerSummary
}>()

const withoutHealthcheck = computed(() =>
    Math.max(0, props.summary.total - props.summary.with_healthcheck),
)

const items = computed(() => [
    {
        label: 'No memory limit',
        value: String(props.summary.no_limit),
        tone: props.summary.no_limit > 0 ? 'warn' : 'ok',
        hint: 'Any one of them can consume all host RAM.',
    },
    {
        label: 'Without healthcheck',
        value: String(withoutHealthcheck.value),
        tone: 'neutral',
        hint: 'Up knows they run, not that they respond.',
    },
    {
        label: 'Stopped containers',
        value: String(props.summary.stopped),
        tone: props.summary.stopped > 0 ? 'warn' : 'ok',
        hint: 'Their compose project may still be running.',
    },
    {
        label: 'Hidden past tasks',
        value: String(props.summary.hidden_tasks),
        tone: 'mute',
        hint: 'Swarm history, not failures.',
    },
])

function valueClass(tone: string): string {
    if (tone === 'warn') return 'text-etat-avert'
    if (tone === 'ok') return 'text-etat-ok'
    if (tone === 'mute') return 'text-doux'
    return 'text-texte'
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3">
        <div
            v-for="item in items"
            :key="item.label"
            class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-2.5 gap-y-0.5"
        >
            <span class="text-[13.5px] text-texte">{{ item.label }}</span>
            <span class="font-mono text-[13.5px]" :class="valueClass(item.tone)">{{ item.value }}</span>
            <span class="col-span-full text-xs text-faible">{{ item.hint }}</span>
        </div>
    </div>
</template>
