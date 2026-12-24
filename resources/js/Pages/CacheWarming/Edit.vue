<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { Bouton, ChampTexte, Icone, Interrupteur, ListeDeroulante } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'

const props = defineProps<{
    warmSite: any
    frequencies: Array<{ value: number; label: string }>
    modes: Array<{ value: string; label: string }>
    monitors: Array<{ id: number; name: string; url: string }>
}>()

const form = useForm({
    name: props.warmSite.name,
    domain: props.warmSite.domain,
    mode: props.warmSite.mode,
    sitemap_url: props.warmSite.sitemap_url || '',
    urls: props.warmSite.urls || [''],
    frequency_minutes: props.warmSite.frequency_minutes,
    max_urls: props.warmSite.max_urls,
    timeout_seconds: props.warmSite.timeout_seconds ?? 10,
    custom_headers: props.warmSite.custom_headers
        ? Object.entries(props.warmSite.custom_headers as Record<string, string>).map(([key, value]) => ({ key, value }))
        : [] as Array<{ key: string; value: string }>,
    is_active: props.warmSite.is_active,
    monitor_id: props.warmSite.monitor_id as number | null,
})

// ListeDeroulante models a string: map the numeric frequency and the nullable monitor id onto it.
const frequencyOptions = props.frequencies.map(f => ({ valeur: String(f.value), libelle: f.label }))
const frequencyChoice = computed({
    get: () => String(form.frequency_minutes),
    set: (value: string) => { form.frequency_minutes = Number(value) },
})
const monitorOptions = [
    { valeur: '', libelle: 'None' },
    ...props.monitors.map(m => ({ valeur: String(m.id), libelle: m.name })),
]
const monitorChoice = computed({
    get: () => form.monitor_id === null ? '' : String(form.monitor_id),
    set: (value: string) => { form.monitor_id = value === '' ? null : Number(value) },
})

// Textarea binding for the URLs field (one per line)
const urlText = ref<string>(
    Array.isArray(props.warmSite.urls) ? props.warmSite.urls.join('\n') : ''
)

// Custom headers section visibility — auto-open if headers exist
const showCustomHeaders = ref(form.custom_headers.length > 0)

// Auto-fill sitemap URL when domain changes and mode is sitemap
watch(() => form.domain, (domain) => {
    if (form.mode === 'sitemap' && domain && !form.sitemap_url) {
        const cleaned = domain.replace(/^https?:\/\//, '').replace(/\/$/, '')
        form.sitemap_url = `https://${cleaned}/sitemap.xml`
    }
})

const addHeader = () => {
    if (form.custom_headers.length < 10) {
        form.custom_headers.push({ key: '', value: '' })
    }
}

const removeHeader = (index: number) => {
    form.custom_headers.splice(index, 1)
}

const blockedHeaders = ['host', 'cookie', 'content-length', 'transfer-encoding', 'connection', 'x-forwarded-for', 'x-real-ip', 'origin', 'referer']

const submit = () => {
    if (form.mode === 'urls') {
        form.urls = urlText.value.split('\n').map(u => u.trim()).filter(Boolean)
    }

    const headersObject: Record<string, string> = {}
    form.custom_headers.forEach(h => {
        if (h.key.trim()) {
            headersObject[h.key.trim()] = h.value
        }
    })

    form.transform(data => ({
        ...data,
        custom_headers: Object.keys(headersObject).length > 0 ? headersObject : null,
    }))

    form.put(route('warming.update', props.warmSite.id))
}

const modeInfo: Record<string, { label: string; description: string }> = {
    sitemap: { label: 'Sitemap', description: 'Crawl and warm URLs from your XML sitemap' },
    urls: { label: 'URL List', description: 'Warm a custom list of specific URLs' },
}
</script>

<template>
    <Head title="Edit Warm Site" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('warming.show', warmSite.id)" label="Back to Warm Site" />
        <PageHeader :title="`Edit: ${warmSite.name}`" description="Update your cache warming configuration." />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <!-- Mode selector -->
            <div>
                <p class="rk-champ-libelle mb-2">Warming Mode</p>
                <div class="grid grid-cols-2 gap-3">
                    <div
                        v-for="m in modes"
                        :key="m.value"
                        @click="form.mode = m.value"
                        :class="['p-3 rounded-controle cursor-pointer transition-colors border text-center',
                            form.mode === m.value
                                ? 'bg-accent-fond border-accent-trait'
                                : 'bg-[var(--surface-2)] border-[var(--bord)] hover:border-[var(--bord-champ)]']"
                    >
                        <p class="text-[var(--texte)] text-sm font-medium">{{ modeInfo[m.value]?.label ?? m.label }}</p>
                        <p class="text-[var(--doux)] text-xs mt-0.5">{{ modeInfo[m.value]?.description ?? '' }}</p>
                    </div>
                </div>
                <p v-if="form.errors.mode" class="rk-champ-erreur mt-1">{{ form.errors.mode }}</p>
            </div>

            <!-- Name -->
            <ChampTexte v-model="form.name" libelle="Name" type="text" placeholder="My Website" required :erreur="form.errors.name" />

            <!-- Domain -->
            <ChampTexte v-model="form.domain" libelle="Domain" type="text" placeholder="example.com" required aide="Without protocol prefix, e.g. example.com" :erreur="form.errors.domain" />

            <!-- Link to Monitor (optional) -->
            <ListeDeroulante
                v-model="monitorChoice"
                libelle="Link to Monitor"
                facultatif
                libelle-facultatif="(optional)"
                :options="monitorOptions"
                aide="Associate this warm site with an existing monitor"
                :erreur="form.errors.monitor_id"
            />

            <!-- Sitemap URL (mode=sitemap) -->
            <ChampTexte
                v-if="form.mode === 'sitemap'"
                v-model="form.sitemap_url"
                libelle="Sitemap URL"
                type="url"
                placeholder="https://example.com/sitemap.xml"
                required
                aide="Auto-filled from domain — change if your sitemap is at a custom path"
                :erreur="form.errors.sitemap_url"
            />

            <!-- URLs textarea (mode=urls) -->
            <ChampTexte
                v-if="form.mode === 'urls'"
                v-model="urlText"
                libelle="URLs"
                facultatif
                libelle-facultatif="(one per line)"
                multiligne
                rows="6"
                class="font-mono resize-y"
                placeholder="https://example.com/&#10;https://example.com/about&#10;https://example.com/products"
                aide="Enter one full URL per line"
                :erreur="form.errors.urls"
            />

            <!-- Frequency -->
            <ListeDeroulante v-model="frequencyChoice" libelle="Frequency" :options="frequencyOptions" :erreur="form.errors.frequency_minutes" />

            <!-- Number fields stay native: their model is a number (v-model.number), ChampTexte's is a string. -->
            <!-- Max URLs -->
            <div class="rk-champ">
                <label for="warming-max-urls" class="rk-champ-libelle">Max URLs per run</label>
                <input id="warming-max-urls" v-model.number="form.max_urls" type="number" min="1" max="500" class="rk-saisie" placeholder="50" />
                <p class="rk-champ-aide">Limit how many URLs are warmed per scheduled run</p>
                <p v-if="form.errors.max_urls" class="rk-champ-erreur">{{ form.errors.max_urls }}</p>
            </div>

            <!-- Request Timeout -->
            <div class="rk-champ">
                <label for="warming-timeout-seconds" class="rk-champ-libelle">Request timeout (seconds)</label>
                <input id="warming-timeout-seconds" v-model.number="form.timeout_seconds" type="number" min="5" max="60" class="rk-saisie" placeholder="10" />
                <p class="rk-champ-aide">Max wait per URL before marking it as an error (5–60 s). Increase for sites with slow cold renders.</p>
                <p v-if="form.errors.timeout_seconds" class="rk-champ-erreur">{{ form.errors.timeout_seconds }}</p>
            </div>

            <!-- Custom Headers -->
            <div>
                <button
                    type="button"
                    @click="showCustomHeaders = !showCustomHeaders"
                    class="flex items-center gap-2 text-sm text-[var(--doux)] hover:text-[var(--texte)] transition-colors max-sm:min-h-11"
                >
                    <Icone nom="chevron-droite" taille="sm" :class="['transition-transform', showCustomHeaders ? 'rotate-90' : '']" />
                    Custom Headers
                    <span v-if="form.custom_headers.length > 0" class="text-xs text-[var(--succes)]">({{ form.custom_headers.length }})</span>
                </button>

                <div v-if="showCustomHeaders" class="mt-3 space-y-3">
                    <p class="rk-champ-aide">
                        Add custom HTTP headers sent with each warming request (max 10).
                        The following headers are blocked for security:
                        <span class="font-mono">{{ blockedHeaders.join(', ') }}</span>
                    </p>

                    <div v-for="(header, index) in form.custom_headers" :key="index" class="flex gap-2 items-start">
                        <input
                            v-model="header.key"
                            type="text"
                            class="rk-saisie flex-1"
                            placeholder="Header name"
                            aria-label="Header name"
                        />
                        <input
                            v-model="header.value"
                            type="text"
                            class="rk-saisie flex-1"
                            placeholder="Value"
                            aria-label="Header value"
                        />
                        <Bouton
                            variante="discret"
                            class="shrink-0 max-sm:min-w-11"
                            title="Remove header"
                            aria-label="Remove header"
                            @click="removeHeader(index)"
                        >
                            <template #icone-avant>
                                <Icone nom="fermer" taille="sm" />
                            </template>
                        </Bouton>
                    </div>

                    <p v-if="form.errors['custom_headers']" class="rk-champ-erreur">{{ form.errors['custom_headers'] }}</p>

                    <Bouton
                        v-if="form.custom_headers.length < 10"
                        variante="discret"
                        taille="petit"
                        @click="addHeader"
                    >
                        <template #icone-avant>
                            <Icone nom="ajouter" taille="sm" />
                        </template>
                        Add Header
                    </Bouton>
                </div>
            </div>

            <!-- Active toggle -->
            <Interrupteur v-model="form.is_active" libelle="Active" aide="Enable or pause scheduled warming runs" />

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Saving...' : 'Save Changes' }}
            </Bouton>
        </form>
    </div>
</template>
