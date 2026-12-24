<script setup lang="ts">
// One milestone of the site log: dates, category, title, collapsible detail,
// source. The actions (delete, confirm / dismiss) come from the parent's slot.
import { computed } from 'vue'
import { Etiquette } from '../../../theme/src/vue'
import { formatKpiDate } from '@/Types/kpiHistory'
import { impactSummary, MILESTONE_CATEGORY_LABELS, MILESTONE_METRIC_LABELS, type SiteMilestone } from '@/Types/milestones'

const props = defineProps<{ milestone: SiteMilestone }>()

const impact = computed(() => (props.milestone.impact ? impactSummary(props.milestone.impact) : null))

const dates = computed(() => {
    const start = formatKpiDate(props.milestone.occurred_on)
    return props.milestone.ended_on && props.milestone.ended_on !== props.milestone.occurred_on
        ? `${start} to ${formatKpiDate(props.milestone.ended_on)}`
        : start
})
</script>

<template>
    <li class="flex min-w-0 items-start gap-x-4 border-t border-border py-3 first:border-t-0 sm:gap-x-6">
        <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <time class="text-[13px] text-text-secondary" :datetime="milestone.occurred_on">{{ dates }}</time>
            <Etiquette ton="neutre">{{ MILESTONE_CATEGORY_LABELS[milestone.category] ?? milestone.category }}</Etiquette>
            <Etiquette v-if="milestone.is_global" ton="info">All sites</Etiquette>
        </div>

        <p class="mt-1 break-words text-sm font-medium text-text-primary">{{ milestone.title }}</p>

        <p v-if="impact" class="mt-0.5 break-words text-xs" :class="impact.tone === 'muted' ? 'text-text-muted' : 'text-text-secondary'">{{ impact.text }}</p>

        <details v-if="milestone.detail" class="mt-1">
            <summary class="w-fit cursor-pointer rounded-sm text-xs text-text-secondary hover:text-text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">Details</summary>
            <p class="mt-1 whitespace-pre-line break-words text-sm text-text-secondary">{{ milestone.detail }}</p>
        </details>

        <p v-if="milestone.source || milestone.expected_metric" class="mt-1 break-words text-xs text-text-muted">
            <span v-if="milestone.source">Source: <span class="font-mono">{{ milestone.source }}</span></span>
            <span v-if="milestone.source && milestone.expected_metric"> · </span>
            <span v-if="milestone.expected_metric">Expected effect on {{ MILESTONE_METRIC_LABELS[milestone.expected_metric] ?? milestone.expected_metric }}</span>
        </p>

        </div>
        <div v-if="$slots.actions" class="flex shrink-0 flex-wrap justify-end gap-2 max-sm:flex-col max-sm:items-end">
            <slot name="actions" />
        </div>
    </li>
</template>
