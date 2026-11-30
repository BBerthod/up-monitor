<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { type ColonneTableau, Etiquette, Pagination, Tableau, type TriTableau } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { formatLocalDateTime } from '@/lib/format'
import { cacheState, httpCodeState, etiquetteTon } from '@/lib/state'
import { paginationLabels } from '@/lib/radiank-labels'

const props = defineProps<{
    warmSite: { id: number; name: string; domain: string }
    warmRun: {
        id: number
        urls_total: number
        urls_hit: number
        urls_miss: number
        urls_error: number
        urls_bypass: number
        hit_ratio: number | null
        avg_response_ms: number
        status: string
        error_message: string | null
        duration_seconds: number | null
        started_at: string
        completed_at: string | null
    }
    urlResults: Array<{
        id: number
        url: string
        status_code: number
        cache_status: string
        response_time_ms: number
        error_message: string | null
    }>
}>()

const colonnes: ColonneTableau[] = [
    { cle: 'url', libelle: 'URL', triable: true, tronquee: true, largeur: '28rem' },
    { cle: 'status_code', libelle: 'Status', triable: true, largeur: '100px' },
    { cle: 'cache_status', libelle: 'Cache', triable: true, largeur: '100px' },
    { cle: 'response_time_ms', libelle: 'Time', triable: true, largeur: '100px' },
    { cle: 'error_message', libelle: 'Error', tronquee: true, largeur: '200px' },
]

// The table only reports the sort asked for; ordering and paging stay here.
const PAGE_SIZE = 50
const tri = ref<TriTableau | null>(null)
const page = ref(1)

const sortedResults = computed(() => {
    const order = tri.value
    if (!order) return props.urlResults
    const direction = order.sens === 'asc' ? 1 : -1
    const key = order.cle as keyof (typeof props.urlResults)[number]
    return [...props.urlResults].sort((a, b) => {
        const x = a[key]
        const y = b[key]
        if (typeof x === 'number' && typeof y === 'number') return (x - y) * direction
        return String(x ?? '').localeCompare(String(y ?? '')) * direction
    })
})

const pageCount = computed(() => Math.ceil(sortedResults.value.length / PAGE_SIZE))
const visibleResults = computed(() => {
    const current = Math.min(page.value, Math.max(pageCount.value, 1))
    return sortedResults.value.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE)
})

const sortBy = (value: TriTableau | null) => {
    tri.value = value
    page.value = 1
}
</script>

<template>
    <Head :title="`Run #${warmRun.id} — ${warmSite.name}`" />

    <div class="max-w-6xl mx-auto space-y-6">
        <BackLink :href="route('warming.show', warmSite.id)" :label="`Back to ${warmSite.name}`" />
        <PageHeader
            :title="`Run #${warmRun.id}`"
            :description="`${warmSite.domain} — ${formatLocalDateTime(warmRun.started_at)}`"
        />

        <!-- Summary stats -->
        <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
            <div class="glass p-4 text-center">
                <div class="text-2xl font-bold text-white">{{ warmRun.urls_total }}</div>
                <div class="text-xs text-[var(--doux)]">Total URLs</div>
            </div>
            <div class="glass p-4 text-center">
                <div class="text-2xl font-bold text-[var(--succes)]">{{ warmRun.urls_hit }}</div>
                <div class="text-xs text-[var(--doux)]">Cache Hit</div>
            </div>
            <div class="glass p-4 text-center">
                <div class="text-2xl font-bold text-amber-400">{{ warmRun.urls_miss }}</div>
                <div class="text-xs text-[var(--doux)]">Cache Miss</div>
            </div>
            <div class="glass p-4 text-center">
                <div class="text-2xl font-bold text-[var(--danger)]">{{ warmRun.urls_error }}</div>
                <div class="text-xs text-[var(--doux)]">Errors</div>
            </div>
            <div class="glass p-4 text-center">
                <div class="text-2xl font-bold text-white">{{ warmRun.avg_response_ms }}ms</div>
                <div class="text-xs text-[var(--doux)]">Avg Response</div>
            </div>
        </div>

        <div v-if="warmRun.urls_bypass > 0" class="glass p-4 border-amber-500/20 border">
            <div class="text-sm text-amber-400">{{ warmRun.urls_bypass }} URL(s) en bypass (non cachables par le CDN)</div>
        </div>

        <!-- Error message if any -->
        <div v-if="warmRun.error_message" class="glass p-4 border-red-500/20 border">
            <div class="text-sm text-[var(--danger)]">{{ warmRun.error_message }}</div>
        </div>

        <!-- URL results table -->
        <div class="glass overflow-hidden">
            <Tableau
                class="tableau-nu"
                :colonnes="colonnes"
                :lignes="visibleResults"
                cle-ligne="id"
                libelle="URL results"
                empiler-mobile
                :tri="tri"
                vide="No URL results"
                @update:tri="sortBy"
            >
                <template #cellule-url="{ ligne: result }">
                    <a
                        :href="result.url"
                        target="_blank"
                        class="text-accent hover:underline text-sm"
                    >
                        {{ result.url.replace(/^https?:\/\//, '') }}
                    </a>
                </template>
                <template #cellule-status_code="{ ligne: result }">
                    <Etiquette :ton="etiquetteTon(httpCodeState(result.status_code).tone)" point>{{ httpCodeState(result.status_code).label }}</Etiquette>
                </template>
                <template #cellule-cache_status="{ ligne: result }">
                    <Etiquette :ton="etiquetteTon(cacheState(result.cache_status).tone)" point class="whitespace-nowrap">{{ cacheState(result.cache_status).label }}</Etiquette>
                </template>
                <template #cellule-response_time_ms="{ ligne: result }">
                    <span class="text-sm text-zinc-400">{{ result.response_time_ms }}ms</span>
                </template>
                <template #cellule-error_message="{ ligne: result }">
                    <span v-if="result.error_message" class="text-sm text-[var(--danger)]">{{ result.error_message }}</span>
                    <span v-else class="text-zinc-600">—</span>
                </template>
                <template v-if="pageCount > 1" #pied>
                    <Pagination v-model:page="page" :nombre-pages="pageCount" libelle="URL results pages" v-bind="paginationLabels" />
                </template>
            </Tableau>
        </div>
    </div>
</template>
