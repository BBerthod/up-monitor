<script setup lang="ts">
import { Bouton, EtatVide, Icone } from '../../theme/src/vue'
import GlassCard from '@/Components/GlassCard.vue'
import { actionTypeLabel, effortLabel, type ActionPlanData } from '@/lib/actionPlan'
import { TONE_TEXT, severityState } from '@/lib/state'
import { shortenUrls } from '@/lib/urlBreaks'

defineProps<{
    actionPlan: ActionPlanData
}>()
</script>

<template>
    <GlassCard :padding="0">
        <EtatVide
            v-if="actionPlan.actions.length === 0"
            titre="No actions needed"
            texte="Your portfolio is in good shape: no SEO action is pending."
        >
            <template #icone><Icone nom="succes" /></template>
        </EtatVide>

        <ol v-else class="divide-y divide-[var(--bord)]">
            <li
                v-for="(item, index) in actionPlan.actions"
                :key="item.insight_id"
                class="flex gap-3 px-4 py-4 sm:gap-4 sm:px-5"
            >
                <span class="w-6 shrink-0 text-right text-base font-medium leading-snug tabular-nums text-[var(--doux)]">{{ index + 1 }}</span>

                <div class="flex min-w-0 flex-1 flex-col gap-x-8 gap-y-3 lg:flex-row lg:items-center">
                    <div class="min-w-0 flex-1">
                        <p class="text-[15px] font-medium leading-snug text-[var(--texte)] [overflow-wrap:anywhere]" :title="item.action">{{ shortenUrls(item.action) }}</p>
                        <p class="mt-1 text-[13px] leading-snug text-[var(--doux)] [overflow-wrap:anywhere]">
                            <span class="font-medium" :class="TONE_TEXT[severityState(item.severity).tone]">{{ severityState(item.severity).label }}</span>{{ '\u00a0· ' }}{{ item.site }}{{ '\u00a0· ' }}{{ actionTypeLabel(item.type) }}
                        </p>
                    </div>

                    <div class="flex shrink-0 items-end gap-3 sm:gap-6 lg:items-center">
                        <dl class="flex min-w-0 flex-1 gap-4 text-[13px] sm:flex-none sm:gap-6">
                            <div class="w-24">
                                <dt class="text-xs text-[var(--doux)]">Impact</dt>
                                <dd class="mt-0.5 flex items-center gap-2 tabular-nums text-[var(--texte)]">
                                    <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--surface-2)]" aria-hidden="true">
                                        <span class="block h-full rounded-full bg-[var(--doux)]" :style="{ width: `${item.impact}%` }" />
                                    </span>
                                    {{ item.impact }}
                                </dd>
                            </div>
                            <div class="w-24 sm:w-28">
                                <dt class="text-xs text-[var(--doux)]">Effort</dt>
                                <dd class="mt-0.5 text-[var(--texte)]">{{ effortLabel(item.effort) }}</dd>
                            </div>
                        </dl>
                        <Bouton :href="`/insights/${item.insight_id}/fix`" taille="petit" class="ml-auto" :aria-label="`Fix: ${item.action}`">
                            <template #icone-avant>
                                <Icone nom="baguette" taille="sm" />
                            </template>
                            Fix
                        </Bouton>
                    </div>
                </div>
            </li>
        </ol>
    </GlassCard>
</template>
