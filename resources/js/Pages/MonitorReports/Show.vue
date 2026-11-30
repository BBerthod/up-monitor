<script setup lang="ts">
import { Variation } from '../../../theme/src/vue'
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import BackLink from '@/Components/BackLink.vue'
import GlassCard from '@/Components/GlassCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import ReportStatusBadge from '@/Components/ReportStatusBadge.vue'
import RunChanges from '@/Components/MonitorReports/RunChanges.vue'
import RunCounts from '@/Components/MonitorReports/RunCounts.vue'
import { isHttpsUrl, runSearchClicks, searchClicksDetail } from '@/Types/kpiHistory'
import { formatNumber } from '@/lib/format'
import {
    formatRunDate,
    groupTodo,
    runStatus,
    scopeLabel,
    sortSitesWorstFirst,
    verdictNote,
    type ReportChanges,
    type ReportDetail,
    type RunRef,
} from '@/Types/monitorReports'

const props = defineProps<{
    report: ReportDetail
    previous: RunRef | null
    next: RunRef | null
    changes: ReportChanges | null
}>()

const linkClass = 'text-xs text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2'
const navClass = 'inline-flex items-center gap-1.5 rounded-md border border-border px-3 py-1.5 text-sm text-text-secondary hover:bg-white/5 hover:text-text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2'
const navOffClass = 'inline-flex items-center gap-1.5 rounded-md border border-dashed border-border px-3 py-1.5 text-sm text-text-muted'

const date = computed(() => formatRunDate(props.report.run_at))
const scope = computed(() => scopeLabel(props.report, props.report.sites.length))
const artifactUrl = computed(() => (isHttpsUrl(props.report.artifact_url) ? props.report.artifact_url : null))

const previousView = computed(() => props.previous && {
    href: route('monitor-reports.show', props.previous.id),
    title: formatRunDate(props.previous.run_at),
})
const nextView = computed(() => props.next && {
    href: route('monitor-reports.show', props.next.id),
    title: formatRunDate(props.next.run_at),
})

const status = computed(() => runStatus(props.report.counts))

const note = computed(() => verdictNote(props.report.verdict, status.value))

const todoGroups = computed(() => groupTodo(props.report.todo))

const siteRows = computed(() =>
    sortSitesWorstFirst(props.report.sites).map((site) => ({
        alias: site.alias,
        href: site.site_id === null ? null : route('sites.show', site.site_id),
        status: site.status,
        counts: site.counts,
        // Nothing for older runs (no `search_clicks_28d`).
        clicks: runSearchClicks(site.metrics),
    })),
)
</script>

<template>
    <Head :title="`Monitor report, ${date}`" />

    <div class="space-y-6">
        <PageHeader title="Monitor report" description="Result of one /monitor run." />

        <!-- ─── Navigation ──────────────────────────────────────────────────── -->
        <nav class="flex flex-wrap items-center justify-between gap-3" aria-label="Runs">
            <BackLink :href="route('monitor-reports.index')" label="All runs" />

            <div class="flex items-center gap-2">
                <Link v-if="previousView" :href="previousView.href" :title="previousView.title" :class="navClass">
                    <span aria-hidden="true">&larr;</span> Previous run<span class="sr-only"> ({{ previousView.title }})</span>
                </Link>
                <span v-else :class="navOffClass" aria-disabled="true">Previous run</span>

                <Link v-if="nextView" :href="nextView.href" :title="nextView.title" :class="navClass">
                    Next run<span class="sr-only"> ({{ nextView.title }})</span> <span aria-hidden="true">&rarr;</span>
                </Link>
                <span v-else :class="navOffClass" aria-disabled="true">Next run</span>
            </div>
        </nav>

        <!-- ─── Header ──────────────────────────────────────────────────────── -->
        <GlassCard :padding="5">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <time :datetime="report.run_at" class="font-mono text-sm tabular-nums text-text-primary">{{ date }}</time>
                <span class="text-xs text-text-secondary">{{ scope }}</span>
                <ReportStatusBadge :status="status" />
                <span v-if="note" class="text-xs text-text-secondary">{{ note }}</span>
            </div>

            <div class="mt-4">
                <RunCounts :counts="report.counts" />
            </div>

            <div v-if="artifactUrl" class="mt-4">
                <a :href="artifactUrl" target="_blank" rel="noopener" :class="linkClass">
                    Open report<span class="sr-only"> of {{ date }} (opens in a new tab)</span> &rarr;
                </a>
            </div>
        </GlassCard>

        <!-- ─── Changes since the previous run ──────────────────────────────── -->
        <GlassCard v-if="changes" :padding="5">
            <h2 class="mb-3 text-sm font-semibold text-text-primary">Changes</h2>
            <RunChanges :changes="changes" />
        </GlassCard>

        <!-- ─── To do ───────────────────────────────────────────────────────── -->
        <GlassCard :padding="5">
            <h2 class="text-sm font-semibold text-text-primary">To do</h2>
            <p class="text-xs text-text-muted">Selected actions from the report. The counts above cover every finding, so they are not the sum of these groups.</p>

            <p v-if="todoGroups.length === 0" class="py-6 text-center text-sm text-text-muted">Nothing to do in this run.</p>

            <div v-else class="mt-3 space-y-5">
                <section v-for="group in todoGroups" :key="group.key" :aria-label="`${group.label}, ${group.items.length} action${group.items.length === 1 ? '' : 's'}`">
                    <h3 class="flex items-center gap-2 text-xs font-semibold text-text-secondary">
                        <span class="h-2 w-2 shrink-0 rounded-full" :style="{ backgroundColor: group.color }" aria-hidden="true" />
                        {{ group.label }}
                        <span class="font-normal text-text-muted">{{ group.items.length }} {{ group.items.length === 1 ? 'action' : 'actions' }}</span>
                    </h3>

                    <ul class="mt-1 divide-y divide-border">
                        <li v-for="(item, index) in group.items" :key="index" class="py-3 last:pb-0">
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <span class="min-w-0 truncate font-mono text-xs font-medium text-text-primary">{{ item.site ?? '—' }}</span>
                                <span
                                    v-if="item.status === 'new'"
                                    class="shrink-0 rounded border border-primary-400 px-1.5 text-xs font-medium text-primary-400"
                                >New</span>
                                <code v-if="item.code" class="ml-auto shrink-0 font-mono text-xs text-text-muted">{{ item.code }}</code>
                            </div>
                            <p class="mt-1 text-sm text-text-secondary">{{ item.title ?? 'Untitled action' }}</p>
                        </li>
                    </ul>
                </section>
            </div>
        </GlassCard>

        <!-- ─── Sites ───────────────────────────────────────────────────────── -->
        <GlassCard :padding="5">
            <h2 class="text-sm font-semibold text-text-primary">Sites</h2>

            <p v-if="siteRows.length === 0" class="py-6 text-center text-sm text-text-muted">No site in this run.</p>

            <ul v-else class="mt-3 divide-y divide-border">
                <li v-for="site in siteRows" :key="site.alias" class="flex flex-wrap items-center gap-x-4 gap-y-1.5 py-3 first:pt-0 last:pb-0">
                    <Link
                        v-if="site.href"
                        :href="site.href"
                        :title="site.alias"
                        class="min-w-0 flex-1 truncate font-mono text-sm text-text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 sm:flex-none sm:basis-44 lg:basis-80"
                    >{{ site.alias }}</Link>
                    <span v-else :title="site.alias" class="min-w-0 flex-1 truncate font-mono text-sm text-text-secondary sm:flex-none sm:basis-44 lg:basis-80">{{ site.alias }}</span>

                    <span class="w-28 shrink-0">
                        <ReportStatusBadge :status="site.status" />
                    </span>

                    <span class="flex basis-full items-center gap-3 font-mono text-xs tabular-nums text-text-secondary sm:basis-auto">
                        <span :style="site.counts.crit > 0 ? { color: 'var(--danger)' } : undefined">crit {{ site.counts.crit }}</span>
                        <span :style="site.counts.high > 0 ? { color: 'var(--alerte)' } : undefined">high {{ site.counts.high }}</span>
                        <span>warn {{ site.counts.warn }}</span>
                        <span>info {{ site.counts.info }}</span>
                    </span>

                    <span v-if="site.clicks" class="flex basis-full flex-wrap items-baseline gap-x-4 font-mono text-xs tabular-nums text-text-secondary sm:basis-auto">
                        <span><span class="sr-only">Search clicks over 28 days: </span>clicks {{ formatNumber(site.clicks.total) }}</span>
                        <Variation v-if="site.clicks.change !== null" :valeur="site.clicks.change" format="pourcent" locale="en-US" reference="vs the previous 28 days" />
                        <span v-if="searchClicksDetail(site.clicks.google, site.clicks.bing)" class="text-text-muted">{{ searchClicksDetail(site.clicks.google, site.clicks.bing) }}</span>
                    </span>
                </li>
            </ul>
        </GlassCard>
    </div>
</template>
