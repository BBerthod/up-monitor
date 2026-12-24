<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import PageHeader from '@/Components/PageHeader.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import { Alerte, Bouton, EtatVide, Etiquette, Icone } from '../../../theme/src/vue'
import { computed } from 'vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import { hitRatioState, etiquetteTon } from '@/lib/state'
import type { SiteScope } from '@/Types/page'

interface LastRun {
    urls_total: number
    urls_hit: number
    urls_miss: number
    urls_error: number
    urls_bypass: number
    cdn_not_caching: boolean
    hit_ratio: number
    avg_response_ms: number
    status: string
}

interface WarmSite {
    id: number
    name: string
    domain: string
    mode: string
    mode_label: string
    frequency_minutes: number
    is_active: boolean
    last_warmed_at: string | null
    last_run: LastRun | null
}

const props = defineProps<{
    warmSites: WarmSite[]
}>()

useRealtimeUpdates({
    onWarmRunProgress: ['warmSites'],
})

const frequencyLabel = (mins: number): string => {
    if (mins < 60) return `Every ${mins} min`
    if (mins === 60) return 'Every hour'
    if (mins < 1440) return `Every ${mins / 60} hours`
    return 'Every 24 hours'
}

const warmNow = (id: number) => {
    router.post(route('warming.warm-now', id))
}

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isSiteScoped = computed(() => siteScope.value?.mode === 'site')
</script>

<template>
    <Head title="Cache Warming" />

    <div class="space-y-8">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <!-- Header -->
        <PageHeader
            title="Cache Warming"
            description="Automatically warm your site caches to ensure fast load times for real visitors."
        >
            <template #actions>
                <Bouton :href="route('warming.create')" variante="primaire">
                    <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                    New Warm Site
                </Bouton>
            </template>
        </PageHeader>

        <!-- Empty state: site-scoped vs global -->
        <div v-if="warmSites.length === 0" class="carte">
            <EtatVide
                v-if="isSiteScoped"
                :titre="`No warm sites for ${siteScope?.site?.name}`"
                texte="No cache warming jobs are associated with this site."
            >
                <template #icone><Icone nom="flamme" taille="lg" /></template>
                <template #action>
                    <Bouton :href="route('warming.index') + '?site=all'">
                        View all warm sites
                    </Bouton>
                </template>
            </EtatVide>
            <EtatVide
                v-else
                titre="No warm sites yet"
                texte="Get started by adding your first site to keep its cache warm."
            >
                <template #icone><Icone nom="flamme" taille="lg" /></template>
                <template #action>
                    <Bouton :href="route('warming.create')" variante="primaire">
                        <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                        Add Warm Site
                    </Bouton>
                </template>
            </EtatVide>
        </div>

        <!-- Sites grid -->
        <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <div
                v-for="site in warmSites"
                :key="site.id"
                class="glass p-5 flex flex-col gap-4"
            >
                <!-- Top row: name + mode badge -->
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <Link
                            :href="route('warming.show', site.id)"
                            class="text-[var(--texte)] font-medium hover:text-accent transition-colors truncate block"
                        >
                            {{ site.name }}
                        </Link>
                        <p class="text-xs text-[var(--doux)] font-mono truncate mt-0.5">{{ site.domain }}</p>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <Etiquette :ton="site.mode === 'sitemap' ? 'info' : 'neutre'">{{ site.mode_label }}</Etiquette>
                        <Etiquette v-if="!site.is_active" ton="attenue">Paused</Etiquette>
                    </div>
                </div>

                <!-- Frequency -->
                <div class="flex items-center gap-2 text-sm text-[var(--doux)]">
                    <Icone nom="horloge" taille="xs" class="shrink-0 text-[var(--faible)]" />
                    {{ frequencyLabel(site.frequency_minutes) }}
                </div>

                <Alerte v-if="site.last_run?.cdn_not_caching" ton="alerte">
                    The CDN is not caching these pages: warming has no effect.
                </Alerte>

                <!-- Last run stats -->
                <div class="flex items-center justify-between">
                    <div v-if="site.last_run" class="flex items-center gap-3">
                        <Etiquette
                            :ton="etiquetteTon(hitRatioState(site.last_run.hit_ratio).tone)"
                            point
                        >{{ hitRatioState(site.last_run.hit_ratio).label }}</Etiquette>
                        <span class="text-xs text-[var(--doux)]">
                            {{ site.last_run.avg_response_ms }}ms avg
                        </span>
                    </div>
                    <div v-else class="text-xs text-[var(--doux)]">Never run</div>

                    <!-- Warm Now button -->
                    <Bouton
                        taille="petit"
                        @click.prevent="warmNow(site.id)"
                        :aria-label="`Warm ${site.name} now`"
                    >
                        <template #icone-avant>
                            <Icone nom="flamme" taille="sm" />
                        </template>
                        Warm Now
                    </Bouton>
                </div>
            </div>
        </div>
    </div>
</template>
