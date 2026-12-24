<script setup lang="ts">
// The monitors that deserve a look, worst first (the server sorts them: down, no check yet, then the
// lowest health score). One list for what used to be two charts over the same names: state, 30-day
// strip, uptime and health score on one row, with room for the whole name.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Carte } from '../../../theme/src/vue'
import StateDot from '@/Components/StateDot.vue'
import UptimeStrip from '@/Components/Overview/UptimeStrip.vue'
import { ensureUniqueLabels } from '@/lib/chartBuckets'
import { TONE_TEXT, healthScoreTone, monitorState, uptimeTone, type Tone } from '@/lib/state'
import type { SiteHealth } from '@/Components/Overview/overviewTypes'

const props = defineProps<{ sites: SiteHealth[] }>()

const MAX_ROWS = 8
const rows = computed(() => props.sites.slice(0, MAX_ROWS))

// A short label: the " — homepage" suffix goes only when the site has a single row in the list; with several
// rows of one site the full names stay, or "charlie" would read as the site next to "charlie — api".
const rowsPerSite = computed(() => {
    const perSite = new Map<string, number>()
    for (const s of rows.value) perSite.set(s.site, (perSite.get(s.site) ?? 0) + 1)
    return perSite
})
const label = (site: SiteHealth) =>
    rowsPerSite.value.get(site.site) === 1
        ? site.name.replace(/\s+[—–-]\s+homepage$/i, '').trim() || site.site
        : site.name
const labels = computed(() => ensureUniqueLabels(rows.value.map(label)))

const uptimeClass = (pct: number | null | undefined) => (uptimeTone(pct) === 'ok' ? '' : TONE_TEXT[uptimeTone(pct)])
const uptimeText = (pct: number | null | undefined) => (pct == null ? 'No data' : `${pct.toFixed(2)}%`)

// A healthy score is drawn in the calm slate: only a low score takes a state colour.
const SCORE_COLOR: Record<Tone, string> = {
    ok: 'var(--teinte-ardoise)',
    warning: 'var(--etat-avert)',
    danger: 'var(--etat-erreur)',
    info: 'var(--teinte-ardoise)',
    neutral: 'var(--teinte-ardoise)',
    muted: 'var(--teinte-ardoise)',
}
const COLUMNS = 'lg:grid lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1.4fr)_5.5rem_minmax(0,0.8fr)] lg:items-center lg:gap-x-6'
</script>

<template>
    <Carte class="min-w-0 p-0!" aria-labelledby="ov-watch" data-testid="monitors-to-watch">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 pb-3 pt-4">
            <h2 id="ov-watch" class="text-base font-medium">Monitors to watch</h2>
            <Link v-if="rows.length" href="/monitors" class="text-sm text-[var(--accent)] underline-offset-2 hover:underline">All monitors</Link>
        </div>
        <template v-if="rows.length">
            <div class="hidden border-b border-[var(--bord)] px-4 pb-2 text-xs text-[var(--doux)] lg:grid" :class="COLUMNS" aria-hidden="true">
                <span>Monitor</span>
                <span>Last 30 days</span>
                <span class="text-right">Uptime</span>
                <span>Health score</span>
            </div>
            <ul class="divide-y divide-[var(--bord)] max-lg:border-t max-lg:border-[var(--bord)]">
                <li v-for="(site, index) in rows" :key="site.monitor_id">
                    <Link
                        :href="`/monitors/${site.monitor_id}`"
                        class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2 px-4 py-2.5 text-sm transition-colors hover:bg-[var(--color-surface-1)]"
                        :class="COLUMNS"
                    >
                        <span class="flex min-w-0 items-center gap-2.5">
                            <StateDot
                                :tone="monitorState(site.status ?? 'pending').tone"
                                :label="monitorState(site.status ?? 'pending').label"
                                :pulse="site.status === 'down'"
                            />
                            <span class="monitor-name truncate" :title="site.name">{{ labels[index] }}</span>
                            <span v-if="site.status === 'down'" class="shrink-0 text-[var(--danger)]" aria-hidden="true">Down</span>
                        </span>
                        <UptimeStrip class="max-lg:order-3 max-lg:col-span-2" :days="site.timeline ?? []" />
                        <span class="text-right tabular-nums" :class="uptimeClass(site.uptime_30d)">{{ uptimeText(site.uptime_30d) }}</span>
                        <span class="hidden items-center gap-3 lg:flex" role="img" :aria-label="`Health score ${site.score} out of 100`">
                            <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--piste)]">
                                <span class="block h-full rounded-full" :style="{ width: `${site.score}%`, background: SCORE_COLOR[healthScoreTone(site.score)] }" />
                            </span>
                            <span class="w-7 text-right tabular-nums">{{ site.score }}</span>
                        </span>
                    </Link>
                </li>
            </ul>
        </template>
        <p v-else class="border-t border-[var(--bord)] px-4 py-6 text-sm text-[var(--doux)]">No monitor to show yet.</p>
    </Carte>
</template>
