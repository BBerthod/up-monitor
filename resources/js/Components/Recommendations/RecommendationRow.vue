<script setup lang="ts">
// One recommendation: kind, impact, effort and facet pills, title, collapsible
// detail and evidence, when it was seen, and the actions of the parent's slot.
// `showSite` adds the site name (a link to its sheet) for the portfolio page.
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { Etiquette } from '../../../theme/src/vue'
import {
    EFFORT_LABELS,
    EFFORT_TONE,
    IMPACT_LABELS,
    impactTone,
    KIND_LABELS,
    kindTone,
    statusTone,
    seenSince,
    type Recommendation,
} from '@/Types/recommendations'

const props = withDefaults(defineProps<{
    recommendation: Recommendation
    showSite?: boolean
    /** Already under a heading that names the kind: the pill would repeat it on every row. */
    hideKind?: boolean
}>(), { showSite: false, hideKind: false })

// Local calendar day, YYYY-MM-DD.
const today = new Date().toLocaleDateString('en-CA')

const seen = computed(() => seenSince(props.recommendation, today))
const closed = computed(() => !['open', 'measuring'].includes(props.recommendation.status))
const hasMore = computed(() => !!(props.recommendation.detail || props.recommendation.evidence))
const statusLabel = computed(() => (props.recommendation.status === 'measuring' ? 'Measuring' : props.recommendation.status === 'done' ? 'Done' : 'Dismissed'))
</script>

<template>
    <li class="flex min-w-0 flex-col gap-x-6 border-t border-border py-3 first:border-t-0 lg:flex-row lg:items-start">
        <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <Etiquette v-if="!hideKind" :ton="kindTone(recommendation.kind)" point>{{ KIND_LABELS[recommendation.kind] ?? recommendation.kind }}</Etiquette>
            <Etiquette v-if="recommendation.impact" :ton="impactTone(recommendation.impact)">{{ IMPACT_LABELS[recommendation.impact] }}</Etiquette>
            <Etiquette v-if="recommendation.effort" :ton="EFFORT_TONE">{{ EFFORT_LABELS[recommendation.effort] }}</Etiquette>
            <Etiquette v-if="recommendation.facet" ton="attenue">{{ recommendation.facet }}</Etiquette>
            <Etiquette v-if="closed || recommendation.status === 'measuring'" :ton="statusTone(recommendation.status)" point>{{ statusLabel }}</Etiquette>
        </div>

        <p class="mt-1 break-words text-sm font-medium" :class="closed ? 'text-text-secondary' : 'text-text-primary'">{{ recommendation.title }}</p>

        <p v-if="showSite" class="mt-0.5 min-w-0 break-words text-xs text-text-secondary max-sm:-my-1.5">
            <Link :href="route('sites.show', recommendation.site_id)" class="inline-flex items-center rounded-sm font-mono text-accent underline decoration-[color-mix(in_srgb,var(--accent)_35%,transparent)] underline-offset-4 transition-colors hover:decoration-[var(--accent)] max-sm:min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)]">{{ recommendation.site_alias }}</Link>
        </p>

        <details v-if="hasMore" class="mt-1">
            <summary class="w-fit cursor-pointer rounded-sm text-xs max-sm:-my-1.5 max-sm:py-3.5 text-text-secondary hover:text-text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">Details</summary>
            <p v-if="recommendation.detail" class="mt-1 whitespace-pre-line break-words text-sm text-text-secondary">{{ recommendation.detail }}</p>
            <div v-if="recommendation.evidence" class="mt-2 min-w-0">
                <p class="text-xs font-medium text-text-secondary">Evidence</p>
                <p class="mt-0.5 whitespace-pre-line break-words rounded-md border border-border p-2 text-xs text-text-secondary">{{ recommendation.evidence }}</p>
            </div>
        </details>

        <p class="mt-1 text-xs text-text-muted">{{ seen }}</p>

        </div>
        <div v-if="$slots.actions" class="mt-2 flex shrink-0 flex-wrap items-center gap-2 lg:mt-0">
            <slot name="actions" />
        </div>
    </li>
</template>
