<script setup lang="ts">
import { computed, h } from 'vue'
import { Carte, Icone, type NomIcone } from '../../../theme/src/vue'
import Sparkline from '@/Components/Sparkline.vue'
import UptimeTimelineStrip from '@/Components/UptimeTimelineStrip.vue'
import { formatDuration, formatMs } from '@/lib/format'

export interface DayIncident {
    id: number
    cause: string
    cause_label: string
    started_at: string
    resolved_at: string | null
    duration_seconds: number
    ongoing: boolean
}

export interface AvailabilityDay {
    date: string
    uptime: number | null
    status: 'up' | 'partial' | 'down' | 'no_data'
    incidents: DayIncident[]
}

export interface Response24h {
    current_ms: number | null
    series: (number | null)[]
}

export interface OpenAlertCounts {
    critical: number
    warning: number
    info: number
    total: number
}

const props = defineProps<{
    uptime30d: number | null
    days: AvailabilityDay[]
    response: Response24h | null
    seoScore: number | null
    /** Incidents started in the last 30 days, null without a monitor. */
    incidents30d: number | null
    incidentsOpen: number
    mttrMinutes: number | null
}>()

const makeIcon = (nom: NomIcone) => () => h(Icone, { nom })

const availabilityIcon = makeIcon('activite')
const responseIcon = makeIcon('horloge')
const seoIcon = makeIcon('graphique')
const incidentsIcon = makeIcon('alerte')

const uptimeFormatted = computed(() => (props.uptime30d != null ? props.uptime30d.toFixed(2) : null))

const currentMs = computed(() => props.response?.current_ms ?? null)

const responseParts = computed(() => {
    if (currentMs.value == null) return null
    const formatted = formatMs(currentMs.value)
    const match = formatted.match(/^(.+?)\s+(\S+)$/)
    if (!match) return { value: formatted, unit: '', full: formatted }
    return { value: match[1], unit: match[2], full: formatted }
})

// An hour without a check stays null: the sparkline leaves a gap there instead of joining its neighbours.
const responsePoints = computed(() => props.response?.series ?? [])
const responseMeasured = computed(() => responsePoints.value.filter((v) => v !== null).length)

const responseAriaLabel = computed(() =>
    responseParts.value
        ? `Response time over 24 hours, ${responseParts.value.full} now`
        : 'Response time over 24 hours, no data',
)

const clampedSeoScore = computed(() =>
    props.seoScore != null ? Math.max(0, Math.min(100, Math.round(props.seoScore))) : null,
)

const seoFillColor = computed(() => {
    if (clampedSeoScore.value == null) return 'var(--faible)'
    if (clampedSeoScore.value >= 90) return 'var(--succes)'
    if (clampedSeoScore.value >= 50) return 'var(--alerte)'
    return 'var(--danger)'
})

/** "fixed in 12 min on average": the average over the incidents resolved in the period. */
const recovery = computed(() => (props.mttrMinutes == null ? '' : `fixed in ${formatDuration(props.mttrMinutes * 60)} on average`))
</script>

<template>
    <!-- Short header labels: size the title to its text, not the design system's 160px basis, so the badge stays on
         its line. Measured with 1.2.0: without it the badge drops under the title at 1280px (four cards) and 1440px. -->
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4 [&_.rk-carte-titre]:basis-auto!">
        <!-- 1. Availability -->
        <Carte as="article" titre="Availability" :icone="availabilityIcon" class="flex min-w-0 flex-col gap-3">
            <template #entete-droite>
                <span class="whitespace-nowrap text-[13px] font-normal text-[var(--doux)]">30 d</span>
            </template>

            <p v-if="uptimeFormatted !== null" class="m-0 text-[28px] font-normal leading-none tracking-[-0.02em] tabular-nums text-[var(--texte)]">
                {{ uptimeFormatted }}<span class="ml-0.5 text-[13px] font-normal text-[var(--doux)]">%</span>
            </p>
            <p v-else class="m-0 text-[15px] font-normal leading-7 text-[var(--doux)]">No data</p>

            <div v-if="days.length > 0" class="mt-auto">
                <UptimeTimelineStrip :days="days" />
            </div>
        </Carte>

        <!-- 2. Response time -->
        <Carte as="article" titre="Response time" :icone="responseIcon" class="flex min-w-0 flex-col gap-3">
            <template #entete-droite>
                <span class="whitespace-nowrap text-[13px] font-normal text-[var(--doux)]">24 h</span>
            </template>

            <p v-if="responseParts !== null" class="m-0 text-[28px] font-normal leading-none tracking-[-0.02em] tabular-nums text-[var(--texte)]">
                {{ responseParts.value }}<span v-if="responseParts.unit" class="ml-0.5 text-[13px] font-normal text-[var(--doux)]">{{ responseParts.unit }}</span>
            </p>
            <p v-else class="m-0 text-[15px] font-normal leading-7 text-[var(--doux)]">No data</p>

            <div v-if="responseParts !== null" :class="['mt-auto', responseMeasured > 1 ? '-mx-4' : '']">
                <Sparkline :points="responsePoints" :aria-label="responseAriaLabel" />
            </div>
        </Carte>

        <!-- 3. SEO score -->
        <Carte as="article" titre="SEO score" :icone="seoIcon" class="flex min-w-0 flex-col gap-3">
            <template #entete-droite>
                <span class="whitespace-nowrap text-[13px] font-normal text-[var(--doux)]">/ 100</span>
            </template>

            <p v-if="clampedSeoScore !== null" class="m-0 text-[28px] font-normal leading-none tracking-[-0.02em] tabular-nums text-[var(--texte)]">
                {{ clampedSeoScore }}
            </p>
            <p v-else class="m-0 text-[15px] font-normal leading-7 text-[var(--doux)]">No data</p>

            <div
                v-if="clampedSeoScore !== null"
                role="img"
                :aria-label="`SEO score ${clampedSeoScore} out of 100`"
                class="mt-auto h-2.5 w-full overflow-hidden rounded-full bg-[var(--piste)]"
            >
                <span
                    class="block h-full rounded-full"
                    :style="{ width: `${clampedSeoScore}%`, backgroundColor: seoFillColor }"
                />
            </div>
        </Carte>

        <!-- 4. Incidents -->
        <Carte as="article" titre="Incidents" :icone="incidentsIcon" class="flex min-w-0 flex-col gap-3">
            <template #entete-droite>
                <span class="whitespace-nowrap text-[13px] font-normal text-[var(--doux)]">30 d</span>
            </template>

            <p v-if="incidents30d !== null" class="m-0 text-[28px] font-normal leading-none tracking-[-0.02em] tabular-nums text-[var(--texte)]">
                {{ incidents30d }}
            </p>
            <p v-else class="m-0 text-[15px] font-normal leading-7 text-[var(--doux)]">No data</p>

            <p v-if="incidents30d !== null" class="m-0 mt-auto text-sm text-[var(--doux)]">
                <span v-if="incidentsOpen" class="font-medium text-[var(--danger)]">{{ incidentsOpen }} still open</span><template v-if="incidentsOpen && recovery">, </template>{{ recovery }}<template v-if="!incidentsOpen && !recovery">None in this period</template>
            </p>
        </Carte>
    </div>
</template>
