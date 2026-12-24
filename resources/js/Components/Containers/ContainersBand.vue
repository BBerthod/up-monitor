<script setup lang="ts">
// The answer to "are the containers fine?", first block of the container pages. Same shape as the band of
// the Overview: one sentence, then every service in trouble, the worst first, each one click away.
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Icone, type NomIcone } from '../../../theme/src/vue'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { formatDuration } from '@/lib/format'
import { containerState, TONE_DOT, TONE_TEXT, type Tone } from '@/lib/state'
import type { ContainerRow, ContainerSummary } from '@/Types/containers'

const props = defineProps<{
    summary: ContainerSummary
    containers: ContainerRow[]
    serverId: number
}>()

const MAX_ROWS = 5
const { timeAgo } = useTimeAgo()
const expanded = ref(false)

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

const troubled = computed(() => {
    const rank = (row: ContainerRow) => (row.status === 'critical' ? 0 : 1)
    return props.containers
        .filter((row) => row.status === 'critical' || row.status === 'warning')
        .sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name))
})
const shown = computed(() => (expanded.value ? troubled.value : troubled.value.slice(0, MAX_ROWS)))

const silentFor = computed(() => {
    if (!props.summary.stale || !props.summary.captured_at) return null
    return formatDuration((Date.now() - new Date(props.summary.captured_at).getTime()) / 1000)
})

const tone = computed<Tone>(() => {
    if (props.summary.critical > 0) return 'danger'
    if (props.summary.stale || props.summary.warning > 0) return 'warning'
    return props.summary.total === 0 ? 'neutral' : 'ok'
})

const headline = computed(() => {
    const { critical, warning, running, total } = props.summary
    if (silentFor.value) return `No news for ${silentFor.value}`
    if (critical > 0 && warning > 0) return `${critical} critical, ${warning} to watch`
    if (critical > 0) return `${critical} critical`
    if (warning > 0) return `${warning} to watch`
    if (total === 0) return 'No services yet'
    return running === total ? `All ${plural(total, 'service')} running` : `${running} of ${plural(total, 'service')} running`
})

const details = computed(() => {
    const { critical, warning, running, total, captured_at: at } = props.summary
    if (silentFor.value) return ['The containers agent stopped reporting', 'the figures below are the last ones it sent']
    const parts: string[] = []
    if (critical > 0 || warning > 0) parts.push(`${running} of ${plural(total, 'service')} running`)
    else if (total > 0) parts.push('Nothing needs attention')
    if (at) parts.push(`updated ${timeAgo(at).toLowerCase()}`)
    return parts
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

// Most alert titles already name the service: naming it twice on one row only makes it longer.
const named = (row: ContainerRow) => (row.alert_title ?? '').includes(row.name)
</script>

<template>
    <section
        class="overflow-hidden rounded-carte border"
        :class="tone === 'danger' ? 'border-[var(--etat-erreur)] bg-[var(--danger-fond)]' : 'border-[var(--bord)] bg-[var(--surface)]'"
        aria-label="Containers status"
        data-testid="containers-band"
    >
        <div class="flex items-center gap-4 p-4 sm:p-5">
            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full" :class="ICON_CLASS[tone]" aria-hidden="true">
                <Icone :nom="ICONS[tone]" taille="md" />
            </span>
            <div class="min-w-0 flex-1">
                <h2 class="text-xl font-medium leading-tight text-[var(--texte)] sm:text-2xl">{{ headline }}</h2>
                <p class="mt-1 text-sm text-[var(--doux)]">
                    <template v-for="(part, i) in details" :key="part"><span>{{ part }}{{ i < details.length - 1 ? '\u00a0·' : '' }}</span>{{ ' ' }}</template>
                </p>
            </div>
        </div>

        <ul v-if="shown.length" class="border-t border-[color-mix(in_srgb,var(--texte)_12%,transparent)]" data-testid="containers-troubled">
            <li v-for="row in shown" :key="row.id" class="border-b border-[color-mix(in_srgb,var(--texte)_8%,transparent)] last:border-b-0">
                <Link
                    :href="route('servers.containers.show', { server: serverId, container: row.id })"
                    class="flex min-h-12 items-center gap-3 px-4 py-2.5 text-sm transition-colors hover:bg-[color-mix(in_srgb,var(--texte)_5%,transparent)] sm:px-5"
                >
                    <span class="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
                        <span class="inline-flex shrink-0 items-center gap-2 font-medium sm:w-24" :class="TONE_TEXT[containerState(row.status).tone]">
                            <span class="h-2 w-2 shrink-0 rounded-full" :class="TONE_DOT[containerState(row.status).tone]" aria-hidden="true" />{{ containerState(row.status).label }}
                        </span>
                        <span class="min-w-0 text-[var(--texte)] [overflow-wrap:anywhere]">
                            <template v-if="!named(row)"><span class="font-medium">{{ row.name }}</span>{{ row.alert_title ? ': ' : '' }}</template>{{ row.alert_title }}
                        </span>
                    </span>
                    <Icone nom="chevron-droite" taille="sm" class="shrink-0 text-[var(--doux)]" />
                </Link>
            </li>
            <li v-if="troubled.length > shown.length">
                <button
                    type="button"
                    class="flex min-h-11 w-full items-center px-4 py-2 text-left text-sm text-[var(--doux)] hover:text-[var(--texte)] hover:underline sm:px-5"
                    @click="expanded = true"
                >{{ troubled.length - shown.length }} more to look at</button>
            </li>
        </ul>
    </section>
</template>
