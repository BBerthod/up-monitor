<script setup lang="ts">
// The drawing part of RunsTrendChart: one group of bars per full run (critical, high, warnings), drawn by the
// design system's SVG bar chart, which also draws the legend and the tooltip. RunsTrendChart still loads this
// file with defineAsyncComponent, so the chart code is only downloaded when a chart is shown.
//
// Every bar is a focusable target, so only the latest runs whose bars keep 24 px each in the measured width are
// drawn (latestRunsThatFit), and "Latest K of N runs" says so. The accessible summary keeps the figures of the
// runs that are cut.
import { computed } from 'vue'
import { GraphBarres } from '../../../theme/src/vue/graphiques'
import type { Donnee, Serie } from '../../../theme/src/vue/graphiques'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'
import { CHART_TEXTS } from '@/lib/chartTexts'
import { formatRunDate, formatRunDay, type TrendPoint } from '@/Types/monitorReports'
import { formatRunCount, latestRunsThatFit } from './runsTrendWindow'

const props = defineProps<{
    trend: TrendPoint[]
    /** Accessible summary of the chart, read in place of the generated one. */
    label: string
}>()

const { el, width } = useMeasuredWidth(360)

// Series tints of the design system's chart palette (state tokens: they keep their contrast in both themes,
// where the text tokens --danger / --alerte are tuned for text on a surface). Warnings keep the faded warning
// tone of the run grid below (SitesRunGrid), a variable of Up (app.css), so it stays apart from High.
const series: Serie[] = [
    { cle: 'crit', nom: 'Critical', couleur: 'var(--etat-erreur)' },
    { cle: 'high', nom: 'High', couleur: 'var(--etat-avert)' },
    { cle: 'warn', nom: 'Warnings', couleur: 'var(--up-serie-avert)' },
]

const shown = computed(() => latestRunsThatFit(props.trend, width.value))
const cut = computed(() => shown.value.length < props.trend.length)

const donnees = computed<Donnee[]>(() =>
    shown.value.map((p) => ({
        nom: formatRunDay(p.run_at),
        valeurs: { crit: p.counts.crit, high: p.counts.high, warn: p.counts.warn },
    })),
)

const libelle = computed(() => {
    if (!cut.value) return props.label
    const older = props.trend
        .slice(0, props.trend.length - shown.value.length)
        .map((p) => `${formatRunDate(p.run_at)}: ${p.counts.crit} critical, ${p.counts.high} high, ${p.counts.warn} warnings`)
    return `${props.label} The chart shows the latest ${shown.value.length} runs. Earlier runs, oldest first: ${older.join('; ')}.`
})
</script>

<template>
    <div ref="el" class="min-w-0">
        <p v-if="cut" class="mb-1 text-xs text-text-muted">Latest {{ shown.length }} of {{ trend.length }} runs</p>
        <GraphBarres :donnees="donnees" :series="series" :hauteur="180" :format-valeur="formatRunCount" :libelle="libelle" :textes="CHART_TEXTS" />
    </div>
</template>
