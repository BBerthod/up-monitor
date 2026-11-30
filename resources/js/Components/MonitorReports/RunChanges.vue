<script setup lang="ts">
// What changed since the previous run of the same scope: new findings, resolved
// findings and the number of unchanged ones. Section titles carry the meaning,
// colour only marks the severity.
import { Link } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import {
    CHANGES_PREVIEW,
    formatRunDate,
    severityMarker,
    visibleEntries,
    type ChangeEntry,
    type ReportChanges,
} from '@/Types/monitorReports'

const props = defineProps<{
    changes: ReportChanges
}>()

const linkClass = 'text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2'
const buttonClass = 'rounded py-2 text-xs text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2'

const expanded = ref({ new: false, resolved: false })

const previousHref = computed(() => route('monitor-reports.show', props.changes.previous.id))
const previousDate = computed(() => formatRunDate(props.changes.previous.run_at))
const isQuiet = computed(() => props.changes.new.length === 0 && props.changes.resolved.length === 0)
const unchangedLabel = computed(() => `${props.changes.unchanged_count} unchanged`)

function view(key: 'new' | 'resolved', title: string, empty: string, entries: ChangeEntry[]) {
    return {
        key,
        title,
        empty,
        total: entries.length,
        isExpanded: expanded.value[key],
        canExpand: entries.length > CHANGES_PREVIEW,
        toggleLabel: expanded.value[key] ? 'Show fewer' : `Show all (${entries.length})`,
        // Resolved findings are no longer a problem: their text is toned down.
        muted: key === 'resolved',
        entries: visibleEntries(entries, expanded.value[key]).map((entry) => ({
            ...entry,
            marker: severityMarker(entry.severity),
        })),
    }
}

const sections = computed(() => [
    view('new', 'New', 'Nothing new', props.changes.new),
    view('resolved', 'Resolved', 'Nothing resolved', props.changes.resolved),
])
</script>

<template>
    <div class="space-y-4">
        <p v-if="isQuiet" class="text-sm text-text-secondary">
            No change since the run of
            <Link :href="previousHref" :class="linkClass"><time :datetime="changes.previous.run_at">{{ previousDate }}</time></Link>.
            <span class="whitespace-nowrap text-xs text-text-muted">{{ unchangedLabel }}</span>
        </p>

        <template v-else>
            <p class="text-sm text-text-secondary">
                Since the run of
                <Link :href="previousHref" :class="linkClass"><time :datetime="changes.previous.run_at">{{ previousDate }}</time></Link>
            </p>

            <section v-for="section in sections" :key="section.key" :aria-labelledby="`run-changes-${section.key}`">
                <h3 :id="`run-changes-${section.key}`" class="text-xs font-semibold text-text-secondary">
                    {{ section.title }} ({{ section.total }})
                </h3>

                <p v-if="section.total === 0" class="mt-1 text-sm text-text-muted">{{ section.empty }}</p>

                <template v-else>
                    <ul class="mt-1 divide-y divide-border">
                        <li v-for="(entry, index) in section.entries" :key="index" class="py-3 last:pb-0">
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <span class="flex shrink-0 items-center gap-1.5 text-xs font-medium" :class="section.muted ? 'text-text-muted' : 'text-text-secondary'">
                                    <span class="h-2 w-2 shrink-0 rounded-full" :style="{ backgroundColor: entry.marker.color }" aria-hidden="true" />
                                    {{ entry.marker.label }}
                                </span>
                                <span class="min-w-0 break-all font-mono text-xs font-medium" :class="section.muted ? 'text-text-muted' : 'text-text-primary'">{{ entry.site ?? '—' }}</span>
                                <code v-if="entry.code" class="ml-auto break-all font-mono text-xs text-text-muted">{{ entry.code }}</code>
                            </div>
                            <p class="mt-1 break-words text-sm" :class="section.muted ? 'text-text-muted' : 'text-text-secondary'">{{ entry.title }}</p>
                        </li>
                    </ul>

                    <button
                        v-if="section.canExpand"
                        type="button"
                        :class="buttonClass"
                        :aria-expanded="section.isExpanded"
                        @click="expanded[section.key] = !section.isExpanded"
                    >{{ section.toggleLabel }}</button>
                </template>
            </section>

            <p class="text-xs text-text-muted">{{ unchangedLabel }}</p>
        </template>
    </div>
</template>
