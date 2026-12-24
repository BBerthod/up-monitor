<script setup lang="ts">
// The answer to "is everything fine?", first block of the Overview. One sentence in large type and a
// tint when something is wrong; under it, every monitor that is down with its age and a link, the most
// recent first, so the first place to look is one click away. All clear stays plain and calm.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Bouton, Icone, type NomIcone } from '../../../theme/src/vue'
import { formatDuration } from '@/lib/format'
import { summaryState, type Tone } from '@/lib/state'
import type { SiteHealth, StatusSummary } from '@/Components/Overview/overviewTypes'

const props = defineProps<{
    summary: StatusSummary
    /** Every monitor row of the portfolio; the ones that are down are listed here. */
    sites: SiteHealth[]
    /** "12s ago", computed by the page clock. It ticks, so the ages below follow. */
    updatedAgo?: string | null
}>()

const MAX_DOWN = 5

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

const tone = computed<Tone>(() => (props.summary.monitors_total === 0 ? 'neutral' : summaryState(props.summary.level).tone))

const upLine = computed(() => {
    const { monitors_total: total, monitors_up: up, monitors_pending: pending } = props.summary
    if (total === 0) return ''
    const base = up === total ? (total === 1 ? 'The only monitor is up' : `All ${total} monitors up`) : `${up} of ${plural(total, 'monitor')} up`
    return pending > 0 ? `${base}, ${pending} awaiting a first check` : base
})
const criticalLine = computed(() =>
    props.summary.critical > 0 ? `${plural(props.summary.critical, 'critical alert')} open` : '',
)
const warningLine = computed(() => (props.summary.warnings > 0 ? `${plural(props.summary.warnings, 'warning')} to review` : ''))

// The headline names the worst thing going on; the line under it says the rest.
const headline = computed(() => {
    const { monitors_total: total, monitors_down: down, critical } = props.summary
    if (total === 0) return 'No active monitors yet'
    if (down > 0) return `${plural(down, 'monitor')} down`
    if (critical > 0) return criticalLine.value
    return upLine.value
})
const details = computed(() => {
    const { monitors_total: total, monitors_down: down, critical, warnings } = props.summary
    if (total === 0) return ['Up starts watching as soon as you add one']
    if (down > 0) return [upLine.value, criticalLine.value || warningLine.value].filter(Boolean)
    if (critical > 0) return [upLine.value, warningLine.value].filter(Boolean)
    return [warnings > 0 ? warningLine.value : 'Nothing needs attention']
})

const ICONS: Record<Tone, NomIcone> = { ok: 'coche', warning: 'alerte', danger: 'erreur', info: 'info', neutral: 'activite', muted: 'activite' }
const ICON_CLASS: Record<Tone, string> = {
    ok: 'bg-[var(--succes-fond)] text-[var(--succes)]',
    warning: 'bg-[var(--alerte-fond)] text-[var(--alerte)]',
    danger: 'bg-[var(--etat-erreur)] text-[var(--sur-accent)]',
    info: 'bg-[var(--surface-2)] text-[var(--doux)]',
    neutral: 'bg-[var(--surface-2)] text-[var(--doux)]',
    muted: 'bg-[var(--surface-2)] text-[var(--doux)]',
}

const since = (site: SiteHealth) => (site.down_since ? new Date(site.down_since).getTime() : 0)
const down = computed(() => props.sites.filter((s) => s.status === 'down').sort((a, b) => since(b) - since(a)))
const shown = computed(() => down.value.slice(0, MAX_DOWN))
const hidden = computed(() => down.value.length - shown.value.length)

// `updatedAgo` changes with the page clock: reading it keeps the ages in step.
const downFor = (site: SiteHealth) => {
    void props.updatedAgo
    return site.down_since ? `for ${formatDuration((Date.now() - since(site)) / 1000)}` : ''
}
</script>

<template>
    <section
        class="overflow-hidden rounded-carte border"
        :class="tone === 'danger' ? 'border-[var(--etat-erreur)] bg-[var(--danger-fond)]' : 'border-[var(--bord)] bg-[var(--surface)]'"
        aria-label="Global status"
        data-testid="overview-band"
    >
        <div class="flex flex-wrap items-center gap-x-4 gap-y-4 p-4 sm:p-5">
            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full" :class="ICON_CLASS[tone]" aria-hidden="true">
                <Icone :nom="ICONS[tone]" taille="md" />
            </span>
            <div class="min-w-0 flex-1 basis-52">
                <h2 data-testid="global-state" class="text-xl font-medium leading-tight text-[var(--texte)] sm:text-2xl">{{ headline }}</h2>
                <p class="mt-1 text-sm text-[var(--doux)]">
                    <span data-testid="global-details"><template v-for="(part, i) in details" :key="part"><span>{{ part }}{{ i < details.length - 1 || updatedAgo ? '\u00a0·' : '' }}</span>{{ ' ' }}</template></span><template v-if="updatedAgo"><span>{{ details.length ? 'updated' : 'Updated' }} {{ updatedAgo }}</span></template>
                </p>
            </div>
            <div class="flex flex-wrap gap-2 max-sm:w-full">
                <Bouton v-if="summary.monitors_total === 0" href="/monitors/create" variante="primaire">Add monitor</Bouton>
                <Bouton v-if="down.length" href="/incidents?status=active">Open incidents</Bouton>
                <Bouton v-if="summary.critical > 0" href="/inbox?severity=critical">Critical alerts</Bouton>
                <Bouton v-else-if="summary.warnings > 0" href="/inbox?severity=warning">Review warnings</Bouton>
                <Bouton v-if="summary.monitors_total > 0" href="/night" variante="discret">
                    <template #icone-avant><Icone nom="lune" taille="sm" /></template>
                    Night view
                </Bouton>
            </div>
        </div>

        <ul v-if="shown.length" class="border-t border-[color-mix(in_srgb,var(--etat-erreur)_30%,transparent)]" data-testid="monitors-down">
            <li v-for="site in shown" :key="site.monitor_id" class="border-b border-[color-mix(in_srgb,var(--etat-erreur)_18%,transparent)] last:border-b-0">
                <Link
                    :href="`/monitors/${site.monitor_id}`"
                    class="flex min-h-11 items-center gap-3 px-4 py-2 text-sm transition-colors hover:bg-[color-mix(in_srgb,var(--etat-erreur)_10%,transparent)] sm:px-5"
                >
                    <span class="min-w-0 flex-1 font-medium text-[var(--texte)] [overflow-wrap:anywhere]">{{ site.name }}</span>
                    <span class="shrink-0 text-[var(--danger)]">Down <span class="tabular-nums">{{ downFor(site) }}</span></span>
                    <Icone nom="chevron-droite" taille="sm" class="shrink-0 text-[var(--doux)]" />
                </Link>
            </li>
            <li v-if="hidden > 0">
                <Link href="/incidents?status=active" class="flex min-h-11 items-center px-4 py-2 text-sm text-[var(--doux)] hover:text-[var(--texte)] hover:underline sm:px-5">
                    {{ hidden }} more down
                </Link>
            </li>
        </ul>
    </section>
</template>
