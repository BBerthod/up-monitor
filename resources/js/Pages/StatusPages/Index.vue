<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, Etiquette, Icone, Pagination } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import { activeState, etiquetteTon } from '@/lib/state'
import { paginationLabels } from '@/lib/radiank-labels'
import EmptyState from '@/Components/EmptyState.vue'
import GlobalScopeNote from '@/Components/GlobalScopeNote.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CopyButton from '@/Components/CopyButton.vue'
import SkeletonStatusPageList from '@/Components/SkeletonStatusPageList.vue'
import { usePageLoading } from '@/Composables/usePageLoading'

interface StatusPage {
    id: number
    name: string
    slug: string
    is_active: boolean
    monitors_count: number
}

const props = defineProps<{
    statusPages: StatusPage[]
}>()

const { isLoading } = usePageLoading()

const PAGE_SIZE = 10
const listPage = ref(1)
const pageCount = computed(() => Math.ceil(props.statusPages.length / PAGE_SIZE))
const visibleStatusPages = computed(() => {
    const current = Math.min(listPage.value, Math.max(pageCount.value, 1))
    return props.statusPages.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE)
})

const showDeleteDialog = ref(false)
const pageToDelete = ref<StatusPage | null>(null)

const deleteStatusPage = (sp: StatusPage) => {
    pageToDelete.value = sp
    showDeleteDialog.value = true
}

const confirmDelete = () => {
    if (pageToDelete.value) {
        router.delete(route('status-pages.destroy', pageToDelete.value.id))
    }
}

const statusPageUrl = (slug: string) => `/status/${slug}`
</script>

<template>
    <Head title="Status Pages" />

    <SkeletonStatusPageList v-if="isLoading" />

    <div v-else class="space-y-6">
        <!-- Global scope note: status pages are not filtered by site scope -->
        <GlobalScopeNote />

        <PageHeader title="Status Pages" description="Create public pages to share uptime status with your users.">
            <template #actions>
                <Bouton :href="route('status-pages.create')" variante="primaire">
                    <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                    Create Status Page
                </Bouton>
            </template>
        </PageHeader>

        <div class="glass overflow-clip rounded-carte">
            <template v-if="statusPages.length > 0">
                <div v-for="sp in visibleStatusPages" :key="sp.id" class="p-4 border-b border-white/5 last:border-b-0 hover:bg-white/5 transition-colors">
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div>
                            <div class="flex items-center gap-3">
                                <p class="text-white font-medium text-lg">{{ sp.name }}</p>
                                <Etiquette :ton="etiquetteTon(activeState(sp.is_active).tone)" point>{{ activeState(sp.is_active).label }}</Etiquette>
                            </div>
                            <div class="flex items-center gap-3 mt-1.5">
                                <div class="flex items-center gap-1.5">
                                    <code class="text-xs text-accent bg-white/5 px-2 py-0.5 rounded font-mono">{{ statusPageUrl(sp.slug) }}</code>
                                    <CopyButton :text="statusPageUrl(sp.slug)" />
                                </div>
                                <span class="text-xs text-text-muted">{{ sp.monitors_count }} monitor{{ sp.monitors_count !== 1 ? 's' : '' }}</span>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <a :href="route('status.show', sp.slug)" target="_blank" class="rk-bouton rk-bouton-discret rk-bouton-petit max-sm:min-h-11">
                                <Icone nom="lien-externe" taille="sm" />
                                View
                            </a>
                            <Bouton :href="route('status-pages.edit', sp.id)" variante="discret" taille="petit">
                                <template #icone-avant><Icone nom="modifier" taille="sm" /></template>
                                Edit
                            </Bouton>
                            <Bouton variante="danger" taille="petit" @click="deleteStatusPage(sp)">
                                <template #icone-avant><Icone nom="supprimer" taille="sm" /></template>
                                Delete
                            </Bouton>
                        </div>
                    </div>
                </div>
            </template>
            <template v-else>
                <EmptyState
                    title="No status pages yet"
                    description="Create a public status page to share uptime with your users."
                    icon="globe"
                    icon-color="emerald"
                    flat
                >
                    <template #action>
                        <Bouton :href="route('status-pages.create')" variante="primaire">
                            <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                            Create Your First Status Page
                        </Bouton>
                    </template>
                </EmptyState>
            </template>
            <!-- Same padding as the theme's table footer (`.rk-tableau-pied`). -->
            <div v-if="pageCount > 1" class="px-[var(--espace-4)] py-[var(--espace-3)]">
                <Pagination v-model:page="listPage" :nombre-pages="pageCount" libelle="Status pages" v-bind="paginationLabels" />
            </div>
        </div>
    </div>

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete Status Page"
        :message="`Are you sure you want to delete '${pageToDelete?.name}'? This action cannot be undone.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="confirmDelete"
    />
</template>
