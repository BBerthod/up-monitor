<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampTexte, ListeDeroulante } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'

type Value = number | boolean | string | null

interface Field { key: string; label: string; hint?: string; type: 'number' | 'text' | 'toggle'; step?: string }
interface Section { title: string; fields: Field[] }

const props = defineProps<{
    overrides: Record<string, Value>
    defaults: Record<string, Value>
}>()

const sections: Section[] = [
    {
        title: 'Notifications',
        fields: [
            { key: 'deploy_silence_minutes', label: 'Deploy silence (minutes)', hint: 'Down alerts are held for this long after a deploy.', type: 'number', step: '1' },
            { key: 'notification_cooldown_minutes', label: 'Notification cooldown (minutes)', hint: 'Minimum delay between two alerts of the same kind per channel.', type: 'number', step: '1' },
            { key: 'server_alert_reminder_hours', label: 'Server alert reminder (hours)', hint: 'Repeat open critical server alerts. 0 disables reminders.', type: 'number', step: '1' },
        ],
    },
    {
        title: 'SEO regressions',
        fields: [
            { key: 'kpi_regression_minor_7d', label: 'Minor drop vs 7 days (%)', hint: 'Negative percentage, -100 to 0.', type: 'number', step: '0.1' },
            { key: 'kpi_regression_major_7d', label: 'Major drop vs 7 days (%)', type: 'number', step: '0.1' },
            { key: 'kpi_regression_major_30d', label: 'Major drop vs 30 days (%)', type: 'number', step: '0.1' },
            { key: 'what_changed_significance_pct', label: 'Weekly change significance (%)', hint: 'Smallest week-over-week move reported, 1 to 100.', type: 'number', step: '0.1' },
        ],
    },
    {
        title: 'Performance',
        fields: [
            { key: 'perf_critical_lcp_ms', label: 'Critical LCP (ms)', hint: 'Simulated LCP above which a critical alert is raised.', type: 'number', step: '100' },
            { key: 'perf_critical_lcp_observed_ms', label: 'Critical observed LCP (ms)', hint: 'The critical alert is suppressed when the observed LCP is below this.', type: 'number', step: '100' },
        ],
    },
    {
        title: 'Tascinx',
        fields: [
            { key: 'tascinx_enabled', label: 'Integration', hint: 'The service key, base URL and board id stay in the server environment.', type: 'toggle' },
        ],
    },
    {
        title: 'Vikunja',
        fields: [
            { key: 'vikunja_enabled', label: 'Integration', hint: 'The API token and base URL stay in the server environment.', type: 'toggle' },
            { key: 'vikunja_fallback_project_id', label: 'Fallback project id', type: 'number', step: '1' },
            { key: 'vikunja_bucket_todo', label: 'New card column', type: 'text' },
            { key: 'vikunja_bucket_in_progress', label: 'In-progress column', type: 'text' },
        ],
    },
]

// '' means "use the default"; the toggle uses 'on' / 'off' strings for the same reason.
const toField = (key: string, type: Field['type']): string => {
    const value = props.overrides[key]
    if (value === undefined || value === null) return ''
    if (type === 'toggle') return value ? 'on' : 'off'
    return String(value)
}

const form = useForm<Record<string, string>>(
    Object.fromEntries(sections.flatMap(s => s.fields).map(f => [f.key, toField(f.key, f.type)])),
)

const fieldType = Object.fromEntries(sections.flatMap(s => s.fields).map(f => [f.key, f.type]))

const placeholder = (key: string): string => {
    const value = props.defaults[key]
    if (typeof value === 'boolean') return value ? 'Default: on' : 'Default: off'
    return value === null || value === undefined ? '' : `Default: ${value}`
}

const toggleOptions = (key: string) => [
    { valeur: '', libelle: placeholder(key) },
    { valeur: 'on', libelle: 'Enabled' },
    { valeur: 'off', libelle: 'Disabled' },
]

const submit = () => {
    form.transform(data => Object.fromEntries(
        Object.entries(data).map(([key, value]) => {
            if (value === '') return [key, null]
            if (fieldType[key] === 'toggle') return [key, value === 'on']
            return [key, value]
        }),
    )).put('/settings/alerts', { preserveScroll: true })
}
</script>

<template>
    <Head title="Alert Settings" />

    <div class="space-y-6">
        <PageHeader title="Alert Settings" />
        <p class="surface-pleine w-fit max-w-full px-3 py-1 text-sm text-[var(--doux)]">Leave a field empty to use the default shown as placeholder.</p>

        <form @submit.prevent="submit" class="space-y-6">
            <GlassCard v-for="section in sections" :key="section.title" :title="section.title">
                <div class="grid gap-4 md:grid-cols-2">
                    <template v-for="field in section.fields" :key="field.key">
                        <ListeDeroulante
                            v-if="field.type === 'toggle'"
                            :id="field.key"
                            v-model="form[field.key]"
                            :libelle="field.label"
                            :options="toggleOptions(field.key)"
                            :aide="field.hint"
                            :erreur="form.errors[field.key]"
                        />
                        <ChampTexte
                            v-else
                            :id="field.key"
                            v-model="form[field.key]"
                            :libelle="field.label"
                            :type="field.type"
                            :step="field.step"
                            :placeholder="placeholder(field.key)"
                            :aide="field.hint"
                            :erreur="form.errors[field.key]"
                        />
                    </template>
                </div>
            </GlassCard>

            <Bouton type="submit" variante="primaire" :desactive="form.processing">Save</Bouton>
        </form>
    </div>
</template>
