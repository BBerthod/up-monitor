<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import PageHeader from '@/Components/PageHeader.vue'
import ActionPlan from '@/Components/ActionPlan.vue'
import { useRealtimeUpdates } from '@/Composables/useRealtimeUpdates'
import type { ActionPlanData } from '@/lib/actionPlan'

const props = defineProps<{
    actions?: ActionPlanData | null
    counts?: { total?: number; critical?: number } | null
}>()

// Refresh when an insight changes (new action items may appear/disappear)
useRealtimeUpdates({
    onInsightChanged: ['actions', 'counts'],
})

// The controller sends an empty array when the user has no team.
const plan = computed<ActionPlanData>(() => ({
    actions: props.actions?.actions ?? [],
    total_actionable: props.actions?.total_actionable ?? 0,
    generated_at: props.actions?.generated_at ?? null,
}))

const criticalCount = computed(() => plan.value.actions.filter((a) => a.severity === 'critical').length)

const subtitle = computed(() => {
    const { actions, total_actionable: total } = plan.value
    if (actions.length === 0) return 'What to do first for your traffic and revenue'
    const scope = total > actions.length ? `Top ${actions.length} of ${total} actions` : `${total} ${total === 1 ? 'action' : 'actions'}`
    const critical = criticalCount.value ? `, ${criticalCount.value} critical` : ''
    return `${scope}${critical}, most gain for the least effort first`
})
</script>

<template>
    <Head title="Action Plan" />

    <div class="space-y-6">
        <PageHeader title="Action Plan" :description="subtitle" />

        <ActionPlan :action-plan="plan" />
    </div>
</template>
