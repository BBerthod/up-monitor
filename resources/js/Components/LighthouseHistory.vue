<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bouton, Tableau, type ColonneTableau } from '../../theme/src/vue'
import SegmentedControl from '@/Components/SegmentedControl.vue'
import { formatDateTimeYear } from '@/lib/format'
import { emptyTableLabel } from '@/lib/radiank-labels'
import { evenIndices, fitLabelCount } from '@/lib/chartAxis'
import { useMeasuredWidth } from '@/Composables/useMeasuredWidth'

const props = defineProps<{
    history: Array<{
        performance: number
        accessibility: number
        best_practices: number
        seo: number
        lcp: number | null
        fcp: number | null
        cls: number | null
        tbt: number | null
        speed_index: number | null
        scored_at: string
    }> | null
    monitorId: number
}>()

const currentPeriod = ref('30d')

const setPeriod = (period: string) => {
    currentPeriod.value = period
    router.visit(route('monitors.show', props.monitorId) + '?lh_period=' + period, {
        only: ['lighthouseHistory'],
        preserveState: true,
        preserveScroll: true,
    })
}

// The viewBox is as wide as the chart really is (1 unit = 1 px), so the 12 px labels stay 12 px on a phone;
// below COMPACT_W the margins, the height and the number of x labels shrink to fit.
const COMPACT_W = 560
const X_LABEL_PX = 64
const { el: chartBox, width: viewBoxWidth } = useMeasuredWidth(800)
const compact = computed(() => viewBoxWidth.value < COMPACT_W)
const viewBoxHeight = computed(() => (compact.value ? 240 : 300))
const padding = computed(() => (compact.value
    ? { left: 40, right: 24, top: 20, bottom: 40 }
    : { left: 60, right: 20, top: 20, bottom: 40 }))
const chartWidth = computed(() => viewBoxWidth.value - padding.value.left - padding.value.right)
const chartHeight = computed(() => viewBoxHeight.value - padding.value.top - padding.value.bottom)

const chartData = computed(() => {
    if (!props.history || props.history.length === 0) return []
    return [...props.history].sort((a, b) =>
        new Date(a.scored_at).getTime() - new Date(b.scored_at).getTime()
    )
})

const gridLines = [0, 25, 50, 75, 100]

const getY = (value: number) => padding.value.top + chartHeight.value - (value / 100) * chartHeight.value
const getX = (index: number) => {
    if (chartData.value.length <= 1) return padding.value.left + chartWidth.value / 2
    return padding.value.left + (index / (chartData.value.length - 1)) * chartWidth.value
}

const generatePath = (key: 'performance' | 'accessibility' | 'best_practices' | 'seo') => {
    if (chartData.value.length === 0) return ''
    return chartData.value.map((point, i) => {
        return `${i === 0 ? 'M' : 'L'} ${getX(i)} ${getY(point[key])}`
    }).join(' ')
}

const formatXLabel = (dateStr: string) => {
    const date = new Date(dateStr)
    if (currentPeriod.value === '90d') {
        const month = date.toLocaleDateString('en-US', { month: 'short' })
        const year = date.getFullYear().toString().slice(-2)
        return `${month} '${year}`
    }
    return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
}

const xLabelIndices = computed(() => {
    return evenIndices(chartData.value.length, fitLabelCount(chartWidth.value, X_LABEL_PX, 7))
})

const lineColors = {
    performance: 'var(--teinte-sauge)',
    accessibility: 'var(--teinte-lilas)',
    best_practices: 'var(--teinte-or)',
    seo: 'var(--teinte-corail)',
}

const lineTextColors = {
    performance: 'var(--teinte-sauge-texte)',
    accessibility: 'var(--teinte-lilas-texte)',
    best_practices: 'var(--teinte-or-texte)',
    seo: 'var(--teinte-corail-texte)',
}

const tooltipData = ref<{
    x: number; y: number; date: string
    performance: number; accessibility: number; best_practices: number; seo: number
    lcp: number | null; fcp: number | null; cls: number | null; tbt: number | null; speed_index: number | null
} | null>(null)

const showTooltip = (event: MouseEvent, index: number) => {
    const point = chartData.value[index]
    if (!point) return
    tooltipData.value = { x: event.clientX, y: event.clientY, ...point, date: point.scored_at }
}
const hideTooltip = () => { tooltipData.value = null }

const formatVital = (value: number | null, unit: string = '', decimals: number = 0) => {
    if (value === null) return '—'
    if (decimals > 0) return value.toFixed(decimals) + unit
    return Math.round(value) + unit
}

const currentPage = ref(1)
const itemsPerPage = 10
const totalPages = computed(() => props.history ? Math.ceil(props.history.length / itemsPerPage) : 0)
const paginatedHistory = computed(() => {
    if (!props.history) return []
    const start = (currentPage.value - 1) * itemsPerPage
    return props.history.slice(start, start + itemsPerPage)
})

const colonnes: ColonneTableau[] = [
    { cle: 'scored_at', libelle: 'Date', principale: true },
    { cle: 'performance', libelle: 'Perf', numerique: true },
    { cle: 'accessibility', libelle: 'A11y', numerique: true },
    { cle: 'best_practices', libelle: 'BP', numerique: true },
    { cle: 'seo', libelle: 'SEO', numerique: true },
    { cle: 'lcp', libelle: 'LCP', numerique: true },
    { cle: 'fcp', libelle: 'FCP', numerique: true },
    { cle: 'cls', libelle: 'CLS', numerique: true },
    { cle: 'tbt', libelle: 'TBT', numerique: true },
    { cle: 'speed_index', libelle: 'SI', numerique: true },
]

const getScoreColor = (score: number) => score >= 90 ? 'text-[var(--succes)]' : score >= 50 ? 'text-[var(--alerte)]' : 'text-[var(--danger)]'

const ariaLabel = computed(() => {
    const data = chartData.value
    if (data.length === 0) return `Lighthouse score history, last ${currentPeriod.value}: no data.`
    const last = data[data.length - 1]
    return `Lighthouse score history, last ${currentPeriod.value}: ${data.length} audits. Latest scores: performance ${last.performance}, accessibility ${last.accessibility}, best practices ${last.best_practices}, SEO ${last.seo}.`
})
</script>

<template>
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <h3 class="section-label">Lighthouse History</h3>
            <SegmentedControl :options="['7d', '30d', '90d']" :model-value="currentPeriod" @update:model-value="setPeriod" />
        </div>

        <div v-if="!history || history.length === 0" class="text-center py-12 text-[var(--doux)]">
            No Lighthouse history yet
        </div>

        <div v-else class="space-y-4">
            <div :ref="(e) => (chartBox = e as HTMLElement | null)" class="bg-[var(--surface)] border border-[var(--bord)] rounded-lg p-4">
                <svg :viewBox="`0 0 ${viewBoxWidth} ${viewBoxHeight}`" class="w-full h-auto" preserveAspectRatio="xMidYMid meet" role="img" :aria-label="ariaLabel">
                    <line v-for="y in gridLines" :key="'g-' + y" :x1="padding.left" :x2="viewBoxWidth - padding.right" :y1="getY(y)" :y2="getY(y)" stroke="var(--bord-champ)" stroke-dasharray="2 4" />

                    <text v-for="y in gridLines" :key="'yt-' + y" :x="padding.left - 10" :y="getY(y) + 4" text-anchor="end" style="font-size: var(--taille-xs); fill: var(--faible)">{{ y }}</text>

                    <text v-for="i in xLabelIndices" :key="'xl-' + i" :x="getX(i)" :y="viewBoxHeight - 10" text-anchor="middle" style="font-size: var(--taille-xs); fill: var(--faible)">{{ formatXLabel(chartData[i].scored_at) }}</text>

                    <path :d="generatePath('performance')" fill="none" :stroke="lineColors.performance" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                    <path :d="generatePath('accessibility')" fill="none" :stroke="lineColors.accessibility" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                    <path :d="generatePath('best_practices')" fill="none" :stroke="lineColors.best_practices" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                    <path :d="generatePath('seo')" fill="none" :stroke="lineColors.seo" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />

                    <g v-for="(point, i) in chartData" :key="'pt-' + i">
                        <circle :cx="getX(i)" :cy="getY(point.performance)" r="3" :fill="lineColors.performance" class="cursor-pointer" @mouseenter="showTooltip($event, i)" @mouseleave="hideTooltip" />
                        <circle :cx="getX(i)" :cy="getY(point.accessibility)" r="3" :fill="lineColors.accessibility" class="cursor-pointer" @mouseenter="showTooltip($event, i)" @mouseleave="hideTooltip" />
                        <circle :cx="getX(i)" :cy="getY(point.best_practices)" r="3" :fill="lineColors.best_practices" class="cursor-pointer" @mouseenter="showTooltip($event, i)" @mouseleave="hideTooltip" />
                        <circle :cx="getX(i)" :cy="getY(point.seo)" r="3" :fill="lineColors.seo" class="cursor-pointer" @mouseenter="showTooltip($event, i)" @mouseleave="hideTooltip" />
                    </g>
                </svg>
            </div>

            <div class="flex flex-wrap gap-6 justify-center text-sm">
                <div class="flex items-center gap-2">
                    <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: lineColors.performance }"></span>
                    <span class="text-[var(--doux)]">Performance</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: lineColors.accessibility }"></span>
                    <span class="text-[var(--doux)]">Accessibility</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: lineColors.best_practices }"></span>
                    <span class="text-[var(--doux)]">Best Practices</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: lineColors.seo }"></span>
                    <span class="text-[var(--doux)]">SEO</span>
                </div>
            </div>

            <Tableau
                class="tableau-nu"
                :colonnes="colonnes"
                :lignes="paginatedHistory"
                :cle-ligne="(row) => row.scored_at"
                libelle="Lighthouse audit history"
                :vide="emptyTableLabel"
            >
                <template #cellule-scored_at="{ ligne }"><span class="whitespace-nowrap">{{ formatDateTimeYear(ligne.scored_at) }}</span></template>
                <template #cellule-performance="{ ligne }"><span :class="getScoreColor(ligne.performance)">{{ ligne.performance }}</span></template>
                <template #cellule-accessibility="{ ligne }"><span :class="getScoreColor(ligne.accessibility)">{{ ligne.accessibility }}</span></template>
                <template #cellule-best_practices="{ ligne }"><span :class="getScoreColor(ligne.best_practices)">{{ ligne.best_practices }}</span></template>
                <template #cellule-seo="{ ligne }"><span :class="getScoreColor(ligne.seo)">{{ ligne.seo }}</span></template>
                <template #cellule-lcp="{ ligne }">{{ formatVital(ligne.lcp, 'ms') }}</template>
                <template #cellule-fcp="{ ligne }">{{ formatVital(ligne.fcp, 'ms') }}</template>
                <template #cellule-cls="{ ligne }">{{ formatVital(ligne.cls, '', 4) }}</template>
                <template #cellule-tbt="{ ligne }">{{ formatVital(ligne.tbt, 'ms') }}</template>
                <template #cellule-speed_index="{ ligne }">{{ formatVital(ligne.speed_index, 'ms') }}</template>

                <template v-if="totalPages > 1" #pied>
                    <Bouton :desactive="currentPage === 1" @click="currentPage--">
                        Prev
                    </Bouton>
                    <span class="text-sm text-[var(--doux)]">Page {{ currentPage }} of {{ totalPages }}</span>
                    <Bouton :desactive="currentPage === totalPages" @click="currentPage++">
                        Next
                    </Bouton>
                </template>
            </Tableau>
        </div>

        <Teleport to="body">
            <div v-if="tooltipData"
                class="fixed z-50 bg-[var(--surface)] border border-[var(--bord)] text-[var(--texte)] rounded-lg px-3 py-2 text-xs pointer-events-none"
                :style="{ left: tooltipData.x + 15 + 'px', top: tooltipData.y + 15 + 'px' }">
                <div class="text-[var(--doux)] mb-2 font-medium">{{ formatDateTimeYear(tooltipData.date) }}</div>
                <div class="space-y-1">
                    <div class="flex justify-between gap-4"><span :style="{ color: lineTextColors.performance }">Performance</span><span class="font-mono text-[var(--texte)]">{{ tooltipData.performance }}</span></div>
                    <div class="flex justify-between gap-4"><span :style="{ color: lineTextColors.accessibility }">Accessibility</span><span class="font-mono text-[var(--texte)]">{{ tooltipData.accessibility }}</span></div>
                    <div class="flex justify-between gap-4"><span :style="{ color: lineTextColors.best_practices }">Best Practices</span><span class="font-mono text-[var(--texte)]">{{ tooltipData.best_practices }}</span></div>
                    <div class="flex justify-between gap-4"><span :style="{ color: lineTextColors.seo }">SEO</span><span class="font-mono text-[var(--texte)]">{{ tooltipData.seo }}</span></div>
                </div>
                <div class="border-t border-[var(--bord)] mt-2 pt-2 space-y-1">
                    <div class="flex justify-between gap-4"><span class="text-[var(--faible)]">LCP</span><span class="font-mono text-[var(--doux)]">{{ formatVital(tooltipData.lcp, 'ms') }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-[var(--faible)]">FCP</span><span class="font-mono text-[var(--doux)]">{{ formatVital(tooltipData.fcp, 'ms') }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-[var(--faible)]">CLS</span><span class="font-mono text-[var(--doux)]">{{ formatVital(tooltipData.cls, '', 4) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-[var(--faible)]">TBT</span><span class="font-mono text-[var(--doux)]">{{ formatVital(tooltipData.tbt, 'ms') }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-[var(--faible)]">Speed Index</span><span class="font-mono text-[var(--doux)]">{{ formatVital(tooltipData.speed_index, 'ms') }}</span></div>
                </div>
            </div>
        </Teleport>
    </div>
</template>
