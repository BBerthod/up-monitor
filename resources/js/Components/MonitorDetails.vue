<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Bouton, Icone } from '../../theme/src/vue'
import CopyButton from '@/Components/CopyButton.vue'
import FunctionalChecks from '@/Components/FunctionalChecks.vue'
import GlassCard from '@/Components/GlassCard.vue'
import LatencyHeatmap from '@/Components/LatencyHeatmap.vue'
import LighthouseHistory from '@/Components/LighthouseHistory.vue'
import LighthouseScores from '@/Components/LighthouseScores.vue'
import PurgeDialog from '@/Components/PurgeDialog.vue'
import ResponseTimeChart from '@/Components/ResponseTimeChart.vue'
import StrikingDistanceList from '@/Components/StrikingDistanceList.vue'
import { readChecks, type CheckColumns } from '@/lib/checkColumns'

/** Lower part of a monitor's page, in a file of its own so that the top of the page does not wait for it. */
const props = defineProps<{
    monitor: { id: number; name: string; type: 'http' | 'ping' | 'port' | 'dns'; badge_secret?: string | null }
    chartData: CheckColumns | Array<any>
    currentPeriod: string
    heatmapData: Record<string, number>
    heatmapDays: number
    lighthouseScore: { performance: number; accessibility: number; best_practices: number; seo: number; lcp: number | null; fcp: number | null; cls: number | null; tbt: number | null; speed_index: number | null; scored_at: string } | null
    lighthouseHistory: Array<any> | null
    strikingDistance: Array<any>
    functionalChecks: Array<any>
}>()

const emit = defineEmits<{ periodChange: [period: string]; shown: [] }>()

onMounted(() => emit('shown'))

const chartPoints = computed(() => readChecks(props.chartData))

const showPurgeChecks = ref(false)
const showPurgeLighthouse = ref(false)

const badgeMarkdown = computed(() => `![Uptime](${window.location.origin}/badge/${props.monitor.badge_secret}.svg)`)
</script>

<template>
    <div>
        <div class="space-y-6">
            <ResponseTimeChart :chart-data="chartPoints" :current-period="currentPeriod" :monitor-id="monitor.id" @period-change="emit('periodChange', $event)">
                <template #actions>
                    <Bouton variante="danger" taille="petit" @click="showPurgeChecks = true">
                        <template #icone-avant>
                            <Icone nom="supprimer" taille="sm" />
                        </template>
                        Purge
                    </Bouton>
                </template>
            </ResponseTimeChart>

            <GlassCard :title="`Latency Heatmap (last ${heatmapDays} days)`">
                <div class="overflow-x-auto">
                    <LatencyHeatmap :data="heatmapData" :days="heatmapDays" />
                </div>
            </GlassCard>

            <GlassCard title="Lighthouse Scores">
                <template #actions>
                    <Bouton variante="danger" taille="petit" @click="showPurgeLighthouse = true">
                        <template #icone-avant>
                            <Icone nom="supprimer" taille="sm" />
                        </template>
                        Purge
                    </Bouton>
                </template>
                <LighthouseScores :scores="lighthouseScore" :monitor-id="monitor.id" :monitor-type="monitor.type" />
            </GlassCard>

            <GlassCard v-if="monitor.type === 'http'">
                <LighthouseHistory :history="lighthouseHistory" :monitor-id="monitor.id" />
            </GlassCard>

            <StrikingDistanceList v-if="monitor.type === 'http'" :opportunities="strikingDistance" />

            <!-- Functional Checks Section -->
            <GlassCard title="Functional Checks">
                <FunctionalChecks :monitor-id="monitor.id" :checks="functionalChecks" />
            </GlassCard>

            <GlassCard v-if="monitor.badge_secret" title="Status Badge">
                <div class="flex flex-wrap items-center gap-4">
                    <img :src="`/badge/${monitor.badge_secret}.svg`" :alt="`${monitor.name} uptime badge`" />
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <code class="rk-defilement-discret min-w-0 flex-1 overflow-x-auto whitespace-nowrap text-sm text-[var(--doux)] font-mono bg-[var(--surface-2)] px-3 py-2 rounded-controle">{{ badgeMarkdown }}</code>
                        <CopyButton :text="badgeMarkdown" />
                    </div>
                </div>
            </GlassCard>
        </div>

        <PurgeDialog
            v-model:show="showPurgeChecks"
            :monitor-id="monitor.id"
            :monitor-name="monitor.name"
            target="checks"
        />
        <PurgeDialog
            v-model:show="showPurgeLighthouse"
            :monitor-id="monitor.id"
            :monitor-name="monitor.name"
            target="lighthouse"
        />
    </div>
</template>
