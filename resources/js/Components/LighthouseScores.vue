<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { Bouton } from '../../theme/src/vue'
import { formatDate } from '@/lib/format'

const props = defineProps<{
    scores: {
        performance: number
        accessibility: number
        best_practices: number
        seo: number
        scored_at: string
        lcp: number | null
        fcp: number | null
        cls: number | null
        tbt: number | null
        speed_index: number | null
    } | null
    monitorId: number
    monitorType: string
}>()

const auditing = ref(false)
const auditMessage = ref<{ type: 'success' | 'error'; text: string } | null>(null)
const auditTimeout = ref<ReturnType<typeof setTimeout> | null>(null)

watch(() => props.scores?.scored_at, (newVal, oldVal) => {
    if (auditing.value && newVal && newVal !== oldVal) {
        if (auditTimeout.value) clearTimeout(auditTimeout.value)
        auditing.value = false
        auditMessage.value = { type: 'success', text: 'Lighthouse audit completed!' }
        setTimeout(() => { auditMessage.value = null }, 5000)
    }
})
const categories = computed(() => {
    if (!props.scores) return []
    return [
        { label: 'Performance', value: props.scores.performance },
        { label: 'Accessibility', value: props.scores.accessibility },
        { label: 'Best Practices', value: props.scores.best_practices },
        { label: 'SEO', value: props.scores.seo },
    ]
})

const webVitals = computed(() => {
    if (!props.scores) return []
    return [
        { label: 'LCP', value: props.scores.lcp, unit: 'ms', thresholds: { good: 2500, poor: 4000 } },
        { label: 'FCP', value: props.scores.fcp, unit: 'ms', thresholds: { good: 1800, poor: 3000 } },
        { label: 'CLS', value: props.scores.cls, unit: '', thresholds: { good: 0.1, poor: 0.25 } },
        { label: 'TBT', value: props.scores.tbt, unit: 'ms', thresholds: { good: 200, poor: 600 } },
        { label: 'Speed Index', value: props.scores.speed_index, unit: 'ms', thresholds: { good: 3400, poor: 5800 } },
    ]
})

const scoreTone = (v: number): Tone => (v >= 90 ? 'ok' : v >= 50 ? 'avert' : 'erreur')

type Tone = 'ok' | 'avert' | 'erreur'
const vitalTone = (value: number | null, thresholds: { good: number; poor: number }): Tone | null => {
    if (value === null) return null
    if (value < thresholds.good) return 'ok'
    if (value < thresholds.poor) return 'avert'
    return 'erreur'
}
// Decorative state colour (rings, tints) and its text-safe twin.
const toneFill = (tone: Tone | null) => (tone ? `var(--etat-${tone})` : 'var(--faible)')
const toneText = (tone: Tone | null) =>
    ({ ok: 'var(--succes)', avert: 'var(--alerte)', erreur: 'var(--danger)' }[tone ?? 'ok'] ?? 'var(--faible)')

const formatValue = (value: number | null, unit: string) => {
    if (value === null) return '—'
    if (unit === '') return value.toFixed(4)
    return `${Math.round(value)}${unit}`
}

const circumference = 2 * Math.PI * 40
const dashOffset = (v: number) => circumference - (v / 100) * circumference

const runAudit = () => {
    auditing.value = true
    auditMessage.value = null
    if (auditTimeout.value) clearTimeout(auditTimeout.value)
    auditTimeout.value = setTimeout(() => {
        if (auditing.value) {
            auditing.value = false
            auditMessage.value = { type: 'error', text: 'Audit timed out. It may still be running — refresh the page later.' }
            setTimeout(() => { auditMessage.value = null }, 8000)
        }
    }, 120_000)
    router.post(route('monitors.lighthouse', props.monitorId), {}, {
        preserveScroll: true,
        onFinish: () => {
            const flash = (usePage().props as any).flash
            if (flash?.error) {
                if (auditTimeout.value) clearTimeout(auditTimeout.value)
                auditing.value = false
                auditMessage.value = { type: 'error', text: flash.error }
                setTimeout(() => { auditMessage.value = null }, 5000)
            }
        },
    })
}
</script>

<template>
    <div v-if="scores" class="space-y-4">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-6">
            <div v-for="cat in categories" :key="cat.label" class="flex flex-col items-center">
                <div class="relative w-24 h-24">
                    <svg viewBox="0 0 100 100" class="w-full h-full -rotate-90">
                        <circle cx="50" cy="50" r="40" fill="none" stroke="var(--bord)" stroke-width="6" />
                        <circle cx="50" cy="50" r="40" fill="none" :stroke="toneFill(scoreTone(cat.value))" stroke-width="6"
                            stroke-linecap="round"
                            :stroke-dasharray="circumference"
                            :stroke-dashoffset="dashOffset(cat.value)"
                            class="transition-[stroke-dashoffset] duration-700 motion-reduce:transition-none" />
                    </svg>
                    <div class="absolute inset-0 flex items-center justify-center">
                        <span class="text-xl font-bold font-mono" :style="{ color: toneText(scoreTone(cat.value)) }">{{ cat.value }}</span>
                    </div>
                </div>
                <span class="text-sm text-[var(--doux)] mt-2 text-center">{{ cat.label }}</span>
            </div>
        </div>
        <p class="text-xs text-[var(--faible)] text-center">Last audit: {{ formatDate(scores.scored_at) }}</p>

        <div class="pt-4 border-t border-[var(--bord)]">
            <h4 class="text-sm font-medium text-[var(--texte)] mb-3">Core Web Vitals</h4>
            <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3">
                <div v-for="vital in webVitals" :key="vital.label" class="bg-[var(--surface-2)] rounded-lg p-3 flex flex-col items-center">
                    <span class="text-xs text-[var(--doux)] mb-1">{{ vital.label }}</span>
                    <span class="font-mono font-semibold text-sm px-2 py-0.5 rounded"
                        :style="{ backgroundColor: `color-mix(in srgb, ${toneFill(vitalTone(vital.value, vital.thresholds))} 16%, transparent)`, color: vital.value === null ? 'var(--faible)' : toneText(vitalTone(vital.value, vital.thresholds)) }">
                        {{ formatValue(vital.value, vital.unit) }}
                    </span>
                </div>
            </div>
        </div>

        <div v-if="monitorType === 'http'" class="pt-4 space-y-3">
            <div v-if="auditMessage" class="p-3 rounded-lg text-sm text-center transition-colors"
                :class="auditMessage.type === 'success' ? 'bg-[var(--succes-fond)] border border-[var(--etat-ok)]/30 text-[var(--succes)]' : 'bg-[var(--danger-fond)] border border-[var(--etat-erreur)]/30 text-[var(--danger)]'">
                {{ auditMessage.text }}
            </div>
            <div class="flex justify-center">
                <Bouton variante="primaire" :charge="auditing" @click="runAudit">
                    {{ auditing ? 'Running...' : 'Run Audit' }}
                </Bouton>
            </div>
        </div>
    </div>
    <div v-else class="text-center py-8">
        <p class="text-[var(--faible)]">No Lighthouse data yet</p>
        <div v-if="monitorType === 'http'" class="pt-4 space-y-3">
            <div v-if="auditMessage" class="p-3 rounded-lg text-sm text-center transition-colors"
                :class="auditMessage.type === 'success' ? 'bg-[var(--succes-fond)] border border-[var(--etat-ok)]/30 text-[var(--succes)]' : 'bg-[var(--danger-fond)] border border-[var(--etat-erreur)]/30 text-[var(--danger)]'">
                {{ auditMessage.text }}
            </div>
            <div class="flex justify-center">
                <Bouton variante="primaire" :charge="auditing" @click="runAudit">
                    {{ auditing ? 'Running...' : 'Run Audit' }}
                </Bouton>
            </div>
        </div>
    </div>
</template>
