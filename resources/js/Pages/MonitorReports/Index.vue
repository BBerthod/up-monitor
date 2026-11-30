<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import GlassCard from '@/Components/GlassCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import ReportStatusBadge from '@/Components/ReportStatusBadge.vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import RunCounts from '@/Components/MonitorReports/RunCounts.vue'
import RunsTrendChart from '@/Components/MonitorReports/RunsTrendChart.vue'
import SitesRunGrid from '@/Components/MonitorReports/SitesRunGrid.vue'
import { isHttpsUrl } from '@/Types/kpiHistory'
import {
    formatRunDate,
    REPORT_DAYS,
    changesSummary,
    runStatus,
    scopeLabel,
    verdictNote,
    type ReportChanges,
    type ReportDays,
    type ReportGrid,
    type ReportListItem,
    type ReportSummary,
    type TrendPoint,
} from '@/Types/monitorReports'

const props = defineProps<{
    days: ReportDays
    latest: ReportSummary | null
    changes: ReportChanges | null
    trend: TrendPoint[]
    grid: ReportGrid
    reports: ReportListItem[]
}>()

const linkClass = 'text-xs text-primary-400 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2'

// ─── Period selector ─────────────────────────────────────────────────────────

const periodOptions = REPORT_DAYS.map((d) => `${d}d`)
const periodSelected = ref(`${props.days}d`)
const periodLoading = ref(false)
watch(() => props.days, (d) => { periodSelected.value = `${d}d` })

// The latest run does not depend on the period: only the period-bound props reload.
function setPeriod(option: string) {
    const days = parseInt(option, 10)
    if (days === props.days) return
    periodSelected.value = option
    router.get(route('monitor-reports.index'), { days }, {
        only: ['days', 'trend', 'grid', 'reports'],
        preserveState: true,
        preserveScroll: true,
        onStart: () => { periodLoading.value = true },
        onFinish: () => { periodLoading.value = false },
    })
}

// ─── Derived ─────────────────────────────────────────────────────────────────

const isEmpty = computed(() => props.latest === null && props.reports.length === 0)

const latestView = computed(() => {
    const report = props.latest
    if (!report) return null
    return {
        id: report.id,
        date: formatRunDate(report.run_at),
        runAt: report.run_at,
        status: runStatus(report.counts),
        note: verdictNote(report.verdict, runStatus(report.counts)),
        counts: report.counts,
        artifactUrl: isHttpsUrl(report.artifact_url) ? report.artifact_url : null,
        href: route('monitor-reports.show', report.id),
    }
})

const changesLine = computed(() => (props.changes ? changesSummary(props.changes) : null))

const runRows = computed(() =>
    props.reports.map((report) => ({
        id: report.id,
        href: route('monitor-reports.show', report.id),
        date: formatRunDate(report.run_at),
        runAt: report.run_at,
        scope: scopeLabel(report, report.site_count),
        status: runStatus(report.counts),
        note: verdictNote(report.verdict, runStatus(report.counts)),
        crit: report.counts.crit,
        high: report.counts.high,
        artifactUrl: isHttpsUrl(report.artifact_url) ? report.artifact_url : null,
    })),
)

const hasGrid = computed(() => props.grid.runs.length > 0 && props.grid.sites.length > 0)

// "the last full run" for a single run, "the last N full runs" otherwise.
const gridRunsLabel = computed(() => (props.grid.runs.length === 1 ? 'last full run' : `last ${props.grid.runs.length} full runs`))
</script>

<template>
    <Head title="Monitor reports" />

    <div class="space-y-6">
        <PageHeader title="Monitor reports" description="History of the /monitor runs: problems found, site by site." />

        <GlassCard v-if="isEmpty" :padding="5">
            <p class="py-10 text-center text-sm text-text-muted">
                No report yet. Reports show up here after each run of /monitor.
            </p>
        </GlassCard>

        <template v-else>
            <!-- ─── Latest run ──────────────────────────────────────────────── -->
            <GlassCard :padding="5">
                <h2 class="text-sm font-semibold text-text-primary">Latest run</h2>

                <p v-if="!latestView" class="mt-3 text-sm text-text-muted">No full run yet. Partial runs are listed below.</p>

                <div v-else class="mt-3 space-y-4">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <time :datetime="latestView.runAt" class="font-mono text-sm tabular-nums text-text-secondary">{{ latestView.date }}</time>
                        <ReportStatusBadge :status="latestView.status" />
                        <span v-if="latestView.note" class="text-xs text-text-secondary">{{ latestView.note }}</span>
                    </div>

                    <RunCounts :counts="latestView.counts" />

                    <p v-if="changesLine" class="text-xs text-text-secondary">
                        <Link :href="latestView.href" :class="linkClass">{{ changesLine }}</Link>
                    </p>

                    <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <Link :href="latestView.href" :class="linkClass">
                            Run details<span class="sr-only"> of {{ latestView.date }}</span> &rarr;
                        </Link>
                        <a
                            v-if="latestView.artifactUrl"
                            :href="latestView.artifactUrl"
                            target="_blank"
                            rel="noopener"
                            :class="linkClass"
                        >
                            Open report<span class="sr-only"> of {{ latestView.date }} (opens in a new tab)</span> &rarr;
                        </a>
                    </div>
                </div>
            </GlassCard>

            <!-- ─── Problems over time ──────────────────────────────────────── -->
            <GlassCard :padding="5">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-text-primary">Problems over time</h2>
                        <p class="text-xs text-text-muted">Critical, high and warning problems found by each full run.</p>
                    </div>
                    <SegmentedControl :options="periodOptions" :model-value="periodSelected" @update:model-value="setPeriod" />
                </div>

                <div class="transition-opacity" :class="periodLoading ? 'opacity-60' : ''" :aria-busy="periodLoading">
                    <RunsTrendChart :trend="trend" :days="days" />
                </div>
            </GlassCard>

            <!-- ─── Sites over time ─────────────────────────────────────────── -->
            <GlassCard :padding="5">
                <div class="mb-4">
                    <h2 class="text-sm font-semibold text-text-primary">Sites over time</h2>
                    <p class="text-xs text-text-muted">Status of each site in the {{ gridRunsLabel }} of the period. Worst sites first.</p>
                </div>

                <div class="transition-opacity" :class="periodLoading ? 'opacity-60' : ''">
                    <SitesRunGrid v-if="hasGrid" :grid="grid" />
                    <p v-else class="py-6 text-center text-sm text-text-muted">No full run in this period.</p>
                </div>
            </GlassCard>

            <!-- ─── All runs ────────────────────────────────────────────────── -->
            <GlassCard :padding="5">
                <div class="mb-4">
                    <h2 class="text-sm font-semibold text-text-primary">All runs</h2>
                    <p class="text-xs text-text-muted">Full and partial runs of the period, newest first.</p>
                </div>

                <p v-if="runRows.length === 0" class="py-6 text-center text-sm text-text-muted">No run in this period.</p>

                <ul v-else class="divide-y divide-border" :class="periodLoading ? 'opacity-60' : ''">
                    <li
                        v-for="run in runRows"
                        :key="run.id"
                        class="flex flex-col gap-1.5 py-3 first:pt-0 last:pb-0 sm:grid sm:grid-cols-[11rem_9rem_6rem_auto_minmax(0,1fr)] sm:items-center sm:gap-x-4"
                    >
                        <!-- Two lines on a phone (date and links, then state, scope and counts); one grid row from 640px. -->
                        <div class="flex items-baseline justify-between gap-x-3 sm:contents">
                            <Link
                                :href="run.href"
                                class="shrink-0 font-mono text-xs tabular-nums text-primary-400 underline decoration-primary-400/40 underline-offset-2 hover:decoration-primary-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 sm:order-1"
                            >
                                <time :datetime="run.runAt">{{ run.date }}</time>
                            </Link>

                            <span class="flex items-baseline gap-x-3 sm:order-5 sm:justify-self-end">
                                <Link :href="run.href" :class="linkClass">
                                    Details<span class="sr-only"> of {{ run.date }}</span> &rarr;
                                </Link>
                                <a
                                    v-if="run.artifactUrl"
                                    :href="run.artifactUrl"
                                    target="_blank"
                                    rel="noopener"
                                    :class="linkClass"
                                >
                                    Open report<span class="sr-only"> of {{ run.date }} (opens in a new tab)</span> &rarr;
                                </a>
                            </span>
                        </div>

                        <div class="flex items-center gap-x-3 sm:contents">
                            <span class="sm:order-3" :title="run.note ?? undefined">
                                <ReportStatusBadge :status="run.status" />
                            </span>

                            <span class="truncate text-xs text-text-secondary sm:order-2">{{ run.scope }}</span>

                            <span class="flex shrink-0 items-center gap-3 font-mono text-xs tabular-nums text-text-secondary sm:order-4">
                                <span :style="run.crit > 0 ? { color: 'var(--danger)' } : undefined">crit {{ run.crit }}</span>
                                <span :style="run.high > 0 ? { color: 'var(--alerte)' } : undefined">high {{ run.high }}</span>
                            </span>
                        </div>
                    </li>
                </ul>
            </GlassCard>
        </template>
    </div>
</template>
