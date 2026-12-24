<script setup lang="ts">
import { computed } from 'vue'

export interface SeoTrendLike {
    level: string
    metric?: string | null
    adjusted_pct?: number | null
    seasonally_adjusted?: boolean
}

const props = defineProps<{
    trend?: SeoTrendLike | null
}>()

interface LevelStyle {
    label: string
    arrow: string
    colorClass: string
}

// Arrow + text, never colour alone. Colours are theme tokens and follow the
// console rule used by the health grade: calm for neutral, green/red only for a
// real direction. The text takes the AA-checked --succes and --danger.
const RISE = 'text-[var(--succes)] border-[color-mix(in_srgb,var(--succes)_35%,transparent)]'
const DROP = 'text-[var(--danger)] border-[color-mix(in_srgb,var(--danger)_35%,transparent)]'
const LEVELS: Record<string, LevelStyle> = {
    strong_up: { label: 'Strong rise', arrow: '↑↑', colorClass: RISE },
    up: { label: 'Rise', arrow: '↑', colorClass: RISE },
    stable: { label: 'Stable', arrow: '→', colorClass: 'text-[var(--doux)] border-[var(--bord)]' },
    down: { label: 'Drop', arrow: '↓', colorClass: DROP },
    strong_down: { label: 'Strong drop', arrow: '↓↓', colorClass: DROP },
    insufficient_data: { label: 'Insufficient data', arrow: '–', colorClass: 'text-[var(--faible)] border-[var(--bord)]' },
}

const METRICS: Record<string, string> = {
    clicks: 'clicks',
    impressions: 'impressions',
}

const style = computed(() => (props.trend ? LEVELS[props.trend.level] ?? null : null))

const title = computed(() => {
    const t = props.trend
    if (!t || !style.value) return ''
    const parts: string[] = [`Visibility trend: ${style.value.label.toLowerCase()}`]
    // adjusted_pct is null for a site that went from zero to something.
    if (t.adjusted_pct != null && t.level !== 'insufficient_data') {
        const sign = t.adjusted_pct > 0 ? '+' : ''
        const metric = t.metric ? METRICS[t.metric] ?? t.metric : null
        parts.push(`${sign}${t.adjusted_pct.toLocaleString('en-US')}%${metric ? ` in ${metric}` : ''}`)
    }
    if (t.seasonally_adjusted) parts.push('seasonally adjusted')
    return parts.join(', ')
})
</script>

<template>
    <span
        v-if="style"
        class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border text-xs font-semibold whitespace-nowrap"
        :class="style.colorClass"
        :title="title"
    >
        <span aria-hidden="true">{{ style.arrow }}</span>
        <span>{{ style.label }}</span>
    </span>
</template>
