<script setup lang="ts">
// The weekly view across every site: four counters, the top problems and the
// top actions (same buttons as on the site sheet), then one collapsible section
// per site (collapsed by default) listing all its open recommendations, so one
// can appear both in the top and under its site. The site link sits in the
// summary but is its own interactive element: it navigates, it does not fold.
// Writes reload only `summary` (and the flash).
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { EtatVide } from '../../theme/src/vue'
import GlassCard from '@/Components/GlassCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import OverviewTabs from '@/Components/Overview/OverviewTabs.vue'
import RecommendationActions from '@/Components/Recommendations/RecommendationActions.vue'
import RecommendationRow from '@/Components/Recommendations/RecommendationRow.vue'
import { lastRunLabel, type KanbanProvider, type WeekSummary } from '@/Types/recommendations'

const props = withDefaults(defineProps<{
    summary: WeekSummary
    kanbanEnabled?: boolean
    kanbanProvider?: KanbanProvider | null
    agentEnabled?: boolean
}>(), { kanbanEnabled: false, kanbanProvider: null, agentEnabled: false })

const RELOAD = ['summary']

// "Last analysis: <date> · run <id>" split so the run id can be set in mono.
const lastRun = computed(() => {
    if (!props.summary.last_run) return null
    const [date] = lastRunLabel(props.summary.last_run).split(' · run ')
    return { date, runId: props.summary.last_run.run_id }
})

const counters = computed(() => [
    { label: 'Open problems', value: props.summary.counts.open_problems },
    { label: 'Open actions', value: props.summary.counts.open_actions },
    { label: 'Open opportunities', value: props.summary.counts.open_opportunities },
    { label: 'Done in the last 7 days', value: props.summary.counts.done_last_7_days },
])

const columns = computed(() => [
    { key: 'problems', title: 'Top problems', empty: 'No open problem.', items: props.summary.problems },
    { key: 'actions', title: 'Top actions', empty: 'No open action.', items: props.summary.actions },
])

// Nothing at all: no run yet and nothing recorded.
const isEmpty = computed(() => !props.summary.last_run && !props.summary.sites.length)
</script>

<template>
    <Head title="Week" />
    <OverviewTabs current="week" class="mb-6" />
    <PageHeader title="Week" />

    <div v-if="isEmpty" class="carte">
        <EtatVide
            titre="No analysis yet"
            texte="The weekly analysis will fill this page with the problems, actions and opportunities it finds on your sites."
        />
    </div>

    <div v-else class="space-y-6">
        <p v-if="lastRun" class="break-words text-sm text-text-secondary">
            {{ lastRun.date }} · run <span class="font-mono">{{ lastRun.runId }}</span>
        </p>

        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
            <GlassCard v-for="c in counters" :key="c.label" :padding="4" class="min-w-0">
                <dt class="text-xs text-text-secondary">{{ c.label }}</dt>
                <dd class="mt-1 font-mono text-2xl font-semibold text-text-primary">{{ c.value }}</dd>
            </GlassCard>
        </dl>

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <GlassCard v-for="col in columns" :key="col.key" :padding="5" class="min-w-0">
                <h2 class="mb-2 text-sm font-semibold text-text-primary">{{ col.title }}</h2>
                <ul v-if="col.items.length">
                    <RecommendationRow v-for="r in col.items" :key="r.id" :recommendation="r" show-site>
                        <template #actions>
                            <RecommendationActions :recommendation="r" :kanban-enabled="kanbanEnabled" :kanban-provider="kanbanProvider" :agent-enabled="agentEnabled" :reload="RELOAD" />
                        </template>
                    </RecommendationRow>
                </ul>
                <p v-else class="text-sm text-text-secondary">{{ col.empty }}</p>
            </GlassCard>
        </div>

        <GlassCard :padding="5">
            <h2 class="mb-2 text-sm font-semibold text-text-primary">By site</h2>
            <ul v-if="summary.sites.length">
                <li v-for="s in summary.sites" :key="s.id" class="border-t border-border first:border-t-0">
                    <details class="group">
                        <summary
                            class="-mx-2 flex min-h-11 cursor-pointer list-none flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-md px-2 py-2 hover:bg-surface/40 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 [&::-webkit-details-marker]:hidden"
                        >
                            <span class="flex min-w-0 items-start gap-2">
                                <span aria-hidden="true" class="inline-block w-3.5 shrink-0 text-center text-xs leading-5 text-text-secondary transition-transform group-open:rotate-90">&#9654;&#xFE0E;</span>
                                <span class="min-w-0 break-words font-mono text-sm font-semibold leading-5 text-text-primary">{{ s.name }}</span>
                            </span>
                            <span class="flex flex-wrap items-center gap-x-4 gap-y-1 max-sm:w-full max-sm:justify-between">
                                <span class="text-xs text-text-secondary">
                                    {{ s.problems }} {{ s.problems === 1 ? 'problem' : 'problems' }} ·
                                    {{ s.actions }} {{ s.actions === 1 ? 'action' : 'actions' }} ·
                                    {{ s.opportunities }} {{ s.opportunities === 1 ? 'opportunity' : 'opportunities' }}
                                </span>
                                <Link
                                    :href="route('sites.show', s.id)"
                                    :aria-label="`Open ${s.name}`"
                                    class="inline-flex min-h-11 items-center rounded-sm px-2 text-xs text-text-primary underline hover:bg-surface/70 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                                >
                                    Open site
                                </Link>
                            </span>
                        </summary>
                        <ul class="pb-2 pl-[22px]">
                            <RecommendationRow v-for="r in s.recommendations" :key="r.id" :recommendation="r">
                                <template #actions>
                                    <RecommendationActions :recommendation="r" :kanban-enabled="kanbanEnabled" :kanban-provider="kanbanProvider" :agent-enabled="agentEnabled" :reload="RELOAD" />
                                </template>
                            </RecommendationRow>
                        </ul>
                    </details>
                </li>
            </ul>
            <p v-else class="text-sm text-text-secondary">No site has an open recommendation.</p>
        </GlassCard>
    </div>
</template>
