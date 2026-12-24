<script setup lang="ts">
// Audience and speed of the site over 28 days: search clicks first, then users, rank, TTFB, Lighthouse.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Carte, Variation } from '../../../theme/src/vue'
import { formatMs, formatNumber, timeAgo } from '@/lib/format'
import { searchClicksDetail } from '@/Types/kpiHistory'
import type { SeoData } from '@/Types/siteCockpit'

const props = defineProps<{ siteId: number; seo: SeoData | null }>()

// Nothing measured at all: one sentence rather than a card of dashes.
const empty = computed(() => {
    const seo = props.seo
    return !seo || (seo.search_clicks?.total == null && seo.ga4?.users_28d == null && seo.position_avg == null && seo.ttfb_p75 == null && !seo.lighthouse)
})

const clicks = computed(() => props.seo?.search_clicks ?? null)
const clicksDetail = computed(() => searchClicksDetail(clicks.value?.google?.clicks, clicks.value?.bing?.clicks))

const ttfbClass = computed(() => {
    const ms = props.seo?.ttfb_p75
    if (ms == null || ms < 800) return 'text-[var(--texte)]'
    return ms < 2000 ? 'text-[var(--alerte)]' : 'text-[var(--danger)]'
})

const figures = computed(() => {
    const seo = props.seo
    const users = seo?.ga4?.users_28d
    return [
        { label: 'Users', value: formatNumber(users == null ? null : Math.round(users)), class: 'text-[var(--texte)]' },
        { label: 'Average rank', value: seo?.position_avg != null ? seo.position_avg.toFixed(1) : '—', class: 'text-[var(--texte)]' },
        { label: 'Server response', value: formatMs(seo?.ttfb_p75 ?? null), class: ttfbClass.value },
    ]
})

// Same 90/50 thresholds as LighthouseScores.vue; a good score stays neutral.
const scoreClass = (v: number | null) => (v == null || v >= 90 ? 'text-[var(--texte)]' : v >= 50 ? 'text-[var(--alerte)]' : 'text-[var(--danger)]')
const scores = computed(() => {
    const lh = props.seo?.lighthouse
    if (!lh) return null
    return [
        { label: 'Performance', value: lh.performance },
        { label: 'SEO', value: lh.seo },
        { label: 'Accessibility', value: lh.accessibility },
        { label: 'Best practices', value: lh.best_practices },
    ]
})
</script>

<template>
    <Carte titre="Search and speed" class="flex min-w-0 flex-col">
        <template #entete-droite><span class="text-[13px] font-normal text-[var(--doux)]">28 d</span></template>

        <p v-if="empty" class="m-0 text-sm text-[var(--doux)]">No search or speed figure for this site yet.</p>
        <template v-else>
        <div>
            <p class="m-0 text-sm text-[var(--doux)]">Search clicks</p>
            <p class="m-0 flex flex-wrap items-baseline gap-x-2.5">
                <span class="text-2xl tabular-nums text-[var(--texte)]">{{ formatNumber(clicks?.total) }}</span>
                <Variation v-if="clicks?.change_pct != null" :valeur="clicks.change_pct" format="pourcent" locale="en-US" reference="vs the previous 28 days" class="text-sm font-medium tabular-nums" />
            </p>
            <p v-if="clicksDetail" class="m-0 text-xs tabular-nums text-[var(--doux)]">{{ clicksDetail }}</p>
        </div>

        <dl class="m-0 mt-4 grid grid-cols-3 gap-3 border-t border-[var(--bord)] pt-4">
            <div v-for="f in figures" :key="f.label" class="min-w-0">
                <dt class="text-xs text-[var(--doux)]">{{ f.label }}</dt>
                <dd class="m-0 text-base font-medium tabular-nums" :class="f.class">{{ f.value }}</dd>
            </div>
        </dl>

        <div class="mt-4 border-t border-[var(--bord)] pt-4">
            <p class="m-0 flex items-baseline justify-between gap-3 text-sm text-[var(--texte)]">
                Lighthouse
                <span v-if="seo?.lighthouse?.scored_at" class="text-xs text-[var(--doux)]">{{ timeAgo(seo.lighthouse.scored_at) }}</span>
            </p>
            <dl v-if="scores" class="m-0 mt-2 grid grid-cols-2 gap-x-6 gap-y-1.5">
                <div v-for="s in scores" :key="s.label" class="flex items-baseline justify-between gap-2 text-sm">
                    <dt class="min-w-0 text-[var(--doux)]">{{ s.label }}</dt>
                    <dd class="m-0 font-medium tabular-nums" :class="scoreClass(s.value)">{{ s.value ?? '—' }}</dd>
                </div>
            </dl>
            <p v-else class="m-0 mt-1 text-sm text-[var(--doux)]">No audit yet.</p>
        </div>

        <p class="m-0 mt-auto pt-4 text-sm">
            <Link :href="route('kpi-trends.index', { site: siteId })" class="lien-discret">KPI details</Link>
        </p>
        </template>
    </Carte>
</template>
