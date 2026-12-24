<script setup lang="ts">
// Seven bare bars, one per day, the weekday under each bar: the 1.0 mockup's `.week`. No axis and no
// figures on the bars; the values are in the accessible name. A day with incidents takes the full tint,
// the others the faint one.
import { computed } from 'vue'

const props = defineProps<{
    days: Array<{ date: string; count: number }>
    /** Name of a `--teinte-*` token of the theme. */
    teinte: 'or' | 'ciel' | 'corail' | 'sauge' | 'lilas' | 'ardoise'
    noun?: string
}>()

const MAX_HEIGHT = 64
const MIN_HEIGHT = 8

const weekday = (date: string) => new Date(`${date}T00:00:00Z`).toLocaleDateString('en-US', { weekday: 'short', timeZone: 'UTC' })

const bars = computed(() => {
    const max = Math.max(1, ...props.days.map((d) => d.count))
    return props.days.map((d) => ({
        key: d.date,
        label: weekday(d.date),
        on: d.count > 0,
        height: d.count > 0 ? Math.max(MIN_HEIGHT * 2, Math.round((d.count / max) * MAX_HEIGHT)) : MIN_HEIGHT,
    }))
})

const label = computed(
    () => `${props.noun ?? 'Incidents'} over the last 7 days: ${props.days.map((d) => `${weekday(d.date)} ${d.count}`).join(', ')}`,
)
</script>

<template>
    <div class="grid min-h-[72px] grid-cols-7 items-end gap-1.5 text-center text-xs text-[var(--doux)]" role="img" :aria-label="label">
        <span v-for="bar in bars" :key="bar.key" class="grid content-end gap-1" aria-hidden="true">
            <i
                class="block rounded-md"
                :style="{
                    height: `${bar.height}px`,
                    background: bar.on ? `var(--teinte-${teinte})` : `color-mix(in srgb, var(--teinte-${teinte}) 40%, var(--surface))`,
                }"
            />
            {{ bar.label }}
        </span>
    </div>
</template>
