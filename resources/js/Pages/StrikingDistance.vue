<script setup lang="ts">
import { Icone } from '../../theme/src/vue'
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import TriageItem from '@/Components/Triage/TriageItem.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

interface PaginatedItems {
    data: TriageItemData[]
    links: Array<{ url: string | null; label: string; active: boolean }>
    last_page: number
    total: number
}

interface Counts {
    total: number
    sites?: number
}

const props = defineProps<{
    items?: PaginatedItems | null
    counts?: Counts | null
}>()

useRealtimeUpdates({
    onInsightChanged: ['items', 'counts'],
})

const total = computed(() => props.counts?.total ?? props.items?.total ?? 0)
</script>

<template>
    <Head title="Striking Distance" />

    <div class="space-y-6">
        <PageHeader
            title="Striking Distance"
            description="Keywords in positions 11–20 — your quickest SEO wins"
        >
            <template #actions>
                <span
                    v-if="total > 0"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-amber-500/10 border border-amber-500/20 text-amber-400 text-xs font-semibold"
                >
                    {{ total }} opportunit{{ total === 1 ? 'y' : 'ies' }}
                </span>
            </template>
        </PageHeader>

        <!-- ─── Items ──────────────────────────────────────────────────────── -->
        <div v-if="items?.data?.length">
            <GlassCard :padding="2" class="divide-y divide-[var(--color-border)]">
                <TriageItem
                    v-for="item in items.data"
                    :key="item.id"
                    :item="item"
                />
            </GlassCard>

            <!-- Pagination -->
            <div v-if="(items.last_page ?? 0) > 1" class="flex flex-wrap justify-center gap-2 pt-6">
                <template v-for="link in items.links" :key="link.label">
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

        <!-- ─── Empty state ───────────────────────────────────────────────── -->
        <div
            v-else
            class="flex flex-col items-center justify-center py-16 text-center carte space-y-5"
        >
            <div class="p-4 rounded-carte bg-amber-500/10">
                <Icone nom="cible" taille="xl" class="text-amber-400" />
            </div>
            <div>
                <h4 class="text-lg font-semibold text-white">No quick wins yet</h4>
                <p class="text-sm text-[var(--doux)] mt-1 max-w-sm mx-auto">
                    Striking-distance opportunities appear once Search Console data is collected
                    and the detector has run.
                </p>
                <p class="text-xs text-zinc-600 mt-2">Make sure your sites have a GSC property configured.</p>
            </div>
            <Link :href="route('sites.index')" class="text-xs text-accent hover:underline transition-colors">
                Configure sites &rarr;
            </Link>
        </div>
    </div>
</template>
