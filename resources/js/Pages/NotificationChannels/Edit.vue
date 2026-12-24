<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Alerte, Bouton, ChampTexte, Interrupteur } from '../../../theme/src/vue'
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
            <ChampTexte v-model="form.name" libelle="Name" type="text" required :erreur="form.errors.name" />

            <div>
                <label class="rk-champ-libelle block mb-2">Type</label>
                <div class="grid grid-cols-3 sm:grid-cols-4 gap-2">
                    <button v-for="t in types" :key="t.value" type="button" @click="form.type = t.value"
                        :class="['p-3 max-sm:min-h-11 rounded-controle border text-center text-sm font-medium transition-colors',
                            form.type === t.value ? 'bg-accent-fond border-accent-trait text-accent' : 'bg-[var(--surface-2)] border-[var(--bord)] text-[var(--doux)] hover:border-[var(--bord-champ)] hover:text-[var(--texte)]']">
                        {{ t.label }}
                    </button>
                </div>
            </div>

            <div v-if="currentFields.length > 0" class="space-y-4">
                <ChampTexte
                    v-for="field in currentFields"
                    :key="field.key"
                    :model-value="String(form.settings[field.key] ?? '')"
                    :libelle="field.label"
                    :type="field.sensitive ? 'password' : 'text'"
                    :placeholder="field.placeholder"
                    :aide="field.help"
                    :erreur="form.errors[`settings.${field.key}`]"
                    @update:model-value="form.settings[field.key] = $event"
                />
            </div>

            <p v-if="form.errors.settings" class="rk-champ-erreur">{{ form.errors.settings }}</p>

            <Interrupteur
                v-if="form.type === 'ntfy'"
                :model-value="Boolean(form.settings.oncall)"
                libelle="On-call (urgent priority)"
                aide="Down alerts are sent with ntfy's maximum priority. To make them ring through Do Not Disturb, open the ntfy app on Android, go to the notification settings of the &quot;Max&quot; priority channel and allow it to override Do Not Disturb (one-time setting on the phone)."
                @update:model-value="form.settings.oncall = $event"
            />

            <Alerte v-if="form.type === 'claude'" ton="info" annonce="aucune">
                Urgent alerts launch a Claude Code routine through its API trigger. The token is stored encrypted and is never shown again.
            </Alerte>

            <Alerte v-if="form.type === 'push'" ton="info" annonce="aucune">
                Push notifications will be sent to all team members who have enabled them in their browser. Subscribe via Settings to receive push alerts.
            </Alerte>

            <Interrupteur v-model="form.is_active" libelle="Active" />

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Updating...' : 'Update Channel' }}
            </Bouton>
        </form>
    </div>
</template>
