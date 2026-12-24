<script setup lang="ts">
// The wall: one tile per site, a whole portfolio on one screen. A site in trouble gets a large tile
// (the page puts that group first), the others stay small and quiet. The state is told by the icon
// and by words, never by the colour alone, and a name is never cut: a long one takes a wider tile.
import { Link } from '@inertiajs/vue3'
import { Icone, type NomIcone } from '../../../theme/src/vue'
import { alertsLabel, monitorsLabel, siteState, type SiteRow } from '@/lib/sites'
import { trackingState, type Tone } from '@/lib/state'

defineProps<{
    sites: SiteRow[]
    /** Large tiles, for the sites that need attention. */
    large?: boolean
    /** The site Up is focused on, if any. */
    focusedId?: number | null
}>()

// A small tile holds about 18 characters on a line, and a line only breaks cleanly after a space or a hyphen.
const LONG_NAME = 24
const LONG_WORD = 18
const needsRoom = (name: string) => name.length > LONG_NAME || name.split(/[\s-]+/).some((word) => word.length > LONG_WORD)

const ICONS: Record<Tone, NomIcone> = { ok: 'coche', warning: 'alerte', danger: 'erreur', info: 'info', neutral: 'moins', muted: 'moins' }

const TILE: Record<Tone, string> = {
    danger: 'border-[var(--etat-erreur)] bg-[var(--danger-fond)] text-[var(--danger)]',
    warning: 'border-[color-mix(in_srgb,var(--etat-avert)_45%,transparent)] bg-[var(--alerte-fond)] text-[var(--alerte)]',
    ok: 'border-[var(--bord)] bg-[var(--surface)] text-[var(--succes)]',
    info: 'border-[var(--bord)] bg-[var(--surface)] text-[var(--doux)]',
    neutral: 'border-dashed border-[var(--bord-champ)] bg-[var(--surface)] text-[var(--doux)]',
    muted: 'border-dashed border-[var(--bord-champ)] bg-[var(--surface)] text-[var(--doux)]',
}

const isDown = (site: SiteRow) => site.monitors_down > 0

/** What there is to know, in words. Empty for a site that is simply fine: its check mark says it. */
const problem = (site: SiteRow): string => {
    const parts = [
        isDown(site) ? monitorsLabel(site) : '',
        alertsLabel(site),
        site.tracking_status !== 'tracked' ? trackingState(site.tracking_status).label : '',
    ].filter(Boolean)
    if (parts.length) return parts.join(', ')
    const { tone, label } = siteState(site)
    return tone === 'ok' ? '' : label
}
</script>

<template>
    <!-- Small tiles: 10rem keeps a common name on one line; the 50% keeps two columns on the narrowest phones, where a wide tile would overflow. -->
    <ul class="grid" :class="large ? 'gap-2 grid-cols-[repeat(auto-fill,minmax(min(100%,17rem),1fr))]' : 'gap-1.5 grid-cols-[repeat(auto-fill,minmax(min(10rem,50%-0.25rem),1fr))]'">
        <li v-for="site in sites" :key="site.id" data-testid="site-tile" :class="{ 'col-span-2': !large && needsRoom(site.alias) }">
            <Link
                :href="route('sites.show', site.id)"
                :title="site.primary_domain"
                class="flex h-full border transition-colors hover:border-current focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--focus)]"
                :class="[
                    TILE[siteState(site).tone],
                    large ? 'flex-col justify-between gap-4 rounded-carte p-4' : 'min-h-11 items-center gap-1.5 rounded-[10px] px-2 py-1 sm:min-h-10',
                    large && isDown(site) ? 'sm:min-h-36' : '',
                    // Filled for an outage, outlined for an alert alone: what is down stands out first.
                    large && !isDown(site) ? '!bg-[var(--surface)]' : '',
                ]"
            >
                <Icone v-if="!large" :nom="ICONS[siteState(site).tone]" taille="sm" class="shrink-0" />
                <span
                    class="min-w-0 text-[var(--texte)] [overflow-wrap:anywhere]"
                    :class="large ? ['font-medium leading-tight', isDown(site) ? 'text-xl' : 'text-base'] : 'text-[13px] leading-[1.15]'"
                >
                    {{ site.alias }}
                    <span v-if="focusedId === site.id" class="text-[13px] font-normal text-[var(--doux)]">(focused)</span>
                    <span v-if="!large && problem(site)" class="block text-xs leading-tight text-[var(--doux)]">{{ problem(site) }}</span>
                    <span v-if="!large && !problem(site)" class="sr-only">, no problem</span>
                </span>
                <span v-if="large" class="flex items-start gap-2 text-sm font-medium leading-snug">
                    <Icone :nom="ICONS[siteState(site).tone]" taille="sm" class="mt-0.5 shrink-0" />
                    {{ problem(site) }}
                </span>
            </Link>
        </li>
    </ul>
</template>
