<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { computed, onUnmounted, reactive, ref } from 'vue'
import { Alerte, Bouton, CaseACocher, Carte, ChampTexte, ListeDeroulante, Pagination, Tableau } from '../../../theme/src/vue'
import GlassCard from '@/Components/GlassCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import SiteSeoBrief from '@/Components/Sites/SiteSeoBrief.vue'
import { formatDateTimeYear, timeAgo } from '@/lib/format'
import { paginationLabels } from '@/lib/radiank-labels'
import { keywordPagePath, indexVerdictLabel, type SeoBrief } from '@/Types/keywordSeo'

interface Keyword {
    id: number; keyword: string; market: string; tier: string; last_position: number | null
    gsc_position: number | string | null; last_checked_at: string | null
    latest_snapshot: { depth: number; our_url: string | null; target_matched: boolean | null; has_ai_overview: boolean; ai_overview_cites_us: boolean | null; local_pack_position: number | null; knowledge_panel_ours: boolean } | null
}
interface Page {
    url: string
    index: { verdict: string | null; last_crawl_at: string | null } | null
    crux: { has_data: boolean; lcp_ms: number | null; inp_ms: number | null; cls: string | null } | null
    backlinks: { link_count: number } | null
}
const props = defineProps<{
    site: { id: number; alias: string; primary_domain: string }
    canUpdate: boolean
    keywords: { data: Keyword[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null }
    filters: { market?: string; tier?: string; search?: string; targets?: boolean | string }
    markets: string[]
    googleEnabled: boolean
    budget: { spentUsd: number; projectedUsd: number; monthlyUsd: number; blocked: boolean; allowedTiers: string[]; intervals: Record<string, number> }
    pages: Page[]
    competitors: { domain: string; keywords: number; avg_position: number; best_position: number }[]
    aiOverviews: { snapshots: number; with_ai_overview: number; citing_us: number; share_citing: number | null; keywords: { keyword: string; market: string; cites_us: boolean | null }[] }
    brief: SeoBrief | null
}>()
const filters = reactive({ market: props.filters.market ?? '', tier: props.filters.tier ?? '', search: props.filters.search ?? '', targets: props.filters.targets === true || props.filters.targets === '1' })
const loading = ref(false)
const stopStart = router.on('start', () => { loading.value = true })
const stopFinish = router.on('finish', () => { loading.value = false })
onUnmounted(() => { stopStart(); stopFinish() })
const pending = ref<number | null>(null)
const actionError = ref('')
const rhythms: Record<string, string> = { daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly', paused: 'Paused' }
const money = (value: number) => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(value)
const date = (value: string | null) => formatDateTimeYear(value, '—')
const safeUrl = (value: string) => /^https?:\/\//i.test(value) ? value : undefined
function filter() {
    router.get(route('sites.keywords', props.site.id), { ...filters, targets: filters.targets ? 1 : 0 }, { preserveState: true, preserveScroll: true })
}
const pageHref = (page: number) => route('sites.keywords', {
    site: props.site.id,
    ...(props.filters.market ? { market: props.filters.market } : {}),
    ...(props.filters.tier ? { tier: props.filters.tier } : {}),
    ...(props.filters.search ? { search: props.filters.search } : {}),
    ...(props.filters.targets === true || props.filters.targets === '1' ? { targets: 1 } : {}),
    page,
})
function toggle(keyword: Keyword) {
    pending.value = keyword.id
    actionError.value = ''
    router.patch(route('sites.keywords.update', [props.site.id, keyword.id]), { tier: keyword.tier === 'paused' ? 'weekly' : 'paused' }, {
        preserveScroll: true,
        onError: errors => { actionError.value = Object.values(errors).join(' ') },
        onFinish: () => { pending.value = null },
    })
}
const filtered = computed(() => !!(props.filters.market || props.filters.tier || props.filters.search || props.filters.targets === true || props.filters.targets === '1'))
// Without a single keyword there is nothing to filter: neither the form nor the table is shown.
const hasKeywords = computed(() => props.keywords.total > 0 || filtered.value)
const emptyKeywords = () => props.keywords.total || filtered.value ? 'No results for these filters.' : 'No tracked keywords yet. Keywords are added nightly from Search Console or by import.'

// The measured rank, or why there is none.
const rank = (k: Keyword) => k.last_position ?? (k.latest_snapshot ? `> ${k.latest_snapshot.depth}` : k.last_checked_at ? '> 20' : 'Not checked')
const gsc = (k: Keyword) => (k.gsc_position == null ? null : Number(k.gsc_position).toFixed(1))
/** What else the results page shows for this keyword, in words. */
function features(k: Keyword): string[] {
    const s = k.latest_snapshot
    if (!s) return []
    return [
        s.ai_overview_cites_us ? 'AI Overview cites us' : s.has_ai_overview ? 'AI Overview without us' : '',
        s.local_pack_position != null ? `Local pack #${s.local_pack_position}` : '',
        s.knowledge_panel_ours ? 'Our knowledge panel' : '',
    ].filter(Boolean)
}

const columns = [
    { cle: 'keyword', libelle: 'Keyword', principale: true, largeur: '30%' }, { cle: 'last_position', libelle: 'Google rank', numerique: true, largeur: '6rem' },
    { cle: 'gsc_position', libelle: 'GSC, 7 days', numerique: true, largeur: '6rem' }, { cle: 'page', libelle: 'Ranking page' },
    ...(props.canUpdate ? [{ cle: 'action', libelle: 'Action', largeur: '6rem' }] : []),
]
const budgetShare = computed(() => (props.budget.monthlyUsd > 0 ? Math.min(100, (props.budget.spentUsd / props.budget.monthlyUsd) * 100) : 0))
const everyDays = (days: number) => (days === 1 ? 'every day' : `every ${days} days`)
const count = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`
const pageColumns = [{ cle: 'url', libelle: 'URL', principale: true }, { cle: 'index', libelle: 'Indexing', largeur: '18%' }, { cle: 'crawl', libelle: 'Last crawled', largeur: '14%' }, { cle: 'crux', libelle: 'CrUX p75', largeur: '18%' }, { cle: 'backlinks', libelle: 'Bing backlinks', numerique: true, largeur: '13%' }]
</script>

<template>
    <Head :title="`Keywords · ${site.alias}`" />
    <div class="keywords-page flex min-w-0 flex-col gap-6 text-[var(--texte)]" :aria-busy="loading">
        <PageHeader :title="`Keywords · ${site.alias}`" :subtitle="`${count(keywords.total, 'keyword')} on ${site.primary_domain}`">
            <template #actions>
                <a href="#seo-brief" class="rk-bouton rk-bouton-secondaire rk-bouton-moyen max-sm:hidden">SEO brief</a>
                <Bouton :href="route('sites.show', site.id)">Site page</Bouton>
            </template>
        </PageHeader>

        <Alerte v-if="!googleEnabled" ton="alerte">Google checks are off: no DataForSEO key is configured.</Alerte>
        <Alerte v-if="budget.blocked" ton="danger">Monthly budget reached: every check is stopped until next month.</Alerte>
        <Alerte v-else-if="!budget.allowedTiers.includes('weekly')" ton="alerte">Monthly budget nearly reached: only daily checks still run.</Alerte>

        <dl class="carte m-0 grid grid-cols-1 gap-x-8 gap-y-4 p-4 sm:grid-cols-3">
            <div class="min-w-0">
                <dt class="text-sm text-[var(--doux)]">Spent this month, all sites</dt>
                <dd class="m-0">
                    <span class="text-lg font-medium tabular-nums">{{ money(budget.spentUsd) }}</span> <span class="text-sm text-[var(--doux)]">of {{ money(budget.monthlyUsd) }}</span>
                    <span class="mt-1.5 block h-1.5 max-w-60 overflow-hidden rounded-full bg-[var(--piste)]" aria-hidden="true"><span class="block h-full rounded-full" :class="budget.blocked ? 'bg-[var(--etat-erreur)]' : 'bg-[var(--doux)]'" :style="{ width: `${budgetShare}%` }" /></span>
                </dd>
            </div>
            <div class="min-w-0">
                <dt class="text-sm text-[var(--doux)]">Projected by month end</dt>
                <dd class="m-0 text-lg font-medium tabular-nums" :class="budget.projectedUsd > budget.monthlyUsd ? 'text-[var(--alerte)]' : ''">{{ money(budget.projectedUsd) }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-sm text-[var(--doux)]">Real check intervals</dt>
                <dd class="m-0 text-sm leading-6"><span v-for="(days, tier) in budget.intervals" :key="tier" class="block">{{ rhythms[tier] ?? tier }}: {{ everyDays(days) }}</span></dd>
            </div>
        </dl>

        <Carte titre="Tracked keywords" class="min-w-0">
            <template #entete-droite><span class="text-sm font-normal tabular-nums text-[var(--doux)]">{{ keywords.total }}</span></template>
            <p v-if="!hasKeywords" class="m-0 text-sm text-[var(--doux)]">{{ emptyKeywords() }}</p>
            <section v-else aria-label="Tracked keywords" class="flex min-w-0 flex-col gap-4">
                <form class="rk-rangee-champs max-sm:!grid max-sm:grid-cols-2 max-sm:items-center max-sm:[&>:first-child]:col-span-2" @submit.prevent="filter">
                    <ChampTexte v-model="filters.search" libelle="Search" class="min-w-0 flex-1" />
                    <ListeDeroulante v-model="filters.market" libelle="Market" :options="[{ valeur: '', libelle: 'All' }, ...markets.map(market => ({ valeur: market, libelle: market }))]" :desactive="loading" />
                    <ListeDeroulante v-model="filters.tier" libelle="Frequency" :options="[{ valeur: '', libelle: 'All' }, ...Object.entries(rhythms).map(([valeur, libelle]) => ({ valeur, libelle }))]" :desactive="loading" />
                    <CaseACocher v-model="filters.targets" libelle="Targets only" :desactive="loading" />
                    <Bouton type="submit" class="shrink-0" :charge="loading">Filter</Bouton>
                </form>
                <p v-if="actionError" role="alert" class="text-[var(--danger)]">{{ actionError }}</p>

                <!-- Phone: one compact block per keyword, the rank where the eye lands. -->
                <ul v-if="keywords.data.length" class="m-0 list-none divide-y divide-[var(--bord)] p-0 sm:hidden">
                    <li v-for="k in keywords.data" :key="k.id" class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 py-3">
                        <div class="min-w-0">
                            <p class="m-0 text-[15px] font-medium leading-snug [overflow-wrap:anywhere]" :class="{ 'text-[var(--doux)]': k.tier === 'paused' }">{{ k.keyword }}</p>
                            <p class="m-0 text-[13px] text-[var(--doux)]">{{ [k.market, (rhythms[k.tier] ?? k.tier).toLowerCase(), gsc(k) ? `GSC ${gsc(k)}` : ''].filter(Boolean).join(', ') }}</p>
                            <a v-if="k.latest_snapshot?.our_url" :href="safeUrl(k.latest_snapshot.our_url)" class="lien-discret mt-1 inline-block text-[13px] [overflow-wrap:anywhere]">{{ keywordPagePath(k.latest_snapshot.our_url) }}</a>
                            <p v-if="k.latest_snapshot?.target_matched === false" class="m-0 text-[13px] text-[var(--alerte)]">Not the target page</p>
                            <p v-if="features(k).length" class="m-0 text-[13px] text-[var(--doux)]">{{ features(k).join(', ') }}</p>
                        </div>
                        <div class="flex flex-col items-end justify-between gap-2">
                            <span class="whitespace-nowrap text-right tabular-nums" :class="k.last_position != null ? 'text-xl font-medium' : 'text-[13px] text-[var(--doux)]'"><span class="block text-xs font-normal text-[var(--doux)]"><span class="sr-only">Google </span>rank </span>{{ rank(k) }}</span>
                            <Bouton v-if="canUpdate" variante="discret" taille="petit" class="-mr-3.5" :charge="pending === k.id" :desactive="pending !== null || loading" :aria-label="`${k.tier === 'paused' ? 'Resume' : 'Pause'}: ${k.keyword}`" @click="toggle(k)">{{ k.tier === 'paused' ? 'Resume' : 'Pause' }}</Bouton>
                        </div>
                    </li>
                </ul>
                <p v-else class="m-0 text-sm text-[var(--doux)] sm:hidden">{{ emptyKeywords() }}</p>

                <Tableau class="tableau-nu keyword-table max-sm:hidden" largeurMin="42rem" disposition="fixe" :colonnes="columns" :compact="true" :lignes="keywords.data" cle-ligne="id" libelle="Tracked keywords" :chargement="loading" :vide="emptyKeywords()">
                    <template #cellule-keyword="{ ligne }">
                        <span class="block font-medium" :class="{ 'keyword-paused': ligne.tier === 'paused' }">{{ ligne.keyword }}</span>
                        <span class="block text-xs font-normal text-[var(--doux)]">{{ ligne.market }}, {{ (rhythms[ligne.tier] ?? ligne.tier).toLowerCase() }}<span v-if="ligne.last_checked_at" :title="date(ligne.last_checked_at)">, checked {{ timeAgo(ligne.last_checked_at) }}</span></span>
                    </template>
                    <template #cellule-last_position="{ ligne }"><span :class="ligne.last_position != null ? 'text-base font-medium' : 'text-[var(--doux)]'">{{ rank(ligne) }}</span></template>
                    <template #cellule-gsc_position="{ ligne }">{{ gsc(ligne) ?? '—' }}</template>
                    <template #cellule-page="{ ligne }"><a v-if="ligne.latest_snapshot?.our_url" :href="safeUrl(ligne.latest_snapshot.our_url)" :title="ligne.latest_snapshot.our_url" class="lien-discret line-clamp-2 pb-0.5">{{ keywordPagePath(ligne.latest_snapshot.our_url) }}</a><span v-else>—</span><span v-if="ligne.latest_snapshot?.target_matched === false" class="block text-xs text-[var(--alerte)]">Not the target page</span><span v-if="features(ligne).length" class="block text-xs text-[var(--doux)]">{{ features(ligne).join(', ') }}</span></template>
                    <template #cellule-action="{ ligne }"><Bouton variante="discret" taille="petit" class="-ml-2.5" :charge="pending === ligne.id" :desactive="pending !== null || loading" :aria-label="`${ligne.tier === 'paused' ? 'Resume' : 'Pause'}: ${ligne.keyword}`" @click="toggle(ligne)">{{ ligne.tier === 'paused' ? 'Resume' : 'Pause' }}</Bouton></template>
                </Tableau>
                <Pagination v-if="keywords.last_page > 1" :page="keywords.current_page" :nombre-pages="keywords.last_page" :lien="pageHref" libelle="Keyword pages" v-bind="paginationLabels" />
            </section>
        </Carte>

        <Carte titre="Tracked pages" class="min-w-0">
            <template #entete-droite><span class="text-sm font-normal text-[var(--doux)]">{{ pages.length >= 100 ? 'first 100' : pages.length }}</span></template>
            <p v-if="!pages.length" class="m-0 text-sm text-[var(--doux)]">No tracked pages yet.</p>
            <Tableau v-else class="tableau-nu" disposition="fixe" empilerMobile :colonnes="pageColumns" :lignes="pages" cle-ligne="url" libelle="Tracked pages">
                <template #cellule-url="{ ligne }"><a :href="safeUrl(ligne.url)" :title="ligne.url" class="lien-discret line-clamp-2 pb-0.5">{{ keywordPagePath(ligne.url) }}</a></template>
                <template #cellule-index="{ ligne }">{{ indexVerdictLabel(ligne.index?.verdict) }}</template>
                <template #cellule-crawl="{ ligne }"><span v-if="!ligne.index?.last_crawl_at" class="cellule-vide">—</span><span v-else :title="date(ligne.index.last_crawl_at)">{{ timeAgo(ligne.index.last_crawl_at) }}</span></template>
                <template #cellule-crux="{ ligne }"><span v-if="!ligne.crux" class="cellule-vide">—</span><span v-else-if="!ligne.crux.has_data">Not enough data</span><span v-else class="flex flex-wrap gap-x-3"><span class="whitespace-nowrap">LCP {{ ligne.crux.lcp_ms ?? '—' }} ms</span><span class="whitespace-nowrap">INP {{ ligne.crux.inp_ms ?? '—' }} ms</span><span class="whitespace-nowrap">CLS {{ ligne.crux.cls ?? '—' }}</span></span></template>
                <template #cellule-backlinks="{ ligne }"><span v-if="ligne.backlinks?.link_count == null" class="cellule-vide">—</span><template v-else>{{ ligne.backlinks.link_count }}</template></template>
            </Tableau>
        </Carte>

        <div class="grid min-w-0 grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <Carte titre="Recurring competitors" class="min-w-0">
                <template #entete-droite><span class="text-sm font-normal text-[var(--doux)]">28 d</span></template>
                <ul v-if="competitors.length" class="m-0 list-none divide-y divide-[var(--bord)] p-0">
                    <li v-for="c in competitors" :key="c.domain" class="flex items-baseline justify-between gap-4 py-2.5 text-sm">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ c.domain }}<span class="block text-[13px] text-[var(--doux)]">on {{ count(c.keywords, 'keyword') }}</span></span>
                        <span class="shrink-0 text-right tabular-nums"><span class="font-medium">{{ Number(c.avg_position).toFixed(1) }}</span> <span class="text-[var(--doux)]">average</span><span class="block text-[13px] text-[var(--doux)]">best {{ c.best_position }}</span></span>
                    </li>
                </ul>
                <p v-else class="m-0 text-sm text-[var(--doux)]">No domain came up often enough to be a competitor.</p>
            </Carte>
            <Carte titre="AI Overviews" class="min-w-0">
                <template #entete-droite><span class="text-sm font-normal text-[var(--doux)]">28 d</span></template>
                <p v-if="aiOverviews.share_citing === null" class="m-0 text-sm text-[var(--doux)]">{{ aiOverviews.snapshots ? `No AI Overview seen in ${count(aiOverviews.snapshots, 'check')}.` : 'No check yet.' }}</p>
                <template v-else>
                    <p class="m-0"><span class="text-2xl tabular-nums">{{ (aiOverviews.share_citing * 100).toFixed(0) }}%</span> <span class="text-sm text-[var(--doux)]">cite us</span></p>
                    <p class="m-0 text-sm text-[var(--doux)]">{{ aiOverviews.citing_us }} of {{ count(aiOverviews.with_ai_overview, 'AI Overview') }} seen in {{ count(aiOverviews.snapshots, 'check') }}</p>
                </template>
                <details v-if="aiOverviews.keywords.length" class="mt-3">
                    <summary class="w-fit cursor-pointer py-2 text-sm">{{ count(aiOverviews.keywords.length, 'keyword') }} with an AI Overview</summary>
                    <ul class="m-0 list-none divide-y divide-[var(--bord)] p-0 text-sm">
                        <li v-for="keyword in aiOverviews.keywords" :key="`${keyword.market}:${keyword.keyword}`" class="flex items-baseline justify-between gap-4 py-2">
                            <span class="min-w-0 [overflow-wrap:anywhere]">{{ keyword.keyword }} <span class="text-[var(--doux)]">{{ keyword.market }}</span></span>
                            <span class="shrink-0 text-[var(--doux)]">{{ keyword.cites_us === null ? 'Unknown' : keyword.cites_us ? 'Cites us' : 'Without us' }}</span>
                        </li>
                    </ul>
                </details>
            </Carte>
        </div>
        <GlassCard :padding="4" id="seo-brief" class="scroll-mt-6 min-w-0">
            <SiteSeoBrief :site-id="site.id" :brief="brief" :can-update="canUpdate" />
        </GlassCard>
    </div>
</template>

<style scoped>
@layer components {
    .keywords-page { overflow-x: clip; }
    .keywords-page :deep(th), .keywords-page :deep(td) { white-space: normal; overflow-wrap: anywhere; }
    .keyword-paused { font-weight: 400; color: var(--doux); }
    @media (max-width: 639px) {
        /* An empty value (a dash) adds a line and says nothing: its cell is left out of the stacked row. */
        .keywords-page :deep(.rk-tableau--empile td:has(.cellule-vide:only-child)) { display: none; }
    }
}
</style>
