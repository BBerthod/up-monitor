<script setup lang="ts">
// "Analysis" section of a site sheet: what the weekly run found on this site.
// Open items are grouped by kind; done and dismissed ones sit in a collapsed
// block, where they can be reopened. Writes live in RecommendationActions;
// only `recommendations` (and the flash) is reloaded.
import { computed } from 'vue'
import GlassCard from '@/Components/GlassCard.vue'
import RecommendationActions from '@/Components/Recommendations/RecommendationActions.vue'
import RecommendationRow from '@/Components/Recommendations/RecommendationRow.vue'
import { groupByKind, KIND_PLURAL_LABELS, splitByStatus, type KanbanProvider, type Recommendation } from '@/Types/recommendations'

const props = withDefaults(defineProps<{
    recommendations: Recommendation[]
    kanbanEnabled?: boolean
    kanbanProvider?: KanbanProvider | null
    agentEnabled?: boolean
}>(), { kanbanEnabled: false, kanbanProvider: null, agentEnabled: false })

const RELOAD = ['recommendations']

const split = computed(() => splitByStatus(props.recommendations))
const groups = computed(() => groupByKind(split.value.open))
</script>

<template>
    <GlassCard :padding="4">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
            <div class="min-w-0">
                <h2 class="m-0 text-base font-medium text-[var(--texte)]">Analysis</h2>
                <p class="text-xs text-text-muted">What the weekly analysis found on this site. Mark an item done or dismiss it: the next run will not bring it back.</p>
            </div>
            <p v-if="recommendations.length" class="text-sm text-text-secondary">{{ split.open.length }} open</p>
        </div>

        <p v-if="!recommendations.length" class="text-sm text-text-secondary">No analysis yet. The weekly run fills this section.</p>

        <template v-else>
            <p v-if="!split.open.length" class="text-sm text-text-secondary">Nothing open: every item has been handled.</p>

            <section v-for="g in groups" :key="g.kind" class="mt-4 first:mt-0" :aria-label="KIND_PLURAL_LABELS[g.kind]">
                <h3 class="text-sm font-medium text-text-primary">{{ KIND_PLURAL_LABELS[g.kind] }} <span class="font-normal text-text-muted">({{ g.items.length }})</span></h3>
                <ul>
                    <RecommendationRow v-for="r in g.items" :key="r.id" :recommendation="r" hide-kind>
                        <template #actions>
                            <RecommendationActions :recommendation="r" :kanban-enabled="kanbanEnabled" :kanban-provider="kanbanProvider" :agent-enabled="agentEnabled" :reload="RELOAD" />
                        </template>
                    </RecommendationRow>
                </ul>
            </section>

            <details v-if="split.closed.length" class="mt-4 rounded-md border border-border">
                <summary class="cursor-pointer rounded-md px-3 py-2 text-sm font-medium text-text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">
                    {{ split.closed.length }} closed
                </summary>
                <ul class="px-3 pb-1">
                    <RecommendationRow v-for="r in split.closed" :key="r.id" :recommendation="r">
                        <template #actions>
                            <RecommendationActions :recommendation="r" :kanban-enabled="kanbanEnabled" :kanban-provider="kanbanProvider" :agent-enabled="agentEnabled" :reload="RELOAD" />
                        </template>
                    </RecommendationRow>
                </ul>
            </details>
        </template>
    </GlassCard>
</template>
