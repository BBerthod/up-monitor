<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Bouton, ChampTexte, Interrupteur } from '../../../theme/src/vue'
import { keywordPagePath, type SeoBrief } from '@/Types/keywordSeo'

const props = defineProps<{ siteId: number; brief: SeoBrief | null; canUpdate: boolean }>()
const editing = ref(false)
const section = ref<HTMLElement | null>(null)
function focus(selector: string) {
    nextTick(() => section.value?.querySelector<HTMLElement>(selector)?.focus())
}
const briefValues = () => ({
    audience: props.brief?.audience ?? '',
    money_pages: (props.brief?.money_pages ?? []).map(p => ({ url: p.url, note: p.note ?? '' })),
    focus_topics: [...(props.brief?.focus_topics ?? [])],
    known_competitors: (props.brief?.known_competitors ?? []).map(c => ({ domain: c.domain, note: c.note ?? '' })),
    notes_markdown: props.brief?.notes_markdown ?? '',
    business_name: props.brief?.business_name ?? '',
    brand_terms: [...(props.brief?.brand_terms ?? [])],
    keyword_seeding: props.brief?.keyword_seeding ?? true,
})
const form = useForm(briefValues())
function edit() {
    form.defaults(briefValues())
    form.reset()
    form.clearErrors()
    editing.value = true
    focus('input, textarea')
}
function cancel() {
    form.reset()
    form.clearErrors()
    editing.value = false
    focus('button')
}
const safeUrl = (value: string) => /^https?:\/\//i.test(value) ? value : undefined
const error = (key: string) => (form.errors as Record<string, string>)[key]
function save() {
    form.put(route('sites.seo-brief.update', props.siteId), { preserveScroll: true, onSuccess: () => { editing.value = false; focus('button') } })
}
</script>

<template>
    <section ref="section" aria-labelledby="seo-brief-title" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="seo-brief-title" class="m-0 text-base font-medium">SEO brief</h2>
            <Bouton v-if="canUpdate && !editing" @click="edit">Edit</Bouton>
        </div>
        <p v-if="form.recentlySuccessful && !editing" role="status">SEO brief saved.</p>
        <dl v-if="!editing" class="seo-summary grid min-w-0 gap-4 sm:grid-cols-2">
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Business name</dt><dd class="break-words">{{ brief?.business_name || 'No business name defined.' }}</dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Brand terms</dt><dd><ul v-if="brief?.brand_terms?.length" class="list-inside list-disc break-words"><li v-for="(term, i) in brief.brand_terms" :key="i">{{ term }}</li></ul><p v-else>No brand terms defined.</p></dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Search Console queries</dt><dd>{{ (brief?.keyword_seeding ?? true) ? 'Added automatically.' : 'Not added automatically.' }}</dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Audience</dt><dd class="whitespace-pre-wrap break-words">{{ brief?.audience || 'No audience defined.' }}</dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Money pages</dt><dd><ul v-if="brief?.money_pages?.length" class="space-y-2"><li v-for="(page, i) in brief.money_pages" :key="i"><a :href="safeUrl(page.url)" :title="page.url" class="block truncate underline">{{ keywordPagePath(page.url) }}</a><p v-if="page.note" class="break-words">{{ page.note }}</p></li></ul><p v-else>No money pages defined.</p></dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Focus topics</dt><dd><ul v-if="brief?.focus_topics?.length" class="list-inside list-disc break-words"><li v-for="(topic, i) in brief.focus_topics" :key="i">{{ topic }}</li></ul><p v-else>No focus topics defined.</p></dd></div>
            <div class="min-w-0"><dt class="text-[13px] text-[var(--doux)]">Known competitors</dt><dd><ul v-if="brief?.known_competitors?.length" class="space-y-2"><li v-for="(competitor, i) in brief.known_competitors" :key="i" class="break-words">{{ competitor.domain }}<p v-if="competitor.note">{{ competitor.note }}</p></li></ul><p v-else>No competitors defined.</p></dd></div>
            <div class="min-w-0 sm:col-span-2"><dt class="text-[13px] text-[var(--doux)]">Notes</dt><dd class="whitespace-pre-wrap break-words">{{ brief?.notes_markdown || 'No notes yet.' }}</dd></div>
        </dl>
        <form v-else class="space-y-4" @submit.prevent="save">
            <fieldset :disabled="!canUpdate || form.processing" class="min-w-0 space-y-4">
                <ChampTexte v-model="form.business_name" libelle="Business name" :erreur="form.errors.business_name" />
                <fieldset class="min-w-0 space-y-3">
                    <legend class="font-medium">Brand terms</legend>
                    <p v-if="error('brand_terms')" class="text-[var(--danger)]" role="alert">{{ error('brand_terms') }}</p>
                    <div v-for="(_, i) in form.brand_terms" :key="i" class="rk-ligne-repetable">
                        <ChampTexte v-model="form.brand_terms[i]" :libelle="`Brand term ${i + 1}`" :erreur="error(`brand_terms.${i}`)" class="min-w-0 flex-1" />
                        <Bouton :aria-label="`Remove brand term ${i + 1}`" @click="form.brand_terms.splice(i, 1)">Remove</Bouton>
                    </div>
                    <Bouton :desactive="!canUpdate || form.processing || form.brand_terms.length >= 20" @click="form.brand_terms.push('')">Add brand term</Bouton>
                </fieldset>
                <div class="min-w-0">
                    <Interrupteur v-model="form.keyword_seeding" libelle="Add Search Console queries automatically" />
                    <p v-if="error('keyword_seeding')" class="text-[var(--danger)]" role="alert">{{ error('keyword_seeding') }}</p>
                </div>
                <ChampTexte v-model="form.audience" libelle="Audience" multiligne :erreur="form.errors.audience" />
                <fieldset class="min-w-0 space-y-3">
                    <legend class="font-medium">Money pages</legend>
                    <p v-if="error('money_pages')" class="text-[var(--danger)]" role="alert">{{ error('money_pages') }}</p>
                    <div v-for="(page, i) in form.money_pages" :key="i" class="rk-ligne-repetable">
                        <ChampTexte v-model="page.url" :libelle="`Money page URL ${i + 1}`" :erreur="error(`money_pages.${i}.url`) ?? error(`money_pages.${i}`)" />
                        <ChampTexte v-model="page.note" :libelle="`Money page note ${i + 1}`" :erreur="error(`money_pages.${i}.note`)" />
                        <Bouton :aria-label="`Remove money page ${i + 1}`" @click="form.money_pages.splice(i, 1)">Remove</Bouton>
                    </div>
                    <Bouton :desactive="!canUpdate || form.processing || form.money_pages.length >= 100" @click="form.money_pages.push({ url: '', note: '' })">Add money page</Bouton>
                </fieldset>
                <fieldset class="min-w-0 space-y-3">
                    <legend class="font-medium">Focus topics</legend>
                    <p v-if="error('focus_topics')" class="text-[var(--danger)]" role="alert">{{ error('focus_topics') }}</p>
                    <div v-for="(_, i) in form.focus_topics" :key="i" class="rk-ligne-repetable">
                        <ChampTexte v-model="form.focus_topics[i]" :libelle="`Focus topic ${i + 1}`" :erreur="error(`focus_topics.${i}`)" class="min-w-0 flex-1" />
                        <Bouton :aria-label="`Remove focus topic ${i + 1}`" @click="form.focus_topics.splice(i, 1)">Remove</Bouton>
                    </div>
                    <Bouton :desactive="!canUpdate || form.processing || form.focus_topics.length >= 50" @click="form.focus_topics.push('')">Add focus topic</Bouton>
                </fieldset>
                <fieldset class="min-w-0 space-y-3">
                    <legend class="font-medium">Known competitors</legend>
                    <p v-if="error('known_competitors')" class="text-[var(--danger)]" role="alert">{{ error('known_competitors') }}</p>
                    <div v-for="(competitor, i) in form.known_competitors" :key="i" class="rk-ligne-repetable">
                        <ChampTexte v-model="competitor.domain" :libelle="`Competitor domain ${i + 1}`" :erreur="error(`known_competitors.${i}.domain`) ?? error(`known_competitors.${i}`)" />
                        <ChampTexte v-model="competitor.note" :libelle="`Competitor note ${i + 1}`" :erreur="error(`known_competitors.${i}.note`)" />
                        <Bouton :aria-label="`Remove competitor ${i + 1}`" @click="form.known_competitors.splice(i, 1)">Remove</Bouton>
                    </div>
                    <Bouton :desactive="!canUpdate || form.processing || form.known_competitors.length >= 100" @click="form.known_competitors.push({ domain: '', note: '' })">Add competitor</Bouton>
                </fieldset>
                <ChampTexte v-model="form.notes_markdown" libelle="Markdown notes" aide="Plain text, without HTML rendering." multiligne rows="6" :erreur="form.errors.notes_markdown" />
            </fieldset>
            <div class="flex flex-wrap gap-3">
            <Bouton :desactive="form.processing" @click="cancel">Cancel</Bouton>
            <Bouton type="submit" variante="primaire" :charge="form.processing" :desactive="!canUpdate">Save SEO brief</Bouton>
            </div>
            <p v-if="form.hasErrors" role="alert" class="text-[var(--danger)]">Please correct the highlighted fields.</p>
            <p v-if="form.recentlySuccessful" role="status">SEO brief saved.</p>
        </form>
    </section>
</template>
