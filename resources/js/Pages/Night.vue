<script setup lang="ts">
// One answer and one gesture, for someone woken at 3 in the morning: how many monitors are down,
// where to start, and whether the rest can wait. The words are decided in lib/nightView.ts.
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../theme/src/vue'
import NightLayout from '@/Layouts/NightLayout.vue'
import { useNightBoard } from '@/Composables/useNightBoard'
import { formatDuration } from '@/lib/format'
import { acknowledgeNote, atTime, clockTime, nightSummary, type NightBoard, type NightOutage, type NightTone } from '@/lib/nightView'

defineOptions({ layout: NightLayout })

const props = defineProps<{ board: NightBoard }>()

const { board: live, now, lost, signedOut, busy, failed, acknowledge } = useNightBoard(props.board)
watch(() => props.board, (next) => { live.value = next })

const summary = computed(() => nightSummary(live.value, lost.value, now.value))
const first = computed<NightOutage | null>(() => live.value.outages[0] ?? null)
const others = computed(() => live.value.outages.slice(1))
const hidden = computed(() => live.value.monitors.down - live.value.outages.length)
const note = computed(() => acknowledgeNote(first.value?.alert ?? null, now.value))

// The button goes away once it has done its work: the focus moves to the sentence that says so.
const noteEl = ref<HTMLElement | null>(null)
async function takeCharge(alertId: number) {
    await acknowledge(alertId)
    await nextTick()
    if (first.value?.alert?.acknowledged_at) noteEl.value?.focus()
}

const HEADLINE_CLASS: Record<NightTone, string> = {
    danger: 'text-[var(--danger)]',
    warning: 'text-[var(--alerte)]',
    ok: 'text-[var(--succes)]',
    neutral: 'text-[var(--texte)]',
}

const age = (since: string | null) => (since ? formatDuration((now.value - new Date(since).getTime()) / 1000) : '')
const reason = (outage: NightOutage) => {
    if (!outage.since) return 'Down at the last check, no incident opened yet'
    return `${outage.cause ? `${outage.cause}, down` : 'Down'} for ${age(outage.since)}`
}
const outageHref = (outage: NightOutage) =>
    outage.incident_id ? `/incidents?site=all&incident=${outage.incident_id}` : `/monitors/${outage.monitor_id}`
</script>

<template>
    <Head :title="summary.headline" />

    <main class="mx-auto my-auto w-full max-w-[41.25rem] px-5 py-6 sm:px-8 sm:py-10">
        <div class="flex min-h-11 items-center justify-between gap-4 text-[var(--doux)]">
            <time class="tabular-nums" data-testid="night-clock">{{ clockTime(now) }}</time>
            <Link href="/dashboard" class="-mr-3 inline-flex min-h-11 items-center rounded-full px-3 hover:text-[var(--texte)]">Leave the night view</Link>
        </div>

        <div aria-live="polite">
            <p
                v-if="lost"
                class="mt-4 flex items-start gap-3 rounded-carte border border-[var(--etat-avert)] bg-[var(--alerte-fond)] px-4 py-3 text-[var(--alerte)]"
                data-testid="night-lost"
            >
                <Icone nom="alerte" taille="sm" class="mt-1 shrink-0" />
                <span v-if="signedOut">
                    You are signed out. This is what Up knew {{ atTime(live.generated_at, now) }}.
                    <a href="/night" class="underline underline-offset-4">Sign in again</a>
                </span>
                <span v-else>Connection lost. This is what Up knew {{ atTime(live.generated_at, now) }}. Trying again.</span>
            </p>
        </div>

        <div class="mt-8 sm:mt-10" aria-live="polite">
            <h1
                class="text-[clamp(3.5rem,20vw,8rem)] font-medium leading-[.95] tracking-[-.04em] [text-wrap:balance]"
                :class="HEADLINE_CLASS[summary.tone]"
                data-testid="night-headline"
            >{{ summary.headline }}</h1>
            <div class="mt-5 space-y-1 text-lg leading-snug text-[var(--doux)]" data-testid="night-summary">
                <p v-for="line in summary.lines" :key="line">{{ line }}</p>
            </div>
        </div>

        <section v-if="first" class="mt-8 border-t border-[var(--bord)] pt-6 sm:mt-10" aria-labelledby="start-here">
            <p class="text-sm text-[var(--doux)]">{{ others.length ? 'Start here' : 'What is down' }}</p>
            <h2 id="start-here" class="mt-1 text-2xl font-medium leading-tight [overflow-wrap:anywhere] sm:text-3xl">{{ first.name }}</h2>
            <p class="mt-1.5 text-lg leading-snug text-[var(--doux)]">{{ reason(first) }}</p>

            <div class="mt-5 flex flex-wrap gap-2.5">
                <Bouton class="night-action" variante="primaire" :href="outageHref(first)">{{ first.incident_id ? 'Open the incident' : 'Open the monitor' }}</Bouton>
                <Bouton
                    v-if="first.alert && !first.alert.acknowledged_at"
                    class="night-action"
                    :charge="busy"
                    aria-describedby="ack-note"
                    @click="takeCharge(first.alert.id)"
                >I’m on it</Bouton>
            </div>
            <div aria-live="polite">
                <p v-if="failed && !first.alert?.acknowledged_at" class="mt-3 text-sm text-[var(--danger)]">That did not go through. Try again.</p>
                <p v-if="note" id="ack-note" ref="noteEl" tabindex="-1" class="mt-3 text-sm text-[var(--doux)] outline-none" data-testid="night-ack-note">{{ note }}</p>
            </div>
        </section>

        <ul v-if="others.length" class="mt-8 border-t border-[var(--bord)] text-lg leading-snug" aria-label="Also down" data-testid="night-others">
            <li v-for="outage in others" :key="outage.monitor_id" class="border-b border-[var(--bord)] last:border-b-0">
                <Link :href="outageHref(outage)" class="flex min-h-14 items-center justify-between gap-4 py-3 hover:underline underline-offset-4">
                    <span class="min-w-0 [overflow-wrap:anywhere]">{{ outage.name }}</span>
                    <span class="shrink-0 text-right">
                        <span class="block tabular-nums text-[var(--danger)]"><template v-if="outage.since"><span class="sr-only">down for </span>{{ age(outage.since) }}</template><template v-else>down</template></span>
                        <span v-if="outage.alert?.acknowledged_at" class="block text-sm text-[var(--doux)]">someone is on it</span>
                    </span>
                </Link>
            </li>
            <li v-if="hidden > 0">
                <Link href="/incidents?site=all&status=active" class="flex min-h-14 items-center text-[var(--doux)] hover:text-[var(--texte)] hover:underline underline-offset-4">{{ hidden }} more down</Link>
            </li>
        </ul>

        <section v-if="live.alerts.critical > 0" class="border-t border-[var(--bord)] pt-6" :class="{ 'mt-8': !others.length }" aria-labelledby="other-alerts">
            <h2 id="other-alerts" class="text-sm font-normal text-[var(--doux)]">{{ first ? 'Also critical' : 'Start here' }}</h2>
            <ul class="mt-2 space-y-2">
                <li v-for="item in live.alerts.items" :key="item.id" class="[overflow-wrap:anywhere]" :class="{ 'text-xl sm:text-2xl': !first && item === live.alerts.items[0] }">{{ item.title }}</li>
            </ul>
            <div class="mt-5 flex">
                <Bouton class="night-action" :variante="first ? 'secondaire' : 'primaire'" href="/inbox?severity=critical">{{ live.alerts.critical === 1 ? 'Open the alert' : `Open the ${live.alerts.critical} alerts` }}</Bouton>
            </div>
        </section>

        <div v-if="live.monitors.total === 0" class="mt-8 flex">
            <Bouton class="night-action" variante="primaire" href="/monitors/create">Add a monitor</Bouton>
        </div>
    </main>
</template>

<style scoped>
/* Two large targets, for a thumb and half-closed eyes. */
.night-action {
    flex: 1 1 10rem;
    min-height: 3.5rem;
    border-radius: 999px;
    font-size: 1.125rem;
}
</style>
