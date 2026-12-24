<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampTexte, EtatVide, Icone, Interrupteur, ListeDeroulante } from '../../../theme/src/vue'
import { nextTick, ref } from 'vue'
import BackLink from '@/Components/BackLink.vue'
import ChoiceCard from '@/Components/ChoiceCard.vue'
import PageHeader from '@/Components/PageHeader.vue'

const props = defineProps<{
    notificationChannels: Array<{ id: number; name: string; type: string }>
}>()

const form = useForm({
    name: '',
    type: 'http',
    url: '',
    method: 'GET',
    expected_status_code: 200,
    keyword: '',
    follow_redirects: true,
    redirect_location_keyword: '',
    request_headers: [] as Array<{ key: string; value: string }>,
    port: null as number | null,
    dns_record_type: 'A',
    dns_expected_value: '',
    interval: 1,
    warning_threshold_ms: null as number | null,
    critical_threshold_ms: null as number | null,
    alert_after_failures: 3,
    notification_channels: [] as number[],
})

// Custom request headers section visibility
const showRequestHeaders = ref(false)

const addRequestHeader = () => {
    if (form.request_headers.length < 10) {
        form.request_headers.push({ key: '', value: '' })
    }
}

const removeRequestHeader = (index: number) => {
    form.request_headers.splice(index, 1)
}

const submit = () => {
    const headersObject: Record<string, string> = {}
    form.request_headers.forEach(h => {
        if (h.key.trim()) {
            headersObject[h.key.trim()] = h.value
        }
    })

    form.transform(data => ({
        ...data,
        request_headers: Object.keys(headersObject).length > 0 ? headersObject : null,
    }))

    form.post(route('monitors.store'))
}

const toggleChannel = (id: number) => {
    const i = form.notification_channels.indexOf(id)
    i === -1 ? form.notification_channels.push(id) : form.notification_channels.splice(i, 1)
}

const portPresets = [
    { label: 'HTTP (80)', value: 80 },
    { label: 'HTTPS (443)', value: 443 },
    { label: 'SSH (22)', value: 22 },
    { label: 'FTP (21)', value: 21 },
    { label: 'SMTP (25)', value: 25 },
    { label: 'SMTP (587)', value: 587 },
    { label: 'MySQL (3306)', value: 3306 },
    { label: 'PostgreSQL (5432)', value: 5432 },
    { label: 'Redis (6379)', value: 6379 },
]

const dnsRecordTypes = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SOA', 'SRV']
const dnsRecordOptions = dnsRecordTypes.map(t => ({ valeur: t, libelle: t }))
const methodOptions = ['GET', 'POST', 'HEAD'].map(m => ({ valeur: m, libelle: m }))

const typeLabels: Record<string, { label: string; description: string }> = {
    http: { label: 'HTTP(S)', description: 'Monitor website availability and response' },
    ping: { label: 'Ping (ICMP)', description: 'Check if a host is reachable' },
    port: { label: 'TCP Port', description: 'Verify a service is listening on a port' },
    dns: { label: 'DNS Record', description: 'Validate DNS record values' },
}

const typeKeys = Object.keys(typeLabels)
const typeGroup = ref<HTMLElement | null>(null)

// Roving tabindex: only the checked card (or the first, if none matches) is a tab stop.
const typeTabindex = (key: string) => (typeKeys.includes(form.type) ? form.type === key : key === typeKeys[0]) ? 0 : -1

// Radio group keyboard: arrows move focus and selection together, wrapping at the ends.
function onTypeKeydown(e: KeyboardEvent) {
    const step = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0
    if (step === 0) return
    e.preventDefault()
    const current = Math.max(typeKeys.indexOf(form.type), 0)
    form.type = typeKeys[(current + step + typeKeys.length) % typeKeys.length]
    nextTick(() => typeGroup.value?.querySelector<HTMLElement>('[tabindex="0"]')?.focus())
}

const urlPlaceholder = () => {
    switch (form.type) {
        case 'ping': return '192.168.1.1 or example.com'
        case 'port': return 'example.com'
        case 'dns': return 'example.com'
        default: return 'https://example.com'
    }
}

const urlLabel = () => form.type === 'http' ? 'URL' : 'Host / Domain'
</script>

<template>
    <Head title="Create Monitor" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('monitors.index')" label="Back to Monitors" />
        <PageHeader title="Create Monitor" description="Set up a new uptime monitor for your service." />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <!-- Monitor Type -->
            <div class="rk-champ">
                <p class="rk-champ-libelle">Monitor Type</p>
                <div ref="typeGroup" class="grid grid-cols-2 gap-3" role="radiogroup" aria-label="Monitor Type" @keydown="onTypeKeydown">
                    <ChoiceCard v-for="(info, key) in typeLabels" :key="key" role="radio" :checked="form.type === key" :tabindex="typeTabindex(key)" class="text-center" @click="form.type = key">
                        <span class="block text-[var(--texte)] text-sm font-medium">{{ info.label }}</span>
                        <span class="block text-[var(--doux)] text-xs mt-0.5">{{ info.description }}</span>
                    </ChoiceCard>
                </div>
                <p v-if="form.errors.type" class="rk-champ-erreur">{{ form.errors.type }}</p>
            </div>

            <ChampTexte v-model="form.name" libelle="Name" type="text" placeholder="My Website" required :erreur="form.errors.name" />

            <ChampTexte v-model="form.url" :libelle="urlLabel()" :type="form.type === 'http' ? 'url' : 'text'" :placeholder="urlPlaceholder()" required :erreur="form.errors.url" />

            <!-- HTTP-specific fields -->
            <template v-if="form.type === 'http'">
                <!-- Number fields stay native: their model is a number (v-model.number, null when empty), ChampTexte's is a string. -->
                <div class="grid grid-cols-2 gap-4">
                    <ListeDeroulante v-model="form.method" libelle="Method" :options="methodOptions" />
                    <div class="rk-champ">
                        <label for="monitor-expected-status-code" class="rk-champ-libelle">Expected Status</label>
                        <input id="monitor-expected-status-code" v-model.number="form.expected_status_code" type="number" class="rk-saisie" />
                    </div>
                </div>

                <ChampTexte v-model="form.keyword" libelle="Keyword" facultatif libelle-facultatif="(optional)" type="text" placeholder="e.g. Welcome" aide="Check response body for this string" />

                <div>
                    <Interrupteur
                        v-model="form.follow_redirects"
                        libelle="Follow redirects"
                        aide="Disable to verify a 3xx response directly (e.g. affiliate redirect guard on /go/)."
                    />
                    <p v-if="form.errors.follow_redirects" class="rk-champ-erreur">{{ form.errors.follow_redirects }}</p>
                </div>

                <!-- Custom Request Headers -->
                <div>
                    <button
                        type="button"
                        @click="showRequestHeaders = !showRequestHeaders"
                        class="flex items-center gap-2 text-sm text-[var(--doux)] hover:text-[var(--texte)] transition-colors max-sm:min-h-11"
                    >
                        <Icone nom="chevron-droite" taille="sm" :class="['transition-transform', showRequestHeaders ? 'rotate-90' : '']" />
                        Custom request headers
                        <span v-if="form.request_headers.length > 0" class="text-xs text-[var(--succes)]">({{ form.request_headers.length }})</span>
                    </button>

                    <div v-if="showRequestHeaders" class="mt-3 space-y-3">
                        <p class="rk-champ-aide">e.g. Referer for affiliate redirect guards (max 10). Host, Content-Length and Authorization cannot be overridden.</p>

                        <div v-for="(header, index) in form.request_headers" :key="index" class="flex gap-2 items-start">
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
                                @click="removeRequestHeader(index)"
                            >
                                <template #icone-avant>
                                    <Icone nom="fermer" taille="sm" />
                                </template>
                            </Bouton>
                        </div>

                        <p v-if="form.errors['request_headers']" class="rk-champ-erreur">{{ form.errors['request_headers'] }}</p>

                        <Bouton
                            v-if="form.request_headers.length < 10"
                            variante="discret"
                            taille="petit"
                            @click="addRequestHeader"
                        >
                            <template #icone-avant>
                                <Icone nom="ajouter" taille="sm" />
                            </template>
                            Add Header
                        </Bouton>
                    </div>
                </div>

                <ChampTexte
                    v-if="!form.follow_redirects"
                    v-model="form.redirect_location_keyword"
                    libelle="Redirect location keyword"
                    facultatif
                    libelle-facultatif="(optional)"
                    type="text"
                    placeholder="e.g. amazon.fr/dp/"
                    aide="When redirect following is disabled and the response is 3xx, the Location header must contain this string."
                    :erreur="form.errors.redirect_location_keyword"
                />
            </template>

            <!-- Port-specific fields -->
            <template v-if="form.type === 'port'">
                <div class="rk-champ">
                    <label for="monitor-port" class="rk-champ-libelle">Port</label>
                    <div class="flex gap-3">
                        <div class="min-w-0 flex-1">
                            <input id="monitor-port" v-model.number="form.port" type="number" min="1" max="65535" class="rk-saisie" placeholder="443" required />
                        </div>
                        <div class="w-48 shrink-0 rk-saisie-selection">
                            <select @change="form.port = Number(($event.target as HTMLSelectElement).value)" class="rk-saisie" aria-label="Port presets">
                                <option value="">Presets...</option>
                                <option v-for="p in portPresets" :key="p.value" :value="p.value">{{ p.label }}</option>
                            </select>
                        </div>
                    </div>
                    <p v-if="form.errors.port" class="rk-champ-erreur">{{ form.errors.port }}</p>
                </div>
            </template>

            <!-- DNS-specific fields -->
            <template v-if="form.type === 'dns'">
                <div class="grid grid-cols-2 gap-4">
                    <ListeDeroulante v-model="form.dns_record_type" libelle="Record Type" :options="dnsRecordOptions" :erreur="form.errors.dns_record_type" />
                    <ChampTexte v-model="form.dns_expected_value" libelle="Expected Value" type="text" placeholder="93.184.216.34" required :erreur="form.errors.dns_expected_value" />
                </div>
            </template>

            <div class="rk-champ">
                <label for="monitor-interval" class="rk-champ-libelle">Check Interval</label>
                <div class="rk-saisie-selection"><select id="monitor-interval" v-model.number="form.interval" class="rk-saisie">
                    <option v-for="v in [1,2,3,5,10,15,30,60]" :key="v" :value="v">Every {{ v }} minute{{ v > 1 ? 's' : '' }}</option>
                </select></div>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div class="rk-champ">
                    <label for="monitor-warning-threshold-ms" class="rk-champ-libelle">Warning Threshold (ms)</label>
                    <input id="monitor-warning-threshold-ms" v-model.number="form.warning_threshold_ms" type="number" class="rk-saisie" placeholder="e.g. 1000" />
                </div>
                <div class="rk-champ">
                    <label for="monitor-critical-threshold-ms" class="rk-champ-libelle">Critical Threshold (ms)</label>
                    <input id="monitor-critical-threshold-ms" v-model.number="form.critical_threshold_ms" type="number" class="rk-saisie" placeholder="e.g. 3000" />
                </div>
            </div>

            <div class="rk-champ">
                <label for="monitor-alert-after-failures" class="rk-champ-libelle">Alert after consecutive failures</label>
                <input id="monitor-alert-after-failures" v-model.number="form.alert_after_failures" type="number" min="1" max="10" class="rk-saisie" />
                <p class="rk-champ-aide">Number of consecutive failures before a notification is sent. The incident is always recorded from the first failure.</p>
                <p v-if="form.errors.alert_after_failures" class="rk-champ-erreur">{{ form.errors.alert_after_failures }}</p>
            </div>

            <div class="rk-champ">
                <p class="rk-champ-libelle">Notification Channels</p>
                <div v-if="notificationChannels.length > 0" class="space-y-2">
                    <ChoiceCard v-for="ch in notificationChannels" :key="ch.id" indicator :checked="form.notification_channels.includes(ch.id)" class="flex w-full items-center gap-3 text-left" @click="toggleChannel(ch.id)">
                        <span class="flex-1"><span class="block text-[var(--texte)] text-sm font-medium">{{ ch.name }}</span><span class="block text-[var(--doux)] text-xs">{{ ch.type }}</span></span>
                    </ChoiceCard>
                </div>
                <EtatVide v-else titre="No notification channels available" texte="Add a channel to get alerted when this monitor goes down.">
                    <template #action>
                        <Bouton :href="route('channels.create')">Add a channel</Bouton>
                    </template>
                </EtatVide>
            </div>

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Creating...' : 'Create Monitor' }}
            </Bouton>
        </form>
    </div>
</template>
