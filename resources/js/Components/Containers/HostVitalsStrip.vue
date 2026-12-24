<script setup lang="ts">
// What the containers ask of their host: four figures with their bar. A bar stays neutral until the value
// reaches a level worth a look.
import { computed } from 'vue'
import { formatMemMb, type ContainerSummary, type HostVitals } from '@/Types/containers'

const props = defineProps<{
    host: HostVitals | null
    summary: ContainerSummary
}>()

type Level = 'neutral' | 'warning' | 'critical'

const FILL: Record<Level, string> = { neutral: 'var(--doux)', warning: 'var(--etat-avert)', critical: 'var(--etat-erreur)' }
const TEXT: Record<Level, string> = { neutral: 'text-texte', warning: 'text-alerte', critical: 'text-danger' }

function vital(label: string, hint: string, used: number | null | undefined, total: number | null | undefined, text: (used: number, total: number) => string, levels?: [number, number]) {
    if (used == null || total == null || total <= 0) return { label, hint: 'not reported', value: '—', percent: null, level: 'neutral' as Level }
    const percent = Math.min(100, (used / total) * 100)
    const level: Level = levels && percent >= levels[1] ? 'critical' : levels && percent >= levels[0] ? 'warning' : 'neutral'
    return { label, hint, value: text(used, total), percent, level }
}

const vitals = computed(() => {
    const { host, summary } = props
    const unchecked = Math.max(0, summary.total - summary.with_healthcheck)
    return [
        vital('Memory', 'used by containers', host?.containers_mem_mb, host?.mem_total_mb, (a, b) => `${formatMemMb(a)} of ${formatMemMb(b)}`, [80, 90]),
        vital('CPU load', '1 min average', host?.load_avg_1, host?.nproc, (a, b) => `${a.toFixed(1)} of ${b} cores`, [80, 100]),
        vital('Disk', 'root partition', host?.disk_used_gb, host?.disk_total_gb, (a, b) => `${a} of ${b} GB`, [85, 92]),
        vital('Healthchecks', unchecked > 0 ? `${unchecked} without a check` : 'every service has one', summary.healthy, summary.with_healthcheck, (a, b) => `${a} of ${b} pass`),
    ]
})
</script>

<template>
    <dl class="m-0 grid min-w-0 grid-cols-2 gap-x-6 gap-y-5 carte p-4 sm:p-5 lg:grid-cols-4">
        <div v-for="item in vitals" :key="item.label" class="min-w-0">
            <dt class="text-sm text-doux">{{ item.label }}</dt>
            <dd class="m-0">
                <span class="mt-0.5 block text-[15px] font-medium tabular-nums" :class="TEXT[item.level]">{{ item.value }}</span>
                <span v-if="item.percent != null" class="mt-2 block h-1.5 overflow-hidden rounded-full bg-piste" aria-hidden="true">
                    <span class="block h-full rounded-full" :style="{ width: `${item.percent}%`, background: FILL[item.level] }" />
                </span>
                <span class="mt-1.5 block text-xs text-doux">{{ item.hint }}</span>
            </dd>
        </div>
    </dl>
</template>
