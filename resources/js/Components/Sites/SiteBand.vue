<script setup lang="ts">
// The answer to "is this site fine?", first block of the site page. Same shape as the band of the Overview:
// one sentence, the facts that place the site, then every monitor that is down, one click away.
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Bouton, Icone, type NomIcone } from '../../../theme/src/vue'
import { formatDuration } from '@/lib/format'
import { TONE_TEXT, healthScoreTone, type Tone } from '@/lib/state'
import type { MonitorRef, TimelineItem } from '@/Types/siteCockpit'

const props = defineProps<{
    site: {
        id: number
        domain: string
        locales: string[] | null
        server: { id: number; name: string } | null
        health: { score: number; trend?: 'up' | 'down' | 'stable' | null } | null
        tracking_status: string
    }
    monitors: MonitorRef[]
    criticalAlerts: number
    warnings: number
    /** Read for the start and the cause of the incident still open on each monitor. */
    timeline: TimelineItem[]
}>()

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

const active = computed(() => props.monitors.filter((m) => m.status !== 'paused'))
const down = computed(() => active.value.filter((m) => m.status === 'down'))
const tracked = computed(() => props.site.tracking_status === 'tracked')

const tone = computed<Tone>(() => {
    if (!tracked.value || active.value.length === 0) return 'neutral'
    if (down.value.length > 0 || props.criticalAlerts > 0) return 'danger'
    return props.warnings > 0 ? 'warning' : 'ok'
})

const upLine = computed(() => {
    const total = active.value.length
    if (total === 1) return 'The monitor is up'
    return total === 2 ? 'Both monitors up' : `All ${total} monitors up`
})
const headline = computed(() => {
    if (props.monitors.length === 0) return 'No monitor on this site yet'
    if (active.value.length === 0) return 'Monitoring paused'
    if (down.value.length > 0) {
        if (active.value.length === 1) return 'The site is down'
        return down.value.length === active.value.length
            ? `All ${plural(down.value.length, 'monitor')} down`
            : `${down.value.length} of ${active.value.length} monitors down`
    }
    if (tracked.value && props.criticalAlerts > 0) return `${plural(props.criticalAlerts, 'critical alert')} open`
    return upLine.value
})
// What the headline leaves out.
const rest = computed(() => {
    if (!tracked.value || active.value.length === 0) return null
    if (down.value.length > 0) return props.criticalAlerts > 0 ? `${plural(props.criticalAlerts, 'critical alert')} open` : null
    if (props.criticalAlerts > 0) return upLine.value
    return props.warnings > 0 ? `${plural(props.warnings, 'warning')} to review` : 'Nothing needs attention'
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

const TREND = { up: { mark: '▲', text: 'rising' }, down: { mark: '▼', text: 'falling' } } as const
const trend = computed(() => {
    const t = props.site.health?.trend
    return t === 'up' || t === 'down' ? TREND[t] : null
})

const openIncident = (id: number) => props.timeline.find((t) => t.kind === 'incident' && t.monitor_id === id && !t.resolved_at)
const downLabel = (id: number) => {
    const incident = openIncident(id)
    return incident ? `for ${formatDuration((Date.now() - new Date(incident.at).getTime()) / 1000)}` : ''
}
const siteUrl = computed(() => `https://${props.site.domain}`)
</script>

<template>
    <section
        class="overflow-hidden rounded-carte border"
        :class="tone === 'danger' ? 'border-[var(--etat-erreur)] bg-[var(--danger-fond)]' : 'border-[var(--bord)] bg-[var(--surface)]'"
        aria-label="Site status"
        data-testid="site-band"
    >
        <div class="flex flex-wrap items-center gap-4 p-4 sm:p-5">
            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full" :class="ICON_CLASS[tone]" aria-hidden="true">
                <Icone :nom="ICONS[tone]" taille="md" />
            </span>
            <div class="min-w-0 flex-1 basis-52 sm:basis-72">
                <h2 class="text-xl font-medium leading-tight text-[var(--texte)] sm:text-2xl">{{ headline }}</h2>
                <p v-if="rest" class="mt-1 text-sm text-[var(--doux)]">{{ rest }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:[&>*]:grow">
                <Bouton v-if="tracked && monitors.length === 0" class="max-sm:basis-full" :href="route('monitors.create')" variante="primaire">Add a monitor</Bouton>
                <a :href="siteUrl" target="_blank" rel="noopener" class="rk-bouton rk-bouton-secondaire rk-bouton-moyen">
                    Open site
                    <Icone nom="lien-externe" taille="sm" />
                </a>
                <Bouton :href="route('sites.keywords', site.id)" variante="secondaire">Keywords</Bouton>
                <Bouton :href="route('sites.edit', site.id)" variante="secondaire">Edit</Bouton>
            </div>
        </div>

        <ul v-if="down.length" class="border-t border-[color-mix(in_srgb,var(--etat-erreur)_30%,transparent)]" data-testid="site-monitors-down">
            <li v-for="m in down" :key="m.id" class="border-b border-[color-mix(in_srgb,var(--etat-erreur)_18%,transparent)] last:border-b-0">
                <Link
                    :href="route('monitors.show', m.id)"
                    class="flex min-h-11 items-center gap-3 px-4 py-2 text-sm transition-colors hover:bg-[color-mix(in_srgb,var(--etat-erreur)_10%,transparent)] sm:px-5"
                >
                    <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                        <span class="font-medium text-[var(--texte)]">{{ m.name }}</span>
                        <span v-if="openIncident(m.id)?.cause" class="block text-[13px] text-[var(--doux)]">{{ openIncident(m.id)?.cause }}</span>
                    </span>
                    <span class="shrink-0 text-[var(--danger)]">Down <span class="tabular-nums">{{ downLabel(m.id) }}</span></span>
                    <Icone nom="chevron-droite" taille="sm" class="shrink-0 text-[var(--doux)]" />
                </Link>
            </li>
        </ul>

        <dl
            class="m-0 flex flex-wrap gap-x-8 gap-y-2 border-t px-4 py-3 text-sm sm:px-5"
            :class="tone === 'danger' ? 'border-[color-mix(in_srgb,var(--etat-erreur)_30%,transparent)]' : 'border-[var(--bord)]'"
        >
            <div class="flex min-w-0 gap-2">
                <dt class="shrink-0 text-[var(--doux)]">Domain</dt>
                <dd class="m-0 min-w-0 text-[var(--texte)] [overflow-wrap:anywhere]">{{ site.domain }}</dd>
            </div>
            <div v-if="site.server" class="flex min-w-0 gap-2">
                <dt class="shrink-0 text-[var(--doux)]">Server</dt>
                <dd class="m-0 min-w-0 [overflow-wrap:anywhere]">
                    <Link :href="route('servers.show', site.server.id)" class="text-[var(--texte)] underline decoration-[var(--bord-champ)] underline-offset-4 hover:decoration-[var(--texte)]">{{ site.server.name }}</Link>
                </dd>
            </div>
            <div v-if="site.locales?.length" class="flex min-w-0 gap-2">
                <dt class="shrink-0 text-[var(--doux)]">{{ site.locales.length === 1 ? 'Language' : 'Languages' }}</dt>
                <dd class="m-0 min-w-0 text-[var(--texte)]">{{ site.locales.join(', ') }}</dd>
            </div>
            <div v-if="site.health" class="flex min-w-0 gap-2">
                <dt class="shrink-0 text-[var(--doux)]">Health score</dt>
                <dd class="m-0 tabular-nums">
                    <span class="font-medium" :class="healthScoreTone(site.health.score) === 'ok' ? 'text-[var(--texte)]' : TONE_TEXT[healthScoreTone(site.health.score)]">{{ site.health.score }}</span><span class="text-[var(--doux)]">/100</span>
                    <span v-if="trend" class="ml-1.5 text-xs text-[var(--doux)]"><span aria-hidden="true">{{ trend.mark }}</span> {{ trend.text }}</span>
                </dd>
            </div>
        </dl>
    </section>
</template>
