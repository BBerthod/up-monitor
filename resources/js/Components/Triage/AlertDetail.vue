<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Etiquette } from '../../../theme/src/vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'
import { formatDateTimeYear, timeAgo } from '@/lib/format'
import { domainLabel } from '@/lib/insightDomains'
import { etiquetteTon, severityState } from '@/lib/state'

const props = withDefaults(defineProps<{
    item: TriageItemData
    showTitle?: boolean
}>(), {
    showTitle: false,
})

const severity = computed(() => severityState(props.item.severity))
const headline = computed(() => props.item.display_title ?? props.item.title)
</script>

<template>
    <div class="grid gap-4">
        <div v-if="showTitle" class="flex items-start gap-2">
            <Etiquette :ton="etiquetteTon(severity.tone)" class="shrink-0">{{ severity.label }}</Etiquette>
            <p class="m-0 min-w-0 break-words text-[15px] font-medium leading-[1.4] text-[var(--texte)]">
                {{ headline }}
            </p>
        </div>
        <div v-else class="flex flex-wrap items-center gap-2">
            <Etiquette :ton="etiquetteTon(severity.tone)">{{ severity.label }}</Etiquette>
        </div>

        <dl class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
            <dt class="text-[var(--doux)]">Since</dt>
            <dd class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0 text-[var(--texte)]">
                <span>{{ formatDateTimeYear(item.detected_at) }}</span>
                <span v-if="timeAgo(item.detected_at)" class="text-[var(--doux)]">({{ timeAgo(item.detected_at) }})</span>
            </dd>

            <template v-if="item.site">
                <dt class="text-[var(--doux)]">Site</dt>
                <dd class="m-0 flex flex-wrap items-center gap-x-3 gap-y-1 min-w-0 break-words">
                    <Link
                        :href="route('sites.show', item.site.id)"
                        class="font-medium text-[var(--texte)] hover:text-[var(--accent)] hover:underline"
                    >{{ item.site.name }}</Link>
                </dd>
            </template>
            <template v-else-if="item.server">
                <dt class="text-[var(--doux)]">Server</dt>
                <dd class="m-0 min-w-0 break-words text-[var(--texte)]">{{ item.server.name }}</dd>
            </template>

            <dt class="text-[var(--doux)]">Type</dt>
            <dd class="m-0 min-w-0 text-[var(--texte)]">{{ item.label ?? item.type }}</dd>

            <dt class="text-[var(--doux)]">Source</dt>
            <dd class="m-0 min-w-0 text-[var(--texte)]">{{ domainLabel(item.domain) }}</dd>

            <template v-if="item.impact_score != null">
                <dt class="text-[var(--doux)]">Impact</dt>
                <dd class="m-0 tabular-nums text-[var(--texte)]">{{ item.impact_score }}</dd>
            </template>
        </dl>
    </div>
</template>
