<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampTexte, EtatVide, Icone, Interrupteur, ListeDeroulante } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import ChoiceCard from '@/Components/ChoiceCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { computed, watch } from 'vue'

interface Monitor { id: number; name: string; url: string }

const props = defineProps<{
    monitors: Monitor[]
}>()

const form = useForm({
    name: '',
    slug: '',
    description: '',
    is_active: true,
    theme: 'dark',
    monitors: [] as number[],
})

watch(() => form.name, (name) => {
    form.slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')
})

const toggleMonitor = (id: number) => {
    const i = form.monitors.indexOf(id)
    i === -1 ? form.monitors.push(id) : form.monitors.splice(i, 1)
}

const selectedMonitors = computed(() =>
    form.monitors.map(id => props.monitors.find(m => m.id === id)).filter(Boolean) as Monitor[]
)

const moveUp = (i: number) => { if (i > 0) [form.monitors[i], form.monitors[i - 1]] = [form.monitors[i - 1], form.monitors[i]] }
const moveDown = (i: number) => { if (i < form.monitors.length - 1) [form.monitors[i], form.monitors[i + 1]] = [form.monitors[i + 1], form.monitors[i]] }

const themeOptions = [
    { valeur: 'dark', libelle: 'Dark' },
    { valeur: 'light', libelle: 'Light' },
    { valeur: 'auto', libelle: 'Follow the visitor' },
]

const submit = () => form.post(route('status-pages.store'))
</script>

<template>
    <Head title="Create Status Page" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('status-pages.index')" label="Back to Status Pages" />
        <PageHeader title="Create Status Page" description="Set up a public status page for your users." />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <ChampTexte v-model="form.name" libelle="Name" type="text" placeholder="My Service Status" required :erreur="form.errors.name" />

            <ChampTexte v-model="form.slug" libelle="Slug" type="text" prefixe="/status/" required :erreur="form.errors.slug" />

            <ChampTexte v-model="form.description" libelle="Description" facultatif libelle-facultatif="(optional)" multiligne :rows="2" placeholder="Current status of our services" />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <ListeDeroulante v-model="form.theme" libelle="Theme" :options="themeOptions" />
                <div class="flex items-end pb-1">
                    <Interrupteur v-model="form.is_active" libelle="Active" />
                </div>
            </div>

            <div>
                <label class="block text-xs font-medium text-[var(--doux)] mb-3">Monitors</label>
                <div v-if="monitors.length > 0" class="space-y-2">
                    <ChoiceCard v-for="m in monitors" :key="m.id" indicator :checked="form.monitors.includes(m.id)" class="flex w-full items-center gap-3 text-left" @click="toggleMonitor(m.id)">
                        <span class="flex-1 min-w-0">
                            <span class="block text-[var(--texte)] text-sm font-medium truncate">{{ m.name }}</span>
                            <span class="block text-[var(--doux)] text-xs truncate">{{ m.url }}</span>
                        </span>
                    </ChoiceCard>
                </div>
                <EtatVide v-else titre="No monitors available" texte="Create a monitor first, then come back to add it to this page.">
                    <template #action>
                        <Bouton :href="route('monitors.create')">New Monitor</Bouton>
                    </template>
                </EtatVide>

                <div v-if="selectedMonitors.length > 1" class="mt-4 space-y-1">
                    <p class="text-xs text-[var(--doux)] mb-2">Display order:</p>
                    <div v-for="(m, i) in selectedMonitors" :key="m.id" class="flex items-center gap-2 px-3 py-1.5 rounded-controle bg-[var(--surface-2)] text-sm text-[var(--texte)]">
                        <span class="text-[var(--doux)] font-mono w-4">{{ i + 1 }}.</span>
                        <span class="flex-1 min-w-0 truncate">{{ m.name }}</span>
                        <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" :aria-label="`Move ${m.name} up`" :desactive="i === 0" @click.stop="moveUp(i)">
                            <template #icone-avant><Icone nom="chevron-haut" taille="sm" /></template>
                        </Bouton>
                        <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" :aria-label="`Move ${m.name} down`" :desactive="i === selectedMonitors.length - 1" @click.stop="moveDown(i)">
                            <template #icone-avant><Icone nom="chevron-bas" taille="sm" /></template>
                        </Bouton>
                    </div>
                </div>
            </div>

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Creating...' : 'Create Status Page' }}
            </Bouton>
        </form>
    </div>
</template>
