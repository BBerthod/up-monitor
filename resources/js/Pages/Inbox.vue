<script setup lang="ts">
import { Icone } from '../../theme/src/vue'
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import GlassCard from '@/Components/GlassCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import StateDot from '@/Components/StateDot.vue'
import TriageItem from '@/Components/Triage/TriageItem.vue'
import { SEGMENT_ACTIVE, TONE_CARD, TONE_TEXT, severityState, type Tone } from '@/lib/state'
import { usePageLoading } from '@/Composables/usePageLoading'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

interface PaginatedItems {
    data: TriageItemData[]
    links: Array<{ url: string | null; label: string; active: boolean }>
    last_page: number
    total: number
}
interface InboxCounts { total: number; critical?: number; warning?: number; info?: number }
interface SeverityCounts { critical: number; warning: number; info: number }
interface GroupCounts { [key: string]: number }
interface Suggestion { label: string; url: string; count?: number }
// `tone` is set for a severity group (a state), `dotColor` for a domain or site group (a category).
interface GroupSection { key: string; label: string; dotColor: string; tone?: Tone; items: TriageItemData[]; totalCount: number }

// Selected filter chip: a plain filled surface, no tone (only warning and danger tint, as elsewhere).
const ACTIVE_PILL = 'border-[var(--bord-champ)] bg-[var(--surface)] text-[var(--texte)]'

const props = defineProps<{
    items?: PaginatedItems | null
    counts?: InboxCounts | null
    severityCounts?: SeverityCounts | null
    filters?: { severity?: string; domain?: string; site?: string } | null
    group?: 'severity' | 'domain' | 'site'
    groupCounts?: GroupCounts | null
    suggestions?: Suggestion[] | null
}>()

useRealtimeUpdates({
    onInsightChanged: ['items', 'counts', 'severityCounts', 'groupCounts'],
    onIncidentCreated: ['items', 'counts', 'severityCounts', 'groupCounts'],
    onIncidentResolved: ['items', 'counts', 'severityCounts', 'groupCounts'],
})

const { isLoading } = usePageLoading()
const activeGroup = computed(() => props.group ?? 'severity')
const activeSeverity = computed(() => props.filters?.severity ?? '')
// counts.total = WARNING+CRITICAL only (nav badge rule); the inbox lists
// everything open, so totals here sum all severities.
const openTotal = computed(() => (props.severityCounts?.critical ?? 0)
    + (props.severityCounts?.warning ?? 0) + (props.severityCounts?.info ?? 0))

function setFilter(severity: string) {
    router.get('/inbox', {
        ...(severity ? { severity } : {}),
        ...(props.group && props.group !== 'severity' ? { group: props.group } : {}),
    }, { preserveState: true, replace: true })
}
function setGroup(g: 'severity' | 'domain' | 'site') {
    router.get('/inbox', {
        ...(props.filters?.severity ? { severity: props.filters.severity } : {}),
        ...(g !== 'severity' ? { group: g } : {}),
    }, { preserveState: true, replace: true })
}

const domMeta: Record<string, { label: string; dot: string }> = {
    availability:   { label: 'Availability',   dot: 'bg-emerald-400' },
    seo_business:   { label: 'SEO & Business', dot: 'bg-blue-400' },
    infrastructure: { label: 'Infrastructure', dot: 'bg-violet-400' },
    alerting:       { label: 'Alerting',       dot: 'bg-amber-400' },
}
const groupedSections = computed((): GroupSection[] => {
    const data = props.items?.data ?? []
    if (!data.length) return []
    const g = activeGroup.value
    const buckets = new Map<string, TriageItemData[]>()
    for (const item of data) {
        const key = g === 'severity' ? item.severity : g === 'domain' ? item.domain : (item.site?.name ?? item.server?.name ?? 'Unknown')
        if (!buckets.has(key)) buckets.set(key, [])
        buckets.get(key)!.push(item)
    }
    const out: GroupSection[] = []
    if (g === 'severity') {
        for (const key of ['critical', 'warning', 'info']) {
            if (!buckets.has(key)) continue
            const state = severityState(key)
            out.push({ key, label: state.label, dotColor: '', tone: state.tone, items: buckets.get(key)!, totalCount: props.groupCounts?.[key] ?? buckets.get(key)!.length })
        }
    } else if (g === 'domain') {
        for (const [key, items] of buckets) {
            const m = domMeta[key] ?? { label: key, dot: 'bg-zinc-500' }
            out.push({ key, label: m.label, dotColor: m.dot, items, totalCount: props.groupCounts?.[key] ?? items.length })
        }
    } else {
        for (const [key, items] of buckets) {
            out.push({ key, label: key, dotColor: 'bg-zinc-400', items, totalCount: props.groupCounts?.[key] ?? items.length })
        }
    }
    return out
})
const collapsed = ref<Record<string, boolean>>({})
function toggleSection(key: string) { collapsed.value = { ...collapsed.value, [key]: !collapsed.value[key] } }
</script>

<template>
    <Head title="Inbox" />

    <div class="space-y-6">
        <PageHeader title="Inbox" :description="openTotal ? `${openTotal} item${openTotal > 1 ? 's' : ''} to address` : 'Your triage queue'">
            <template #actions>
                <span v-if="counts?.critical" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-red-500/10 border border-red-500/20 text-[var(--danger)] text-xs font-semibold">
                    {{ counts.critical }} critical
                </span>
            </template>
        </PageHeader>

        <!-- ─── Control bar ─────────────────────────────────────────────────── -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-1.5 flex-wrap">
                <button
                    v-for="pill in [
                        { value: '',         label: 'All',      count: openTotal,                  tone: null,      activeClass: ACTIVE_PILL },
                        { value: 'critical', label: 'Critical', count: severityCounts?.critical ?? 0,      tone: 'danger',  activeClass: `${TONE_CARD.danger} ${TONE_TEXT.danger}` },
                        { value: 'warning',  label: 'Warning',  count: severityCounts?.warning ?? 0,       tone: 'warning', activeClass: `${TONE_CARD.warning} ${TONE_TEXT.warning}` },
                        { value: 'info',     label: 'Info',     count: severityCounts?.info ?? 0,          tone: 'neutral', activeClass: ACTIVE_PILL },
                    ]"
                    :key="pill.value"
                    type="button"
                    :class="['puce-tactile inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                        activeSeverity === pill.value ? pill.activeClass : 'surface-pleine text-[var(--doux)] hover:text-[var(--texte)]']"
                    @click="setFilter(pill.value)"
                >
                    <StateDot v-if="pill.tone" :tone="pill.tone as Tone" :label="pill.label" size="sm" decorative />
                    {{ pill.label }}
                    <span class="font-mono">{{ pill.count }}</span>
                </button>
            </div>
            <div class="surface-pleine flex items-center p-0.5 flex-shrink-0 self-start sm:self-auto">
                <span class="text-xs text-[var(--doux)] px-2 whitespace-nowrap">Group:</span>
                <button
                    v-for="g in (['severity', 'domain', 'site'] as const)"
                    :key="g"
                    type="button"
                    :class="['puce-tactile px-3 py-1 rounded-md text-xs font-medium transition-colors capitalize', activeGroup === g ? SEGMENT_ACTIVE :'text-[var(--doux)] hover:text-[var(--texte)]']"
                    @click="setGroup(g)"
                >{{ g }}</button>
            </div>
        </div>

        <!-- ─── Items ──────────────────────────────────────────────────────── -->
        <div v-if="!isLoading">
            <template v-if="items?.data?.length">
                <GlassCard v-for="section in groupedSections" :key="section.key" :padding="2" class="mb-4">
                    <button type="button" class="w-full flex items-center gap-2 py-2 px-1 text-left group/sec max-sm:min-h-11" @click="toggleSection(section.key)">
                        <StateDot v-if="section.tone" :tone="section.tone" :label="section.label" decorative />
                        <span v-else class="w-2 h-2 rounded-full flex-shrink-0" :class="section.dotColor" />
                        <span class="text-xs font-semibold uppercase tracking-widest text-[var(--doux)] group-hover/sec:text-zinc-400 transition-colors">{{ section.label }}</span>
                        <span class="text-xs font-mono text-zinc-700">{{ section.totalCount }}</span>
                        <span class="ml-auto inline-flex size-6 items-center justify-center text-[var(--doux)] group-hover/sec:text-[var(--texte)] transition-colors">
                            <Icone nom="chevron-bas" taille="sm" class="transition-transform" :class="collapsed[section.key] ? '-rotate-90' : ''" />
                        </span>
                    </button>
                    <div v-if="!collapsed[section.key]" class="divide-y divide-[var(--color-border)] border-t border-[var(--color-border)]">
                        <TriageItem v-for="item in section.items" :key="item.id" :item="item" />
                    </div>
                </GlassCard>
            </template>

            <!-- Calm / empty state -->
            <div v-else class="flex flex-col items-center justify-center py-16 text-center carte space-y-6">
                <div class="p-4 rounded-carte bg-emerald-500/10">
                    <Icone nom="succes" taille="xl" class="text-[var(--succes)]" />
                </div>
                <div>
                    <h4 class="text-lg font-semibold text-white">All clear</h4>
                    <p class="text-sm text-[var(--doux)] mt-1 max-w-sm mx-auto">No open items. Everything is running smoothly.</p>
                    <div v-if="counts != null" class="flex items-center justify-center gap-6 mt-5 flex-wrap">
                        <div class="text-center"><p class="text-2xl font-bold font-mono text-white">{{ counts.total ?? 0 }}</p><p class="text-xs text-zinc-600 uppercase tracking-wide mt-0.5">Open</p></div>
                        <div class="w-px h-8 bg-white/5" />
                        <div class="text-center"><p class="text-2xl font-bold font-mono text-[var(--doux)]">{{ counts.critical ?? 0 }}</p><p class="text-xs text-zinc-600 uppercase tracking-wide mt-0.5">Critical</p></div>
                        <div class="w-px h-8 bg-white/5" />
                        <div class="text-center"><p class="text-2xl font-bold font-mono text-amber-400">{{ counts.warning ?? 0 }}</p><p class="text-xs text-zinc-600 uppercase tracking-wide mt-0.5">Warning</p></div>
                    </div>
                </div>
                <div v-if="suggestions?.length" class="w-full max-w-sm space-y-2 px-4">
                    <p class="text-xs text-zinc-600 uppercase tracking-wider text-left mb-1">Next steps</p>
                    <a v-for="s in suggestions" :key="s.url" :href="s.url" class="flex items-center justify-between px-4 py-2.5 rounded-lg bg-white/[0.03] border border-white/5 hover:bg-white/[0.06] hover:border-white/10 transition-colors group/sug">
                        <span class="text-sm text-zinc-300 group-hover/sug:text-white transition-colors">{{ s.label }}</span>
                        <div class="flex items-center gap-1.5">
                            <span v-if="s.count != null" class="text-xs font-mono text-zinc-600">{{ s.count }}</span>
                            <Icone nom="chevron-droite" taille="xs" class="text-zinc-700 group-hover/sug:text-zinc-400 transition-colors" />
                        </div>
                    </a>
                </div>
            </div>
        </div>

        <!-- Skeleton while navigating -->
        <div v-else class="space-y-2">
            <div v-for="i in 5" :key="i" class="h-16 carte animate-pulse" />
        </div>

        <!-- Pagination (Laravel standard links) -->
        <div v-if="(items?.last_page ?? 0) > 1" class="flex flex-wrap justify-center gap-2 pt-4">
            <template v-for="link in items?.links" :key="link.label">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    :class="['px-3 py-1.5 text-xs font-medium rounded-md transition-colors font-mono',
                        link.active
                            ? 'bg-accent-fond text-accent border border-accent-trait/40'
                            : 'text-[var(--doux)] hover:text-zinc-300 hover:bg-white/5']"
                    v-html="link.label"
                />
                <span
                    v-else
                    class="px-3 py-1.5 text-xs font-medium text-zinc-700 font-mono"
                    v-html="link.label"
                />
            </template>
        </div>
    </div>
</template>
