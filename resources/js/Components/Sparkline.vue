<script setup lang="ts">
import { computed } from 'vue'
import { Sparkline as DsSparkline, type Donnee, type Serie } from '../../theme/src/vue/graphiques'
import { CHART_TEXTS } from '@/lib/chartTexts'

const props = defineProps<{
    /** Values ordered oldest→newest; `null` leaves a gap in the line for a missing measure. */
    points: (number | null)[]
    color?: string
    label?: string
    /** Bounds of the value axis, each optional: 0 and 100 for a percentage, so two sparklines compare. */
    minY?: number
    maxY?: number
    /** Name of the series in the accessible summary ("CPU: from 12 % to 40 %, latest 30 %"). Defaults to `label`. */
    name?: string
    /** Formats the values of that summary. */
    formatValue?: (value: number) => string
    /** Accessible name read in place of the summary. */
    ariaLabel?: string
}>()

const HEIGHT = 36

const series = computed<Serie[]>(() => [
    {
        cle: 'v',
        nom: props.name ?? props.label ?? 'Value',
        couleur: props.color ?? 'var(--teinte-or)',
    },
])

const hasValue = computed(() => props.points.some((v) => v !== null && Number.isFinite(v)))

const donnees = computed<Donnee[]>(() =>
    props.points.map((v, i) => ({
        nom: String(i + 1),
        valeurs: { v },
    })),
)
</script>

<template>
    <div class="flex flex-col gap-0.5">
        <span v-if="label" class="text-xs text-text-muted uppercase tracking-wider">{{ label }}</span>
        <!-- One image named by its summary, without a tab stop. -->
        <DsSparkline
            v-if="hasValue"
            :donnees="donnees"
            :series="series"
            :hauteur="HEIGHT"
            :min-y="minY"
            :max-y="maxY"
            :format-valeur="formatValue"
            :libelle="ariaLabel"
            :textes="CHART_TEXTS"
        />
        <svg
            v-else
            :viewBox="`0 0 120 ${HEIGHT}`"
            preserveAspectRatio="none"
            class="w-full"
            :style="{ height: `${HEIGHT}px` }"
            aria-hidden="true"
        >
            <line
                x1="1"
                :y1="HEIGHT / 2"
                x2="119"
                :y2="HEIGHT / 2"
                stroke="var(--bord)"
                stroke-width="1"
                stroke-dasharray="3 3"
            />
        </svg>
    </div>
</template>
