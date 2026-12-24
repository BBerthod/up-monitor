<script setup lang="ts">
// Above the incidents while something is down: what else happened, on one time axis. The sentence
// only states facts the database ties together. The rest of the period stays folded, then drawn
// hollow, so that two marks close to each other are never taken for a link.
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Bouton } from '../../../theme/src/vue'
import { bar, clock, markLeft, ticks, when, type Together, type TogetherRow } from '@/lib/brokeTogether'

const props = defineProps<{ together: Together }>()

const LANES = { sites: 'Outages', containers: 'Containers', deploys: 'Deploys', servers: 'Servers' }

// On a phone the sentence is enough at first: the timeline would push the incidents far down.
const showTimeline = ref(false)
const showLoose = ref(false)
const looseCount = computed(() => props.together.lanes.reduce((sum, lane) => sum + lane.loose.length + lane.loose_more, 0))

const lanes = computed(() =>
    props.together.lanes
        .map((lane) => ({
            key: lane.key,
            rows: showLoose.value ? [...lane.rows, ...lane.loose] : lane.rows,
            more: lane.more + (showLoose.value ? lane.loose_more : 0),
        }))
        .filter((lane) => lane.rows.length > 0),
)
const hasHollow = computed(() => lanes.value.some((lane) => lane.rows.some((row) => !row.linked)))

const step = computed(() => props.together.hours / 6)
const grid = computed(() => ticks(props.together, step.value))
// Half the labels on a narrow screen, where six would touch.
const wide = (label: string) => Number(label.slice(0, 2)) % (step.value * 2) !== 0

const caption = (row: TogetherRow) => [row.detail, when(row, props.together)].filter(Boolean).join(', ')

const spanClass = (lane: string, linked: boolean) => {
    if (!linked) return 'border-dashed border-[var(--bord-champ)]'
    return lane === 'sites' ? 'border-[var(--etat-erreur)] bg-[var(--danger-fond)]' : 'border-[var(--etat-avert)] bg-[var(--alerte-fond)]'
}
const markClass = (lane: string, linked: boolean) => [
    lane === 'deploys' ? 'rounded-[3px]' : 'rounded-full',
    linked
        ? lane === 'deploys' ? 'border-[var(--texte)] bg-[var(--texte)]' : 'border-[var(--etat-erreur)] bg-[var(--etat-erreur)]'
        : 'border-[var(--doux)] bg-[var(--surface)]',
]
</script>

<template>
    <section class="carte p-4 sm:p-5" aria-labelledby="broke-together">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h2 id="broke-together" class="text-base font-medium text-[var(--texte)]">What broke together</h2>
            <span class="text-[13px] text-[var(--doux)]">Last {{ together.hours }} hours</span>
        </div>

        <p
            v-for="(fact, i) in together.facts"
            :key="fact"
            class="mt-2 leading-snug [overflow-wrap:anywhere]"
            :class="together.linked && i === 0 ? 'text-xl text-[var(--texte)]' : together.linked ? 'text-base text-[var(--texte)]' : 'text-base text-[var(--doux)]'"
        >
            {{ fact }}
        </p>
        <p v-if="together.note" class="mt-2 text-sm leading-snug text-[var(--doux)] [overflow-wrap:anywhere]">{{ together.note }}</p>

        <Bouton
            taille="petit"
            class="mt-3 md:hidden"
            aria-controls="broke-together-timeline"
            :aria-expanded="showTimeline"
            @click="showTimeline = !showTimeline"
        >
            {{ showTimeline ? 'Hide the timeline' : 'Show the timeline' }}
        </Bouton>

        <div id="broke-together-timeline" :class="{ 'max-md:hidden': !showTimeline }">
            <div class="mt-4">
                <div
                    v-for="lane in lanes"
                    :key="lane.key"
                    class="border-t border-[var(--bord)] py-2 lg:grid lg:grid-cols-[6.5rem_minmax(0,1fr)] lg:gap-x-4"
                >
                    <h3 class="py-1 text-[13px] leading-5 text-[var(--doux)]">{{ LANES[lane.key] }}</h3>
                    <ul class="min-w-0">
                        <li v-for="row in lane.rows" :key="row.key" class="grid gap-x-4 gap-y-1 py-1 md:grid-cols-[17rem_minmax(0,1fr)] md:items-center">
                            <div class="min-w-0 text-sm leading-snug [overflow-wrap:anywhere]">
                                <Link
                                    :href="row.href"
                                    class="rounded-sm underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--focus)]"
                                    :class="row.linked ? 'font-medium text-[var(--texte)]' : 'text-[var(--doux)]'"
                                >{{ row.label }}</Link>
                                <span class="block text-[13px] text-[var(--doux)]">{{ caption(row) }}<span v-if="!row.linked" class="sr-only">, no known link to an outage</span></span>
                            </div>
                            <div class="relative h-6" aria-hidden="true">
                                <span v-for="tick in grid" :key="tick.left" class="absolute -inset-y-1 w-px bg-[var(--bord)]" :class="{ 'max-md:hidden': wide(tick.label) }" :style="{ left: `${tick.left}%` }" />
                                <span class="absolute inset-x-0 top-1/2 h-px bg-[var(--bord)]" />
                                <span
                                    v-for="(span, i) in row.spans"
                                    :key="`s${i}`"
                                    class="absolute inset-y-0.5 min-w-2 rounded-[6px] border"
                                    :class="[spanClass(lane.key, row.linked), { 'rounded-l-none border-l-0': !span.from, 'rounded-r-none border-r-0': !span.to }]"
                                    :style="bar(span, together)"
                                />
                                <span
                                    v-for="mark in row.marks"
                                    :key="mark.at + mark.label"
                                    class="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 border-2"
                                    :class="markClass(lane.key, row.linked)"
                                    :style="{ left: markLeft(mark.at, together) }"
                                    :title="`${mark.label}, ${clock(mark.at)}`"
                                />
                            </div>
                        </li>
                        <li v-if="lane.more > 0" class="py-1 text-[13px] text-[var(--doux)]">and {{ lane.more }} more</li>
                    </ul>
                </div>

                <div class="border-t border-[var(--bord)] pt-2 lg:pl-[7.5rem]" aria-hidden="true">
                    <div class="relative h-4 text-xs tabular-nums text-[var(--doux)] md:ml-[18rem]">
                        <span v-for="tick in grid" :key="tick.left" class="absolute" :class="[tick.left > 4 ? '-translate-x-1/2' : '', { 'max-md:hidden': wide(tick.label) }]" :style="{ left: `${tick.left}%` }">{{ tick.label }}</span>
                        <span class="absolute right-0">now</span>
                    </div>
                </div>
            </div>

            <p v-if="hasHollow" class="mt-3 text-[13px] leading-snug text-[var(--doux)]">
                Filled: tied to an outage by its site, application or server. Hollow: same period only, or a server shared by too many sites to tell.
            </p>
            <Bouton v-if="looseCount > 0" variante="discret" taille="petit" class="mt-2 -ml-2" :aria-expanded="showLoose" @click="showLoose = !showLoose">
                {{ showLoose ? 'Show only what is linked' : `Show ${looseCount} other ${looseCount === 1 ? 'event' : 'events'} of the same period` }}
            </Bouton>
        </div>
    </section>
</template>
