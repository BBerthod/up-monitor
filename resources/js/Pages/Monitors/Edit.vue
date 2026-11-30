<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, Icone, Interrupteur } from '../../../theme/src/vue'
import { ref } from 'vue'
import BackLink from '@/Components/BackLink.vue'
import ChoiceCard from '@/Components/ChoiceCard.vue'
import PageHeader from '@/Components/PageHeader.vue'

const props = defineProps<{
    monitor: any
    notificationChannels: Array<{ id: number; name: string; type: string }>
}>()

const form = useForm({
    name: props.monitor.name,
    type: props.monitor.type || 'http',
    url: props.monitor.url,
    method: props.monitor.method,
    expected_status_code: props.monitor.expected_status_code,
    keyword: props.monitor.keyword || '',
    follow_redirects: props.monitor.follow_redirects ?? true,
    redirect_location_keyword: props.monitor.redirect_location_keyword ?? '',
    request_headers: Object.entries(props.monitor.request_headers || {}).map(([key, value]) => ({ key, value: String(value) })) as Array<{ key: string; value: string }>,
    port: props.monitor.port,
    dns_record_type: props.monitor.dns_record_type || 'A',
    dns_expected_value: props.monitor.dns_expected_value || '',
    interval: props.monitor.interval,
    warning_threshold_ms: props.monitor.warning_threshold_ms,
    critical_threshold_ms: props.monitor.critical_threshold_ms,
    alert_after_failures: props.monitor.alert_after_failures ?? 3,
    notification_channels: [...(props.monitor.notification_channel_ids || [])],
})

// Custom request headers section visibility (open by default when already set)
const showRequestHeaders = ref(form.request_headers.length > 0)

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

    form.put(route('monitors.update', props.monitor.id))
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

const typeLabels: Record<string, string> = {
    http: 'HTTP(S)',
    ping: 'Ping (ICMP)',
    port: 'TCP Port',
    dns: 'DNS Record',
}

const urlLabel = () => form.type === 'http' ? 'URL' : 'Host / Domain'
</script>

<template>
    <Head :title="'Edit ' + monitor.name" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('monitors.index')" label="Back to Monitors" />
        <PageHeader title="Edit Monitor" :description="`Update settings for ${monitor.name}.`" />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <!-- Monitor Type (read-only badge) -->
            <div>
                <label class="block text-sm font-medium text-white mb-2">Monitor Type</label>
                <span class="inline-flex items-center px-3 py-1.5 rounded-lg text-sm font-medium bg-emerald-500/20 text-[var(--succes)] border border-emerald-500/30">
                    {{ typeLabels[form.type] || form.type }}
                </span>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Name</label>
                <input v-model="form.name" type="text" class="form-input w-full" required />
                <p v-if="form.errors.name" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.name }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">{{ urlLabel() }}</label>
                <input v-model="form.url" :type="form.type === 'http' ? 'url' : 'text'" class="form-input w-full" required />
                <p v-if="form.errors.url" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.url }}</p>
            </div>

            <!-- HTTP-specific fields -->
            <template v-if="form.type === 'http'">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-white mb-2">Method</label>
                        <select v-model="form.method" class="form-input w-full">
                            <option value="GET">GET</option><option value="POST">POST</option><option value="HEAD">HEAD</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-white mb-2">Expected Status</label>
                        <input v-model.number="form.expected_status_code" type="number" class="form-input w-full" />
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-white mb-2">Keyword <span class="text-slate-500 font-normal">(optional)</span></label>
                    <input v-model="form.keyword" type="text" class="form-input w-full" placeholder="e.g. Welcome" />
                    <p class="text-xs text-slate-500 mt-1">Check response body for this string</p>
                </div>

                <div>
                    <Interrupteur
                        v-model="form.follow_redirects"
                        libelle="Follow redirects"
                        aide="Disable to verify a 3xx response directly (e.g. affiliate redirect guard on /go/)."
                    />
                    <p v-if="form.errors.follow_redirects" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.follow_redirects }}</p>
                </div>

                <!-- Custom Request Headers -->
                <div>
                    <button
                        type="button"
                        @click="showRequestHeaders = !showRequestHeaders"
                        class="flex items-center gap-2 text-sm text-slate-400 hover:text-white transition-colors max-sm:min-h-11"
                    >
                        <Icone nom="chevron-droite" taille="sm" :class="['transition-transform', showRequestHeaders ? 'rotate-90' : '']" />
                        Custom request headers
                        <span v-if="form.request_headers.length > 0" class="text-xs text-[var(--succes)]">({{ form.request_headers.length }})</span>
                    </button>

                    <div v-if="showRequestHeaders" class="mt-3 space-y-3">
                        <p class="text-xs text-slate-500">e.g. Referer for affiliate redirect guards (max 10). Host, Content-Length and Authorization cannot be overridden.</p>

                        <div v-for="(header, index) in form.request_headers" :key="index" class="flex gap-2 items-start">
                            <input
                                v-model="header.key"
                                type="text"
                                class="form-input flex-1"
                                placeholder="Header name"
                            />
                            <input
                                v-model="header.value"
                                type="text"
                                class="form-input flex-1"
                                placeholder="Value"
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

                        <p v-if="form.errors['request_headers']" class="text-sm text-[var(--danger)]">{{ form.errors['request_headers'] }}</p>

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

                <div v-if="!form.follow_redirects">
                    <label class="block text-sm font-medium text-white mb-2">Redirect location keyword <span class="text-slate-500 font-normal">(optional)</span></label>
                    <input v-model="form.redirect_location_keyword" type="text" class="form-input w-full" placeholder="e.g. amazon.fr/dp/" />
                    <p class="text-xs text-slate-500 mt-1">When redirect following is disabled and the response is 3xx, the Location header must contain this string.</p>
                    <p v-if="form.errors.redirect_location_keyword" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.redirect_location_keyword }}</p>
                </div>
            </template>

            <!-- Port-specific fields -->
            <template v-if="form.type === 'port'">
                <div>
                    <label for="monitor-port" class="block text-sm font-medium text-white mb-2">Port</label>
                    <div class="flex gap-3">
                        <div class="min-w-0 flex-1">
                            <input id="monitor-port" v-model.number="form.port" type="number" min="1" max="65535" class="form-input" required />
                        </div>
                        <div class="w-48 shrink-0">
                            <select @change="form.port = Number(($event.target as HTMLSelectElement).value)" class="form-input" aria-label="Port presets">
                                <option value="">Presets...</option>
                                <option v-for="p in portPresets" :key="p.value" :value="p.value">{{ p.label }}</option>
                            </select>
                        </div>
                    </div>
                    <p v-if="form.errors.port" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.port }}</p>
                </div>
            </template>

            <!-- DNS-specific fields -->
            <template v-if="form.type === 'dns'">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-white mb-2">Record Type</label>
                        <select v-model="form.dns_record_type" class="form-input w-full">
                            <option v-for="t in dnsRecordTypes" :key="t" :value="t">{{ t }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-white mb-2">Expected Value</label>
                        <input v-model="form.dns_expected_value" type="text" class="form-input w-full" required />
                    </div>
                </div>
            </template>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Check Interval</label>
                <select v-model.number="form.interval" class="form-input w-full">
                    <option v-for="v in [1,2,3,5,10,15,30,60]" :key="v" :value="v">Every {{ v }} minute{{ v > 1 ? 's' : '' }}</option>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-white mb-2">Warning Threshold <span class="text-slate-500 font-normal">(ms)</span></label>
                    <input v-model.number="form.warning_threshold_ms" type="number" class="form-input w-full" placeholder="e.g. 1000" />
                </div>
                <div>
                    <label class="block text-sm font-medium text-white mb-2">Critical Threshold <span class="text-slate-500 font-normal">(ms)</span></label>
                    <input v-model.number="form.critical_threshold_ms" type="number" class="form-input w-full" placeholder="e.g. 3000" />
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Alert after <span class="text-slate-500 font-normal">consecutive failures</span></label>
                <input v-model.number="form.alert_after_failures" type="number" min="1" max="10" class="form-input w-full" />
                <p class="text-xs text-slate-500 mt-1">Number of consecutive failures before a notification is sent. The incident is always recorded from the first failure.</p>
                <p v-if="form.errors.alert_after_failures" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.alert_after_failures }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-3">Notification Channels</label>
                <div v-if="notificationChannels.length > 0" class="space-y-2">
                    <ChoiceCard v-for="ch in notificationChannels" :key="ch.id" indicator :checked="form.notification_channels.includes(ch.id)" class="flex w-full items-center gap-3 text-left" @click="toggleChannel(ch.id)">
                        <span class="flex-1"><span class="block text-white text-sm font-medium">{{ ch.name }}</span><span class="block text-slate-500 text-xs uppercase">{{ ch.type }}</span></span>
                    </ChoiceCard>
                </div>
                <p v-else class="text-slate-500 text-sm py-4 text-center bg-white/5 rounded-lg">No notification channels available</p>
            </div>

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Updating...' : 'Update Monitor' }}
            </Bouton>
        </form>
    </div>
</template>
