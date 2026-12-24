<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, EntreeMenu, EtatVide, Icone, MenuActions } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import SiteScopeBanner from '@/Components/SiteScopeBanner.vue'
import MetricGauge from '@/Components/MetricGauge.vue'
import Sparkline from '@/Components/Sparkline.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { SiteScope } from '@/Types/page'
import { mbToGb, timeAgoSeconds } from '@/lib/format'
import { RESOURCES, isSilent, serverNeedsAttention, serverState, worstServerFirst, type Resource, type ServerStatus } from '@/lib/servers'
import { TONE_TEXT } from '@/lib/state'

interface LatestMetric {
    cpu: number
    ram: number
    disk: number
    ram_used_mb: number
    ram_total_mb: number
    disk_used_gb: number
    disk_total_gb: number
    load_avg_1: number | null
    load_avg_5: number | null
    load_avg_15: number | null
    captured_at: string | null
}

interface SparkPoint {
    t: string
    cpu: number
    ram: number
    disk: number
}

interface Server extends ServerStatus {
    id: number
    name: string
    latest: LatestMetric | null
    sparkline: SparkPoint[]
    sites: string[]
}

const props = defineProps<{
    servers: Server[]
}>()

useRealtimeUpdates({ onServerMetricReceived: ['servers'] })

// ─── List ────────────────────────────────────────────────────────────────────

const groups = computed(() => {
    const sorted = worstServerFirst(props.servers)
    return [
        { key: 'attention', title: 'Needs attention', servers: sorted.filter((s) => serverNeedsAttention(s)) },
        { key: 'rest', title: 'Everything else', servers: sorted.filter((s) => !serverNeedsAttention(s)) },
    ].filter((g) => g.servers.length > 0)
})

const subtitle = computed(() => {
    const total = props.servers.length
    if (total === 0) return 'CPU, memory and disk of your machines'
    const count = `${total} ${total === 1 ? 'server' : 'servers'}`
    const problems = props.servers.filter((s) => serverNeedsAttention(s)).length
    return problems ? `${count}, ${problems} to look at` : `${count}, nothing to look at`
})

const detail = (m: LatestMetric, resource: Resource): string | undefined => {
    if (resource === 'ram') return `${mbToGb(m.ram_used_mb)} of ${mbToGb(m.ram_total_mb)} GB`
    if (resource === 'disk') return `${m.disk_used_gb} of ${m.disk_total_gb} GB`
    return m.load_avg_1 === null ? undefined : `Load ${m.load_avg_1.toFixed(2)}`
}

const SITES_SHOWN = 2
const sitesLine = (server: Server): string => {
    if (server.sites.length === 0) return 'No site linked'
    const hidden = server.sites.length - SITES_SHOWN
    return server.sites.slice(0, SITES_SHOWN).join(', ') + (hidden > 0 ? ` and\u00a0${hidden}\u00a0more` : '')
}

const formatPercent = (value: number): string => `${Math.round(value)}%`

// ─── Row menu: one for the page, anchored on the button that opened it ───────

const menuServer = ref<Server | null>(null)
const menuAnchor = ref<HTMLElement | null>(null)
const menuOpen = ref(false)

function openMenu(server: Server, event: MouseEvent) {
    menuServer.value = server
    menuAnchor.value = event.currentTarget as HTMLElement
    menuOpen.value = true
}

// ─── Delete ──────────────────────────────────────────────────────────────────

const deleteTarget = ref<Server | null>(null)
const showDeleteDialog = ref(false)

const confirmDelete = (server: Server) => {
    deleteTarget.value = server
    showDeleteDialog.value = true
}

const handleDelete = () => {
    if (!deleteTarget.value) return
    router.delete(route('servers.destroy', deleteTarget.value.id))
    deleteTarget.value = null
}

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
const isSiteScoped = computed(() => siteScope.value?.mode === 'site')
</script>

<template>
    <Head title="Servers" />

    <div class="space-y-6">
        <!-- Site scope banner — shown when filter is active -->
        <SiteScopeBanner />

        <PageHeader title="Servers" :description="subtitle">
            <template #actions>
                <Bouton v-if="servers.length > 0 || isSiteScoped" :href="route('servers.create')" variante="primaire">
                    <template #icone-avant>
                        <Icone nom="ajouter" taille="sm" />
                    </template>
                    Add Server
                </Bouton>
            </template>
        </PageHeader>

        <!-- Empty state: site-scoped vs global -->
        <template v-if="servers.length === 0">
            <div v-if="isSiteScoped" class="carte">
                <EtatVide
                    :titre="`No servers linked to ${siteScope?.site?.name}`"
                    texte="No servers are associated with this site."
                >
                    <template #action>
                        <Bouton :href="route('servers.index') + '?site=all'">
                            View all servers
                        </Bouton>
                    </template>
                </EtatVide>
            </div>
            <div v-else class="carte">
                <EtatVide
                    titre="No servers yet"
                    texte="Add a server, generate a token from its detail page, then install the metrics agent on the host."
                >
                    <template #icone><Icone nom="serveur" /></template>
                    <template #action>
                        <Bouton :href="route('servers.create')" variante="primaire">
                            <template #icone-avant>
                                <Icone nom="ajouter" taille="sm" />
                            </template>
                            Add Server
                        </Bouton>
                    </template>
                </EtatVide>
            </div>
        </template>

        <section v-for="group in groups" :key="group.key" :aria-label="group.title">
            <h2 class="surface-pleine mb-2 w-fit px-3 py-1 text-sm font-medium text-[var(--texte)]">
                {{ group.title }} <span class="ml-1 tabular-nums text-[var(--doux)]">{{ group.servers.length }}</span>
            </h2>
            <ul class="carte divide-y divide-[var(--bord)] overflow-hidden p-0">
                <li
                    v-for="server in group.servers"
                    :key="server.id"
                    data-testid="server-row"
                    class="relative flex gap-3 py-4 pl-4 pr-2 transition-colors hover:bg-[var(--surface-2)] sm:pr-3"
                >
                    <StateDot :tone="serverState(server).tone" :label="serverState(server).label" decorative class="mt-1.5" />

                    <div class="grid min-w-0 flex-1 gap-x-8 gap-y-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                        <div class="min-w-0 text-[13px] leading-snug text-[var(--doux)]">
                            <!-- The link covers the row (::after); the menu sits above it. -->
                            <Link
                                :href="route('servers.show', server.id)"
                                class="rounded-sm text-[15px] font-medium text-[var(--texte)] [overflow-wrap:anywhere] after:absolute after:inset-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--focus)]"
                            >{{ server.name }}</Link>
                            <p class="mt-1">
                                <span class="font-medium" :class="serverNeedsAttention(server) ? TONE_TEXT[serverState(server).tone] : 'text-[var(--doux)]'">{{ serverState(server).label }}</span>
                                <template v-if="server.latest && !isSilent(server)"> · <span class="inline-block">{{ timeAgoSeconds(server.latest.captured_at) }}</span></template>
                            </p>
                            <p class="mt-1 [overflow-wrap:anywhere]" :title="server.sites.join('\n') || undefined">{{ sitesLine(server) }}</p>
                        </div>

                        <!-- A silent server keeps its last figures, faded: they are no longer the present. -->
                        <div v-if="server.latest" class="grid grid-cols-3 gap-4 max-sm:[&_p]:hidden sm:gap-6" :class="isSilent(server) ? 'opacity-70' : ''">
                            <div v-for="r in RESOURCES" :key="r.key" class="min-w-0">
                                <MetricGauge
                                    :label="r.label"
                                    :percent="server.latest[r.key]"
                                    :warning="server.thresholds[`${r.key}_warning`]"
                                    :critical="server.thresholds[`${r.key}_critical`]"
                                    :detail="detail(server.latest, r.key)"
                                />
                                <!-- The drawing keeps 16px of its own on each side: pulled out to line up with the bar. -->
                                <Sparkline
                                    v-if="server.sparkline.length > 1"
                                    class="-mx-4 mt-1 max-sm:hidden"
                                    :points="server.sparkline.map((p) => p[r.key])"
                                    color="var(--doux)"
                                    :name="r.label"
                                    :format-value="formatPercent"
                                    :min-y="0"
                                    :max-y="100"
                                />
                            </div>
                        </div>
                        <p v-else class="text-[13px] text-[var(--doux)] lg:self-center">
                            {{ server.has_monitoring ? 'The agent is configured: figures appear with its first report.' : 'Generate a token on the server page, then install the agent on the machine.' }}
                        </p>
                    </div>

                    <Bouton
                        variante="discret"
                        taille="petit"
                        class="puce-tactile relative z-[1] shrink-0 self-start"
                        aria-haspopup="menu"
                        :aria-expanded="menuOpen && menuServer?.id === server.id"
                        :aria-label="`Actions for ${server.name}`"
                        @click="openMenu(server, $event)"
                    >
                        <template #icone-avant><Icone nom="plus" taille="sm" /></template>
                    </Bouton>
                </li>
            </ul>
        </section>
    </div>

    <MenuActions :ouvert="menuOpen" :ancre="menuAnchor" :libelle="`Actions for ${menuServer?.name ?? 'server'}`" libelle-retour="Back" @fermer="menuOpen = false">
        <template v-if="menuServer">
            <EntreeMenu libelle="Containers" @selection="router.visit(route('servers.containers', menuServer.id))" />
            <EntreeMenu libelle="Edit" @selection="router.visit(route('servers.edit', menuServer.id))" />
            <EntreeMenu libelle="Delete" danger @selection="confirmDelete(menuServer)" />
        </template>
    </MenuActions>

    <!-- Delete confirmation -->
    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Server"
        :message="`Are you sure you want to delete '${deleteTarget?.name}'? All metrics history will be deleted.`"
        confirm-label="Delete Server"
        variant="danger"
        @confirm="handleDelete"
        @cancel="deleteTarget = null"
    />
</template>
