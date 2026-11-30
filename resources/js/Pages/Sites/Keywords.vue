<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { onUnmounted, reactive, ref } from 'vue'
import { Bouton, CaseACocher, Etiquette, ChampTexte, ListeDeroulante, Tableau } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import GlassCard from '@/Components/GlassCard.vue'
import SiteSeoBrief from '@/Components/Sites/SiteSeoBrief.vue'
import { usePageTitle } from '@/Composables/usePageMeta'
import { formatDate, formatDateTimeYear } from '@/lib/format'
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
usePageTitle(() => `Keywords · ${props.site.alias}`)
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
function navigate(url: string | null) {
    if (url) router.get(url, {}, { preserveState: true, preserveScroll: true })
}
function toggle(keyword: Keyword) {
    pending.value = keyword.id
    actionError.value = ''
    router.patch(route('sites.keywords.update', [props.site.id, keyword.id]), { tier: keyword.tier === 'paused' ? 'weekly' : 'paused' }, {
        preserveScroll: true,
        onError: errors => { actionError.value = Object.values(errors).join(' ') },
        onFinish: () => { pending.value = null },
    })
}
const emptyKeywords = () => props.keywords.total ? 'No results for these filters.' : 'No tracked keywords yet. Keywords are added nightly from Search Console or by import.'
const columns = [
    { cle: 'keyword', libelle: 'Keyword', principale: true, largeur: '17%' }, { cle: 'market', libelle: 'Market', largeur: '6%' },
    { cle: 'tier', libelle: 'Frequency', largeur: '5.5rem' }, { cle: 'last_position', libelle: 'Google rank', numerique: true },
    { cle: 'gsc_position', libelle: 'GSC · 7 days', numerique: true }, { cle: 'page', libelle: 'Ranking page', largeur: '16%' },
    { cle: 'ai', libelle: 'AI Overview' }, { cle: 'local', libelle: 'Local pack', largeur: '8.5rem' }, { cle: 'last_checked_at', libelle: 'Last checked', largeur: '7rem' }, { cle: 'action', libelle: 'Action', largeur: '6rem' },
]
const pageColumns = [{ cle: 'url', libelle: 'URL', principale: true }, { cle: 'index', libelle: 'Indexing' }, { cle: 'crawl', libelle: 'Last crawled' }, { cle: 'crux', libelle: 'CrUX p75' }, { cle: 'backlinks', libelle: 'Bing backlinks', numerique: true }]
</script>

<template>
    <Head :title="`Keywords · ${site.alias}`" />
    <div class="keywords-page min-w-0 space-y-6 text-[var(--texte)]" :aria-busy="loading">
        <BackLink :href="route('sites.show', site.id)" :label="site.alias" />
        <GlassCard :padding="5" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3"><h1 class="min-w-0 break-words text-2xl font-semibold">Keywords · {{ site.alias }}</h1><a href="#seo-brief" class="underline">SEO brief</a></div>
            <div v-if="!googleEnabled || budget.blocked || !budget.allowedTiers.includes('weekly')" role="status" class="space-y-2">
                <p v-if="!googleEnabled">Google checks disabled: no DataForSEO key configured</p>
                <p v-if="budget.blocked">Monthly budget reached: all checks are blocked</p>
                <p v-else-if="!budget.allowedTiers.includes('weekly')">Monthly budget reached: only daily checks run</p>
            </div>
            <p class="text-sm">Monthly spend {{ money(budget.spentUsd) }} · Budget {{ money(budget.monthlyUsd) }} · Projected {{ money(budget.projectedUsd) }} · Effective intervals: <span v-for="(days, tier) in budget.intervals" :key="tier">{{ rhythms[tier] ?? tier }} {{ days }} {{ days === 1 ? 'day' : 'days' }}; </span><span class="text-[var(--doux)]">budget shared across all sites.</span></p>
        </GlassCard>
        <GlassCard :padding="5">
            <section aria-labelledby="keywords-title" class="min-w-0 space-y-4">
                <h2 id="keywords-title" class="text-lg font-semibold">Tracked keywords ({{ keywords.total }})</h2>
                <form class="rk-rangee-champs" @submit.prevent="filter">
                    <ChampTexte v-model="filters.search" libelle="Search" class="min-w-0 flex-1" />
                    <ListeDeroulante v-model="filters.market" libelle="Market" :options="[{ valeur: '', libelle: 'All' }, ...markets.map(market => ({ valeur: market, libelle: market }))]" :desactive="loading" />
                    <ListeDeroulante v-model="filters.tier" libelle="Frequency" :options="[{ valeur: '', libelle: 'All' }, ...Object.entries(rhythms).map(([valeur, libelle]) => ({ valeur, libelle }))]" :desactive="loading" />
                    <CaseACocher v-model="filters.targets" libelle="Targets only" :desactive="loading" />
                    <Bouton type="submit" class="shrink-0" :charge="loading">Filter</Bouton>
                </form>
                <p v-if="loading" role="status">Loading keywords…</p>
                <p v-if="actionError" role="alert" class="text-[var(--danger)]">{{ actionError }}</p>
                <Tableau class="tableau-nu keyword-table" largeurMin="67rem" disposition="fixe" empilerMobile :colonnes="columns" :compact="true" :lignes="keywords.data" cle-ligne="id" libelle="Tracked keywords" :chargement="loading" :vide="emptyKeywords()">
                    <template #cellule-keyword="{ ligne }"><span :class="{ 'keyword-paused': ligne.tier === 'paused' }">{{ ligne.keyword }}</span></template>
                    <template #cellule-tier="{ ligne }"><Etiquette :ton="ligne.tier === 'paused' ? 'neutre' : 'info'" point>{{ rhythms[ligne.tier] ?? ligne.tier }}</Etiquette></template>
                    <template #cellule-last_position="{ ligne }">{{ ligne.last_position ?? (ligne.latest_snapshot ? `> ${ligne.latest_snapshot.depth}` : 'Outside top 20') }}</template>
                    <template #cellule-gsc_position="{ ligne }"><span v-if="ligne.gsc_position == null" class="cellule-vide">—</span><template v-else>{{ Number(ligne.gsc_position).toFixed(1) }}</template></template>
                    <template #cellule-page="{ ligne }"><div class="ranking-page"><a v-if="ligne.latest_snapshot?.our_url" :href="safeUrl(ligne.latest_snapshot.our_url)" :title="ligne.latest_snapshot.our_url" class="url-path underline">{{ keywordPagePath(ligne.latest_snapshot.our_url) }}</a><span v-else class="cellule-vide">—</span><p v-if="ligne.latest_snapshot?.target_matched === false">Different from target page</p></div></template>
                    <template #cellule-ai="{ ligne }"><span v-if="!ligne.latest_snapshot" class="cellule-vide">—</span><template v-else>{{ ligne.latest_snapshot.ai_overview_cites_us ? 'Cites us' : ligne.latest_snapshot.has_ai_overview ? 'Present' : 'Absent' }}</template></template>
                    <template #cellule-local="{ ligne }"><span v-if="ligne.latest_snapshot?.local_pack_position != null">#{{ ligne.latest_snapshot.local_pack_position }}</span><span v-else class="cellule-vide">—</span><Etiquette v-if="ligne.latest_snapshot?.knowledge_panel_ours" ton="succes" point class="mt-1">Knowledge panel</Etiquette></template>
                    <template #cellule-last_checked_at="{ ligne }"><span class="whitespace-nowrap" :class="{ 'cellule-vide': !ligne.last_checked_at }" :title="date(ligne.last_checked_at)">{{ ligne.last_checked_at ? formatDate(ligne.last_checked_at) : '—' }}</span></template>
                    <template #cellule-action="{ ligne }"><Bouton v-if="canUpdate" :charge="pending === ligne.id" :desactive="pending !== null || loading" :aria-label="`${ligne.tier === 'paused' ? 'Resume' : 'Pause'} : ${ligne.keyword}`" @click="toggle(ligne)">{{ ligne.tier === 'paused' ? 'Resume' : 'Pause' }}</Bouton></template>

                </Tableau>
                <nav aria-label="Keyword pagination" class="flex flex-wrap items-center gap-3"><Bouton :desactive="!keywords.prev_page_url || loading" @click="navigate(keywords.prev_page_url)">Previous</Bouton><span>Page {{ keywords.current_page }} of {{ keywords.last_page }}</span><Bouton :desactive="!keywords.next_page_url || loading" @click="navigate(keywords.next_page_url)">Next</Bouton></nav>
            </section>
        </GlassCard>
        <GlassCard :padding="5">
            <section aria-labelledby="tracked-pages-title" class="min-w-0 space-y-3">
                <h2 id="tracked-pages-title" class="text-lg font-semibold">Tracked pages (up to 100)</h2>
                <Tableau class="tableau-nu" disposition="fixe" empilerMobile :colonnes="pageColumns" :lignes="pages" cle-ligne="url" libelle="Tracked pages" vide="No tracked pages yet.">
                    <template #cellule-url="{ ligne }"><a :href="safeUrl(ligne.url)" :title="ligne.url" class="url-path underline">{{ keywordPagePath(ligne.url) }}</a></template>
                    <template #cellule-index="{ ligne }">{{ indexVerdictLabel(ligne.index?.verdict) }}</template>
                    <template #cellule-crawl="{ ligne }"><span v-if="!ligne.index?.last_crawl_at" class="cellule-vide">—</span><template v-else>{{ date(ligne.index.last_crawl_at) }}</template></template>
                    <template #cellule-crux="{ ligne }"><span v-if="!ligne.crux" class="cellule-vide">—</span><span v-else-if="!ligne.crux.has_data">Not enough data</span><span v-else>LCP {{ ligne.crux.lcp_ms ?? '—' }} ms · INP {{ ligne.crux.inp_ms ?? '—' }} ms · CLS {{ ligne.crux.cls ?? '—' }}</span></template>
                    <template #cellule-backlinks="{ ligne }"><span v-if="ligne.backlinks?.link_count == null" class="cellule-vide">—</span><template v-else>{{ ligne.backlinks.link_count }}</template></template>
                </Tableau>
            </section>
        </GlassCard>
        <GlassCard :padding="5">
            <section aria-labelledby="competitors-title" class="space-y-3">
                <h2 id="competitors-title" class="text-lg font-semibold">Recurring competitors</h2>
                <Tableau class="tableau-nu" disposition="fixe" empilerMobile :colonnes="[{ cle: 'domain', libelle: 'Domain', principale: true }, { cle: 'keywords', libelle: 'Keywords', numerique: true }, { cle: 'avg_position', libelle: 'Average rank', numerique: true }, { cle: 'best_position', libelle: 'Best rank', numerique: true }]" :lignes="competitors" cle-ligne="domain" libelle="Recurring competitors over 28 days" vide="No recurring competitors over 28 days." />
            </section>
        </GlassCard>
        <GlassCard :padding="5">
            <section aria-labelledby="ai-title" class="space-y-3">
                <h2 id="ai-title" class="text-lg font-semibold">AI Overview presence</h2>
                <p>{{ aiOverviews.share_citing === null ? 'No AI Overviews found over 28 days.' : `${(aiOverviews.share_citing * 100).toFixed(1)}% of AI Overviews found over 28 days cite us.` }} {{ aiOverviews.citing_us }} citations · {{ aiOverviews.with_ai_overview }} AI Overviews · {{ aiOverviews.snapshots }} checks.</p>
                <details v-if="aiOverviews.keywords.length"><summary class="cursor-pointer py-2">View affected keywords</summary><ul class="space-y-2"><li v-for="keyword in aiOverviews.keywords" :key="`${keyword.market}:${keyword.keyword}`">{{ keyword.keyword }} · {{ keyword.market }} · {{ keyword.cites_us === null ? 'Citation unknown' : keyword.cites_us ? 'Cites us' : 'Does not cite us' }}</li></ul></details>
            </section>
        </GlassCard>
        <GlassCard :padding="5" id="seo-brief" class="scroll-mt-6 min-w-0">
            <SiteSeoBrief :site-id="site.id" :brief="brief" :can-update="canUpdate" />
        </GlassCard>
    </div>
</template>

<style scoped>
@layer components {
    .keywords-page { overflow-x: clip; }
    .keywords-page :deep(th), .keywords-page :deep(td) { white-space: normal; overflow-wrap: anywhere; }
    @media (min-width: 640px) {
        .keywords-page :deep(.keyword-table th), .keywords-page :deep(.keyword-table td) { padding-inline: var(--espace-2); }
    }
    .url-path { display: block; min-width: 0; max-width: 100%; overflow: clip; text-overflow: ellipsis; white-space: nowrap; }
    .keywords-page :deep(tr:has(.keyword-paused)) { background: var(--survol); }
    .keyword-paused { font-weight: 400; }
    /* In the stacked table a cell is a flex row: one wrapper keeps the label under the URL, and under 640px the URL wraps instead of being cut. */
    .ranking-page { min-width: 0; flex: 1 1 0; }
    @media (max-width: 639px) {
        /* Stacked rows sit flat in their card: a rule between rows instead of a framed block, no indent, tight vertical rhythm.
           The theme gives a cell after a numeric column an extra 12px start padding in this mode: the zero padding here (more specific) keeps every label on one edge. */
        .keywords-page :deep(.rk-tableau--empile tbody) { gap: 0; padding: 0; }
        .keywords-page :deep(.rk-tableau--empile tbody tr) { border: 0; border-bottom: 1px solid var(--bord); border-radius: 0; padding-block: var(--espace-2); }
        .keywords-page :deep(.rk-tableau--empile tbody tr:last-child) { border-bottom: 0; }
        .keywords-page :deep(.rk-tableau.rk-tableau--empile tbody tr > td:not(.rk-tableau-vide)) { padding: 0; border-bottom: 0; }
        .keywords-page :deep(tr:has(.keyword-paused)) { background: transparent; }
        /* An empty value (a dash) adds a line and says nothing: its cell is left out. */
        .keywords-page :deep(.rk-tableau--empile td:has(.cellule-vide:only-child)) { display: none; }
        .ranking-page .url-path { overflow: visible; text-overflow: clip; white-space: normal; overflow-wrap: anywhere; }
    }
}
</style>
