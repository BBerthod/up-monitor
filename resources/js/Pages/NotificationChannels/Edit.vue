<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { computed, watch } from 'vue'

const props = defineProps<{
    channel: { id: number; name: string; type: string; is_active: boolean; settings: Record<string, string | boolean> }
}>()

const form = useForm({
    name: props.channel.name,
    type: props.channel.type,
    settings: { ...props.channel.settings },
    is_active: props.channel.is_active,
})

const types = [
    { value: 'email', label: 'Email' },
    { value: 'discord', label: 'Discord' },
    { value: 'telegram', label: 'Telegram' },
    { value: 'slack', label: 'Slack' },
    { value: 'webhook', label: 'Webhook' },
    { value: 'push', label: 'Push' },
    { value: 'ntfy', label: 'ntfy' },
    { value: 'claude', label: 'Claude' },
]

const settingsFields: Record<string, { key: string; label: string; placeholder: string; sensitive?: boolean; help?: string }[]> = {
    email: [{ key: 'recipients', label: 'Recipients', placeholder: 'user@example.com, other@example.com' }],
    webhook: [{ key: 'url', label: 'Webhook URL', placeholder: 'https://example.com/webhook', sensitive: true }],
    slack: [{ key: 'webhook_url', label: 'Slack Webhook URL', placeholder: 'https://hooks.slack.com/services/...', sensitive: true }],
    discord: [{ key: 'webhook_url', label: 'Discord Webhook URL', placeholder: 'https://discord.com/api/webhooks/...', sensitive: true }],
    telegram: [
        { key: 'bot_token', label: 'Bot Token', placeholder: '123456:ABC-DEF...', sensitive: true },
        { key: 'chat_id', label: 'Chat ID', placeholder: '-1001234567890' },
    ],
    push: [],
    ntfy: [
        { key: 'topic', label: 'Topic', placeholder: 'my-secret-up-alerts' },
        { key: 'server', label: 'Server (optional)', placeholder: 'https://ntfy.sh' },
        { key: 'token', label: 'Access token (optional)', placeholder: 'tk_...', sensitive: true },
    ],
    claude: [
        { key: 'routine_id', label: 'Routine ID', placeholder: 'trig_...' },
        { key: 'token', label: 'API trigger token', placeholder: 'sk-ant-oat01-...', sensitive: true, help: 'Leave empty to keep the current token.' },
        { key: 'max_per_hour', label: 'Max routine runs per hour', placeholder: '6', help: 'Between 1 and 25. Defaults to 6.' },
    ],
}

const currentFields = computed(() => settingsFields[form.type] || [])

// Another type starts from empty settings, so that nothing typed for the old type (a ntfy token,
// for instance) lands in a field of the new one. Going back to the saved type restores its settings.
const savedSettings = { ...props.channel.settings }

watch(() => form.type, (type) => {
    form.settings = type === props.channel.type ? { ...savedSettings } : {}
})

const submit = () => form.put(route('channels.update', props.channel.id))
</script>

<template>
    <Head :title="'Edit ' + channel.name" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('channels.index')" label="Back to Channels" />
        <PageHeader title="Edit Notification Channel" :description="`Update settings for ${channel.name}.`" />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <div>
                <label class="block text-sm font-medium text-white mb-2">Name</label>
                <input v-model="form.name" type="text" class="form-input w-full" required />
                <p v-if="form.errors.name" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.name }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Type</label>
                <div class="grid grid-cols-3 sm:grid-cols-4 gap-2">
                    <button v-for="t in types" :key="t.value" type="button" @click="form.type = t.value"
                        :class="['p-3 rounded-lg border text-center text-sm font-medium transition-colors',
                            form.type === t.value ? 'bg-accent-fond border-accent-trait text-accent' : 'bg-white/5 border-white/10 text-slate-400 hover:bg-white/10']">
                        {{ t.label }}
                    </button>
                </div>
            </div>

            <div v-if="currentFields.length > 0" class="space-y-4">
                <div v-for="field in currentFields" :key="field.key">
                    <label class="block text-sm font-medium text-white mb-2">{{ field.label }}</label>
                    <input v-model="form.settings[field.key]" :type="field.sensitive ? 'password' : 'text'" class="form-input w-full" :placeholder="field.placeholder" />
                    <p v-if="field.help" class="text-sm text-slate-400 mt-1">{{ field.help }}</p>
                    <p v-if="form.errors[`settings.${field.key}`]" class="text-sm text-[var(--danger)] mt-1">{{ form.errors[`settings.${field.key}`] }}</p>
                </div>
            </div>

            <p v-if="form.errors.settings" class="text-sm text-[var(--danger)]">{{ form.errors.settings }}</p>

            <div v-if="form.type === 'ntfy'" class="space-y-2">
                <div class="flex items-center gap-3">
                    <button type="button" @click="form.settings.oncall = !form.settings.oncall"
                        :class="['relative inline-flex h-6 w-11 rounded-full transition-colors', form.settings.oncall ? 'bg-accent-plein' : 'bg-slate-600']">
                        <span :class="['inline-block h-5 w-5 transform rounded-full bg-white shadow transition', form.settings.oncall ? 'translate-x-5' : 'translate-x-0']" />
                    </button>
                    <span class="text-sm text-slate-300">On-call (urgent priority)</span>
                </div>
                <p class="text-sm text-slate-400">
                    Down alerts are sent with ntfy's maximum priority. To make them ring through Do Not Disturb, open the ntfy app on Android,
                    go to the notification settings of the "Max" priority channel and allow it to override Do Not Disturb (one-time setting on the phone).
                </p>
            </div>

            <div v-if="form.type === 'claude'" class="p-4 rounded-lg bg-white/5 border border-white/10 text-slate-400 text-sm">
                Urgent alerts launch a Claude Code routine through its API trigger. The token is stored encrypted and is never shown again.
            </div>

            <div v-if="form.type === 'push'" class="p-4 rounded-lg bg-white/5 border border-white/10 text-slate-400 text-sm">
                Push notifications will be sent to all team members who have enabled them in their browser. Subscribe via Settings to receive push alerts.
            </div>

            <div class="flex items-center gap-3">
                <button type="button" @click="form.is_active = !form.is_active"
                    :class="['relative inline-flex h-6 w-11 rounded-full transition-colors', form.is_active ? 'bg-accent-plein' : 'bg-slate-600']">
                    <span :class="['inline-block h-5 w-5 transform rounded-full bg-white shadow transition', form.is_active ? 'translate-x-5' : 'translate-x-0']" />
                </button>
                <span class="text-sm text-slate-300">Active</span>
            </div>

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Updating...' : 'Update Channel' }}
            </Bouton>
        </form>
    </div>
</template>
