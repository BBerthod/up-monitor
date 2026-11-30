<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, Etiquette, Icone } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import StateDot from '@/Components/StateDot.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import { activeState, trackingState, etiquetteTon } from '@/lib/state'
import type { SiteScope } from '@/Types/page'

interface Site {
    id: number
    alias: string
    organization: string | null
    primary_domain: string
    type: string
    has_gsc: boolean
    has_bing: boolean
    has_ga4: boolean
    is_active: boolean
    tracking_status: 'tracked' | 'paused' | 'dropped'
    tracking_reason: string | null
    tracking_changed_at: string | null
    monitors_count: number
}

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

const visibleSites = computed(() =>
    trackingFilter.value === 'all' ? props.sites : props.sites.filter(s => s.tracking_status === trackingFilter.value),
)

const rowState = (site: Site) =>
    site.tracking_status === 'tracked' ? activeState(site.is_active) : trackingState(site.tracking_status)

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

const typeLabel: Record<string, string> = {
    laravel: 'Laravel',
    wordpress: 'WordPress',
    static: 'Static',
    compose: 'Compose',
}

const typeColors: Record<string, string> = {
    laravel: 'bg-red-500/15 text-[var(--danger)] border-red-500/20',
    wordpress: 'bg-blue-500/15 text-blue-400 border-blue-500/20',
    static: 'bg-zinc-500/15 text-zinc-400 border-zinc-500/20',
    compose: 'bg-purple-500/15 text-purple-400 border-purple-500/20',
}
</script>

<template>
    <Head title="Sites" />

    <div class="space-y-8">
        <PageHeader
            title="Sites"
            description="Manage the websites you monitor for SEO &amp; uptime."
        >
            <template #actions>
                <Bouton :href="route('sites.create')" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="ajouter" taille="sm" />
                    </template>
                    Add Site
                </Bouton>
            </template>
        </PageHeader>

        <SiteScopeBanner />

        <!-- Empty state -->
        <EmptyState
            v-if="sites.length === 0"
            icon="globe"
            title="No sites yet"
            description="Add your first site to start tracking its SEO."
        >
            <template #action>
                <Bouton :href="route('sites.create')" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="ajouter" taille="sm" />
                    </template>
                    Add Site
                </Bouton>
            </template>
        </EmptyState>

        <!-- Sites list -->
        <div v-else class="flex flex-col gap-2">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div class="overflow-x-auto">
                    <SegmentedControl v-model="filterModel" :options="filterOptions" />
                </div>
                <Bouton
                    variante="discret"
                    taille="petit"
                    class="surface-pleine max-sm:min-w-11"
                    @click="applyScope(unassignedFocused ? 'all' : 'unassigned')"
                >
                    {{ unassignedFocused ? 'Clear focus' : 'Unassigned items' }}
                </Bouton>
            </div>

            <p v-if="visibleSites.length === 0" class="py-8 text-center text-sm text-[var(--doux)]">
                No sites in this view.
            </p>

            <div
                v-for="site in visibleSites"
                :key="site.id"
                class="carte glass-hover group flex items-center justify-between gap-4 p-4"
            >
                <!-- Left: identity (links to sites.show) -->
                <Link
                    :href="route('sites.show', site.id)"
                    class="flex items-center gap-4 min-w-0 flex-1"
                >
                    <!-- Active indicator -->
                    <div class="shrink-0">
                        <StateDot :tone="rowState(site).tone" :label="rowState(site).label" />
                    </div>

                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-white font-semibold tracking-tight">{{ site.alias }}</span>
                            <span
                                :class="['px-2 py-0.5 rounded text-xs font-bold uppercase border', typeColors[site.type] ?? typeColors.static]"
                            >
                                {{ typeLabel[site.type] ?? site.type }}
                            </span>
                            <Etiquette v-if="isFocused(site)" ton="info" point>Focused</Etiquette>
                            <Etiquette
                                v-if="site.tracking_status !== 'tracked'"
                                :ton="etiquetteTon(trackingState(site.tracking_status).tone)"
                                :title="site.tracking_reason ?? undefined"
                            >{{ trackingState(site.tracking_status).label }}</Etiquette>
                            <Etiquette v-if="!site.is_active" ton="attenue">Inactive</Etiquette>
                        </div>
                        <div class="flex items-center gap-2 mt-0.5">
                            <span class="text-xs text-[var(--doux)] font-mono truncate">{{ site.primary_domain }}</span>
                            <span v-if="site.organization" class="text-xs text-zinc-600 hidden sm:inline">{{ site.organization }}</span>
                        </div>
                    </div>
                </Link>

                <!-- Middle: integrations & monitors -->
                <div class="hidden md:flex items-center gap-4 shrink-0">
                    <!-- SEO integrations -->
                    <div class="flex items-center gap-2">
                        <span
                            :class="['text-xs font-medium px-1.5 py-0.5 rounded border', site.has_gsc ? 'text-[var(--succes)] bg-emerald-500/10 border-emerald-500/20' : 'text-doux bg-white/5 border-white/5']"
                            title="Google Search Console"
                        >GSC</span>
                        <span
                            :class="['text-xs font-medium px-1.5 py-0.5 rounded border', site.has_bing ? 'text-[var(--succes)] bg-emerald-500/10 border-emerald-500/20' : 'text-doux bg-white/5 border-white/5']"
                            title="Bing Webmaster"
                        >Bing</span>
                        <span
                            :class="['text-xs font-medium px-1.5 py-0.5 rounded border', site.has_ga4 ? 'text-[var(--succes)] bg-emerald-500/10 border-emerald-500/20' : 'text-doux bg-white/5 border-white/5']"
                            title="Google Analytics 4"
                        >GA4</span>
                    </div>

                    <!-- Monitors count -->
                    <div class="text-right w-20">
                        <span class="block text-sm font-medium text-zinc-300">{{ site.monitors_count }}</span>
                        <span class="text-xs text-zinc-600 uppercase tracking-wider">Monitors</span>
                    </div>
                </div>

                <!-- Actions -->
                <div class="flex items-center gap-1 shrink-0">
                    <Bouton
                        variante="discret"
                        class="max-sm:min-w-11"
                        :aria-label="isFocused(site) ? `Clear focus on ${site.alias}` : `Show only ${site.alias} across Up`"
                        @click="applyScope(isFocused(site) ? 'all' : String(site.id))"
                    >
                        {{ isFocused(site) ? 'Clear focus' : 'Focus' }}
                    </Bouton>
                    <Bouton
                        :href="route('sites.edit', site.id)"
                        variante="discret"
                        class="max-sm:min-w-11"
                        :aria-label="`Edit ${site.alias}`"
                    >
                        <template #icone-avant>
                            <Icone nom="modifier" taille="sm" />
                        </template>
                    </Bouton>
                    <Bouton
                        variante="discret"
                        class="max-sm:min-w-11"
                        :aria-label="`Delete ${site.alias}`"
                        @click="confirmDelete(site)"
                    >
                        <template #icone-avant>
                            <Icone nom="supprimer" taille="sm" />
                        </template>
                    </Bouton>
                </div>
            </div>
        </div>
    </div>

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
