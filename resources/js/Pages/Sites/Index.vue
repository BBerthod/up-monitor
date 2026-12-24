<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, EntreeMenu, EtatVide, Etiquette, Icone, MenuActions } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import StateDot from '@/Components/StateDot.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import SitesWall from '@/Components/Sites/SitesWall.vue'
import {
    alertsLabel, matchesSite, monitorsLabel, needsAttention, siteState, siteTypeLabel, storedSitesView, storeSitesView, worstFirst,
    type SiteRow, type SitesView,
} from '@/lib/sites'
import { etiquetteTon, trackingState } from '@/lib/state'
import type { SiteScope } from '@/Types/page'

type Site = SiteRow

const props = defineProps<{
    sites: Site[]
}>()

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isFocused = (site: Site) => siteScope.value?.mode === 'site' && siteScope.value.site?.id === site.id
const unassignedFocused = computed(() => siteScope.value?.mode === 'unassigned')

// The Sites list is not filtered by the scope (SiteController::index), so any site can be picked from here.
// ResolveSiteScope reads ?site= on any route and keeps it in the session.
const applyScope = (value: string) => {
    router.visit(`/sites?site=${value}`, { preserveScroll: true })
}

// Local filter: every site is already in the props.
type TrackingFilter = 'tracked' | 'paused' | 'dropped' | 'all'

const trackingFilter = ref<TrackingFilter>('tracked')

const filterChoices: { key: TrackingFilter; label: string }[] = [
    { key: 'tracked', label: 'Tracked' },
    { key: 'paused', label: 'Paused' },
    { key: 'dropped', label: 'Dropped' },
    { key: 'all', label: 'All' },
]

const countFor = (key: TrackingFilter) =>
    key === 'all' ? props.sites.length : props.sites.filter(s => s.tracking_status === key).length

const filterOptions = computed(() => filterChoices.map(c => `${c.label} ${countFor(c.key)}`))

const filterModel = computed({
    get: () => filterOptions.value[filterChoices.findIndex(c => c.key === trackingFilter.value)],
    set: (option: string) => {
        const index = filterOptions.value.indexOf(option)
        if (index !== -1) trackingFilter.value = filterChoices[index].key
    },
})

const search = ref('')

// Two displays of the same sites, search and filter: the list to act, the wall to see everything at once.
const VIEWS: Record<string, SitesView> = { List: 'list', Wall: 'wall' }
const view = ref<SitesView>(storedSitesView())
const viewModel = computed({
    get: () => (view.value === 'wall' ? 'Wall' : 'List'),
    set: (option: string) => {
        view.value = VIEWS[option] ?? 'list'
        storeSitesView(view.value)
    },
})

const visibleSites = computed(() =>
    worstFirst(
        props.sites.filter(
            (s) =>
                (trackingFilter.value === 'all' || s.tracking_status === trackingFilter.value)
                && matchesSite(s, search.value),
        ),
    ),
)

// What is broken gets its own card above the rest, so the list answers "is something wrong?" before any reading.
const groups = computed(() => {
    const attention = visibleSites.value.filter(needsAttention)
    const rest = visibleSites.value.filter((s) => !needsAttention(s))
    return [
        { key: 'attention', title: 'Needs attention', sites: attention },
        { key: 'rest', title: attention.length ? 'Everything else' : 'All sites', sites: rest },
    ].filter((group) => group.sites.length > 0)
})

const downTotal = computed(() => props.sites.filter((s) => s.monitors_down > 0).length)
const subtitle = computed(() => {
    const count = props.sites.length
    if (count === 0) return 'The websites you follow for uptime and SEO'
    const total = `${count} ${count === 1 ? 'site' : 'sites'}`
    return downTotal.value > 0 ? `${total}, ${downTotal.value} with a monitor down` : `${total}, none with a monitor down`
})

const alertsOpen = (site: Site) => site.alerts_critical + site.alerts_warning

const sources = (site: Site) => [
    { short: 'GSC', name: 'Google Search Console', on: site.has_gsc },
    { short: 'Bing', name: 'Bing Webmaster Tools', on: site.has_bing },
    { short: 'GA4', name: 'Google Analytics 4', on: site.has_ga4 },
]
const sourcesLabel = (site: Site) => sources(site).filter((s) => s.on).map((s) => s.short).join(', ') || 'No data source'
const sourcesTitle = (site: Site) => sources(site).map((s) => `${s.name}: ${s.on ? 'connected' : 'not connected'}`).join('\n')

// One menu for the page, anchored on the button that opened it.
const menuSite = ref<Site | null>(null)
const menuAnchor = ref<HTMLElement | null>(null)
const menuOpen = ref(false)

const openMenu = (site: Site, event: MouseEvent) => {
    menuSite.value = site
    menuAnchor.value = event.currentTarget as HTMLElement
    menuOpen.value = true
}

const deleteTarget = ref<Site | null>(null)
const showDeleteDialog = ref(false)

const confirmDelete = (site: Site) => {
    deleteTarget.value = site
    showDeleteDialog.value = true
}

const handleDelete = () => {
    if (!deleteTarget.value) return
    router.delete(route('sites.destroy', deleteTarget.value.id))
    deleteTarget.value = null
}
</script>

<template>
    <Head title="Sites" />

    <div class="space-y-6">
        <PageHeader title="Sites" :description="subtitle">
            <template #actions>
                <Bouton v-if="sites.length > 0" :href="route('sites.create')" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="ajouter" taille="sm" />
                    </template>
                    Add Site
                </Bouton>
            </template>
        </PageHeader>

        <SiteScopeBanner />

        <div v-if="sites.length === 0" class="carte">
            <EtatVide titre="No sites yet" texte="Add your first site to start tracking its uptime and SEO.">
                <template #icone><Icone nom="globe" /></template>
                <template #action>
                    <Bouton :href="route('sites.create')" variante="primaire">
                        <template #icone-avant>
                            <Icone nom="ajouter" taille="sm" />
                        </template>
                        Add Site
                    </Bouton>
                </template>
            </EtatVide>
        </div>

        <template v-else>
            <div class="flex flex-wrap items-center gap-3">
                <div class="relative w-full sm:w-auto sm:min-w-48 sm:max-w-72 sm:flex-1">
                    <Icone nom="recherche" taille="sm" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--doux)]" />
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Search sites"
                        class="form-input form-input-icone text-sm"
                        aria-label="Search sites by name, domain or organization"
                    />
                </div>
                <div class="max-w-full overflow-x-auto">
                    <SegmentedControl v-model="filterModel" :options="filterOptions" />
                </div>
                <SegmentedControl v-model="viewModel" :options="Object.keys(VIEWS)" aria-label="Display" class="sm:ml-auto" />
                <Bouton
                    variante="discret"
                    taille="petit"
                    class="surface-pleine max-sm:min-w-11"
                    @click="applyScope(unassignedFocused ? 'all' : 'unassigned')"
                >
                    {{ unassignedFocused ? 'Clear focus' : 'Unassigned items' }}
                </Bouton>
            </div>

            <div v-if="visibleSites.length === 0" class="carte">
                <EtatVide v-if="search" titre="No site found" :texte="`Nothing matches “${search}” in this view.`">
                    <template #icone><Icone nom="recherche" /></template>
                    <template #action><Bouton @click="search = ''">Clear search</Bouton></template>
                </EtatVide>
                <EtatVide v-else titre="No sites in this view" texte="Pick another tab to see the other sites." />
            </div>

            <section v-for="group in groups" :key="group.key" :aria-label="group.title">
                <h2 class="surface-pleine mb-2 w-fit px-3 py-1 text-sm font-medium text-[var(--texte)]">
                    {{ group.title }} <span class="ml-1 tabular-nums text-[var(--doux)]">{{ group.sites.length }}</span>
                </h2>
                <SitesWall v-if="view === 'wall'" :sites="group.sites" :large="group.key === 'attention'" :focused-id="siteScope?.mode === 'site' ? siteScope.site?.id : null" />
                <ul v-else class="carte divide-y divide-[var(--bord)] overflow-hidden p-0">
                    <li
                        v-for="site in group.sites"
                        :key="site.id"
                        data-testid="site-row"
                        class="relative flex items-center gap-3 py-3 pl-4 pr-2 transition-colors hover:bg-[var(--surface-2)] sm:pr-3"
                    >
                        <StateDot :tone="siteState(site).tone" :label="siteState(site).label" class="max-md:mt-1.5 max-md:self-start" />

                        <div class="flex min-w-0 flex-1 flex-col gap-x-6 gap-y-1 md:flex-row md:items-center">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <!-- The link covers the row (::after); the menu and the alerts link sit above it. -->
                                    <Link
                                        :href="route('sites.show', site.id)"
                                        class="min-w-0 rounded-sm font-medium text-[var(--texte)] [overflow-wrap:anywhere] after:absolute after:inset-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--focus)]"
                                    >{{ site.alias }}</Link>
                                    <Etiquette v-if="isFocused(site)" ton="info">Focused</Etiquette>
                                    <Etiquette
                                        v-if="site.tracking_status !== 'tracked'"
                                        :ton="etiquetteTon(trackingState(site.tracking_status).tone)"
                                        :title="site.tracking_reason ?? undefined"
                                    >{{ trackingState(site.tracking_status).label }}</Etiquette>
                                    <Etiquette v-if="!site.is_active" ton="attenue">Inactive</Etiquette>
                                </div>
                                <p class="mt-0.5 text-[13px] leading-snug text-[var(--doux)] [overflow-wrap:anywhere]">
                                    {{ site.primary_domain }}
                                </p>
                            </div>

                            <p class="hidden w-44 shrink-0 text-[13px] leading-snug text-[var(--doux)] lg:block">
                                {{ siteTypeLabel(site.type) }}
                                <span v-if="site.organization" class="block truncate" :title="site.organization">{{ site.organization }}</span>
                            </p>

                            <p class="hidden w-32 shrink-0 text-[13px] text-[var(--doux)] xl:block" :title="sourcesTitle(site)">{{ sourcesLabel(site) }}</p>

                            <div class="flex shrink-0 flex-wrap items-center gap-x-3 text-[13px] md:w-40 md:flex-col md:items-end md:gap-y-0.5">
                                <span :class="site.monitors_down > 0 ? 'font-medium text-[var(--danger)]' : 'text-[var(--doux)]'">{{ monitorsLabel(site) }}</span>
                                <Link
                                    v-if="alertsOpen(site) > 0"
                                    :href="`/inbox?site=${site.id}`"
                                    class="relative z-[1] rounded-sm underline decoration-[var(--bord-champ)] underline-offset-4 hover:decoration-current"
                                    :class="site.alerts_critical > 0 ? 'text-[var(--danger)]' : 'text-[var(--alerte)]'"
                                >{{ alertsLabel(site) }}</Link>
                            </div>
                        </div>

                        <Bouton
                            variante="discret"
                            taille="petit"
                            class="puce-tactile relative z-[1] shrink-0"
                            aria-haspopup="menu"
                            :aria-expanded="menuOpen && menuSite?.id === site.id"
                            :aria-label="`Actions for ${site.alias}`"
                            @click="openMenu(site, $event)"
                        >
                            <template #icone-avant><Icone nom="plus" taille="sm" /></template>
                        </Bouton>
                    </li>
                </ul>
            </section>
        </template>
    </div>

    <MenuActions :ouvert="menuOpen" :ancre="menuAnchor" :libelle="`Actions for ${menuSite?.alias ?? 'site'}`" libelle-retour="Back" @fermer="menuOpen = false">
        <template v-if="menuSite">
            <EntreeMenu
                :libelle="isFocused(menuSite) ? 'Clear focus' : 'Focus'"
                :description="isFocused(menuSite) ? 'Show every site again' : 'Show only this site across Up'"
                @selection="applyScope(isFocused(menuSite) ? 'all' : String(menuSite.id))"
            />
            <EntreeMenu libelle="Edit" @selection="router.visit(route('sites.edit', menuSite.id))" />
            <EntreeMenu libelle="Delete" danger @selection="confirmDelete(menuSite)" />
        </template>
    </MenuActions>

    <!-- Delete confirmation -->
    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Site"
        :message="`Are you sure you want to delete '${deleteTarget?.alias}'? This action cannot be undone.`"
        confirm-label="Delete Site"
        variant="danger"
        @confirm="handleDelete"
        @cancel="deleteTarget = null"
    />
</template>
