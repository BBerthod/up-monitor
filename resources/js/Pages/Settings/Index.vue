<script setup lang="ts">
import { Head, useForm, usePage, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { Bouton, ChampTexte, Icone, ListeDeroulante, Tableau, type ColonneTableau, type NomIcone } from '../../../theme/src/vue'
import { usePushNotifications } from '@/Composables/usePushNotifications'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import CopyButton from '@/Components/CopyButton.vue'
import PurgeDialog from '@/Components/PurgeDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import { formatDate } from '@/lib/format'

interface Member { id: number; name: string; email: string; created_at: string }
interface Token { id: number; name: string; scope: string; created_at: string; last_used_at: string | null }

const props = defineProps<{
    team: { id: number; name: string; sla_target: string }
    members: Member[]
    tokens: Token[]
    tokenScopes: { value: string; label: string }[]
    weeklyReportEnabled: boolean
}>()

const colonnesMembres: ColonneTableau[] = [
    { cle: 'name', libelle: 'Name', principale: true },
    { cle: 'email', libelle: 'Email' },
    { cle: 'created_at', libelle: 'Joined' },
]

const colonnesJetons: ColonneTableau[] = [
    { cle: 'name', libelle: 'Name', principale: true },
    { cle: 'scope', libelle: 'Scope' },
    { cle: 'created_at', libelle: 'Created' },
    { cle: 'last_used_at', libelle: 'Last Used' },
    { cle: 'actions', libelle: '', alignement: 'droite' },
]

const flash = computed(() => (usePage().props as any).flash)

const teamForm = useForm({ name: props.team.name })
const slaForm = useForm({ sla_target: props.team.sla_target })
const tokenForm = useForm({ name: '', scope: 'full' })
const tokenScopeOptions = props.tokenScopes.map(scope => ({ valeur: scope.value, libelle: scope.label }))

const updateTeam = () => teamForm.put('/settings/team')
const updateSlaTarget = () => slaForm.put('/settings/team')
const createToken = () => tokenForm.post('/settings/tokens', { onSuccess: () => tokenForm.reset() })
const showRevokeDialog = ref(false)
const tokenToRevoke = ref<number | null>(null)

const confirmRevokeToken = (id: number) => {
    tokenToRevoke.value = id
    showRevokeDialog.value = true
}

const revokeToken = () => {
    if (tokenToRevoke.value) {
        router.delete(`/settings/tokens/${tokenToRevoke.value}`)
    }
}

const newToken = ref<string | null>(null)

watch(flash, (val) => {
    if (val?.newToken) newToken.value = val.newToken
}, { immediate: true })

const dismissToken = () => { newToken.value = null }

const { isSupported, isSubscribed, isLoading, error, subscribe, unsubscribe } = usePushNotifications()

const weeklyReportForm = useForm({ enabled: props.weeklyReportEnabled })
const toggleWeeklyReport = () => {
    weeklyReportForm.enabled = !weeklyReportForm.enabled
    weeklyReportForm.post('/settings/weekly-report')
}

const showPurgeChecks = ref(false)
const showPurgeIncidents = ref(false)
const showPurgeLighthouse = ref(false)

const dataManagementItems = [
    {
        key: 'checks' as const,
        label: 'Check history',
        description: 'Response times and status logs from all monitors',
        icon: 'graphique' as NomIcone,
        show: showPurgeChecks,
    },
    {
        key: 'incidents' as const,
        label: 'Incidents',
        description: 'Downtime incidents and their causes across all monitors',
        icon: 'alerte' as NomIcone,
        show: showPurgeIncidents,
    },
    {
        key: 'lighthouse' as const,
        label: 'Lighthouse scores',
        description: 'Performance audit history from all monitors',
        icon: 'eclair' as NomIcone,
        show: showPurgeLighthouse,
    },
]
</script>

<template>
    <Head title="Settings" />

    <div class="space-y-6">
        <PageHeader title="Settings" />

        <div v-if="newToken" class="p-4 rounded-lg bg-amber-500/10 border border-amber-500/20">
            <div class="flex items-center justify-between mb-2">
                <p class="text-amber-400 text-sm font-medium">Copy this token now. It won't be shown again.</p>
                <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" aria-label="Dismiss token" @click="dismissToken">&times;</Bouton>
            </div>
            <div class="flex items-center gap-2">
                <input :value="newToken" readonly class="form-input w-full font-mono text-sm bg-white/5" />
                <CopyButton :text="newToken" size="sm" />
            </div>
        </div>

        <GlassCard title="Team Settings">
            <form @submit.prevent="updateTeam" class="flex items-end gap-4 mb-4">
                <div class="flex-1">
                    <label class="block text-sm text-slate-400 mb-1">Team Name</label>
                    <input v-model="teamForm.name" type="text" class="form-input w-full" />
                    <p v-if="teamForm.errors.name" class="text-[var(--danger)] text-sm mt-1">{{ teamForm.errors.name }}</p>
                </div>
                <Bouton type="submit" variante="primaire" :desactive="teamForm.processing">Save</Bouton>
            </form>
            <form @submit.prevent="updateSlaTarget" class="flex items-end gap-4">
                <div class="flex-1">
                    <label class="block text-sm text-slate-400 mb-1">SLA target (%)</label>
                    <input
                        v-model="slaForm.sla_target"
                        type="number"
                        step="0.01"
                        min="90"
                        max="100"
                        class="form-input w-full"
                    />
                    <p v-if="slaForm.errors.sla_target" class="text-[var(--danger)] text-sm mt-1">{{ slaForm.errors.sla_target }}</p>
                </div>
                <Bouton type="submit" variante="primaire" :desactive="slaForm.processing">Save</Bouton>
            </form>
        </GlassCard>

        <GlassCard title="Team Members">
            <Tableau class="tableau-nu max-sm:[&_td]:px-3 max-sm:[&_th]:px-3" :colonnes="colonnesMembres" :lignes="members" cle-ligne="id" libelle="Team members" vide="No team members">
                <template #cellule-email="{ ligne }"><span class="font-mono max-sm:text-xs">{{ ligne.email }}</span></template>
                <template #cellule-created_at="{ ligne }"><span class="whitespace-nowrap">{{ formatDate(ligne.created_at) }}</span></template>
            </Tableau>
        </GlassCard>

        <GlassCard title="API Tokens">
            <form @submit.prevent="createToken" class="flex flex-col sm:flex-row sm:items-end gap-4 mb-6">
                <div class="min-w-0 flex-1">
                    <ChampTexte v-model="tokenForm.name" libelle="Token Name" placeholder="e.g. CLI Access" :erreur="tokenForm.errors.name" />
                </div>
                <div class="sm:w-52">
                    <ListeDeroulante v-model="tokenForm.scope" libelle="Scope" :options="tokenScopeOptions" :erreur="tokenForm.errors.scope" />
                </div>
                <Bouton type="submit" title="Generate a new API token" variante="primaire" :desactive="tokenForm.processing">Create Token</Bouton>
            </form>

            <Tableau v-if="tokens.length > 0" class="tableau-nu" empilerMobile :colonnes="colonnesJetons" :lignes="tokens" cle-ligne="id" libelle="API tokens">
                <template #cellule-name="{ ligne }"><span class="font-mono">{{ ligne.name }}</span></template>
                <template #cellule-created_at="{ ligne }">{{ formatDate(ligne.created_at) }}</template>
                <template #cellule-last_used_at="{ ligne }">{{ ligne.last_used_at ? formatDate(ligne.last_used_at) : 'Never' }}</template>
                <template #cellule-actions="{ ligne }">
                    <Bouton variante="danger" taille="petit" title="Revoke this token permanently" @click="confirmRevokeToken(ligne.id)">Revoke</Bouton>
                </template>
            </Tableau>
            <p v-else class="text-slate-500 text-center py-4">No API tokens created yet</p>
        </GlassCard>

        <GlassCard title="Push Notifications">
            <p v-if="!isSupported" class="text-slate-500">Push notifications are not supported in this browser.</p>
            <template v-else>
                <div class="flex items-center justify-between p-4 rounded-lg border transition-colors" :class="isSubscribed ? 'bg-emerald-500/20 border-emerald-500/30' : 'bg-white/5 border-white/10'">
                    <div class="flex items-center gap-3">
                        <StateDot :tone="isSubscribed ? 'ok' : 'muted'" :label="isSubscribed ? 'Enabled' : 'Disabled'" decorative />
                        <span class="text-white text-sm">{{ isSubscribed ? 'Enabled' : 'Disabled' }}</span>
                    </div>
                    <Bouton class="shrink-0" :charge="isLoading" @click="isSubscribed ? unsubscribe() : subscribe()">
                        <template v-if="isLoading">{{ isSubscribed ? 'Disabling...' : 'Enabling...' }}</template>
                        <template v-else>{{ isSubscribed ? 'Disable' : 'Enable' }}</template>
                    </Bouton>
                </div>
                <p v-if="error" class="text-[var(--danger)] text-sm mt-2">{{ error }}</p>
                <p class="text-slate-500 text-xs mt-3">Push notifications are per-browser. Enable on each device where you want to receive alerts.</p>
            </template>
        </GlassCard>

        <GlassCard title="Weekly Report">
            <div class="flex items-center justify-between gap-3 p-4 rounded-lg border transition-colors"
                 :class="weeklyReportForm.enabled ? 'bg-emerald-500/20 border-emerald-500/30' : 'bg-white/5 border-white/10'">
                <div class="min-w-0">
                    <div class="flex items-center gap-3">
                        <StateDot :tone="weeklyReportForm.enabled ? 'ok' : 'muted'" :label="weeklyReportForm.enabled ? 'Enabled' : 'Disabled'" decorative />
                        <span class="text-white text-sm">{{ weeklyReportForm.enabled ? 'Enabled' : 'Disabled' }}</span>
                    </div>
                    <p class="text-slate-500 text-xs mt-2 ml-[22px]">Receive a weekly uptime summary email every Monday at 8:00 AM.</p>
                </div>
                <Bouton class="shrink-0" :charge="weeklyReportForm.processing" @click="toggleWeeklyReport">
                    <template v-if="weeklyReportForm.processing">Saving...</template>
                    <template v-else>{{ weeklyReportForm.enabled ? 'Disable' : 'Enable' }}</template>
                </Bouton>
            </div>
        </GlassCard>

        <GlassCard title="Data Management">
            <p class="text-sm text-slate-500 mb-4">Purge historical data across all monitors. This action is permanent and cannot be undone.</p>
            <div class="space-y-3">
                <div
                    v-for="item in dataManagementItems"
                    :key="item.key"
                    class="flex items-center justify-between gap-3 p-3 rounded-lg bg-white/[0.03] border border-white/5"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-8 h-8 rounded-lg bg-white/5 border border-white/10 flex items-center justify-center shrink-0">
                            <Icone :nom="item.icon" taille="sm" class="text-slate-400" />
                        </div>
                        <div>
                            <p class="text-sm font-medium text-white">{{ item.label }}</p>
                            <p class="text-xs text-slate-500">{{ item.description }}</p>
                        </div>
                    </div>
                    <Bouton variante="danger" taille="petit" class="shrink-0" @click="item.show.value = true">
                        Purge
                    </Bouton>
                </div>
            </div>
        </GlassCard>

        <ConfirmDialog
            v-model:show="showRevokeDialog"
            title="Revoke Token"
            message="Are you sure you want to revoke this API token? Any applications using it will lose access."
            confirm-label="Revoke"
            variant="danger"
            @confirm="revokeToken"
        />

        <PurgeDialog v-model:show="showPurgeChecks" :monitor-id="null" target="checks" />
        <PurgeDialog v-model:show="showPurgeIncidents" :monitor-id="null" target="incidents" />
        <PurgeDialog v-model:show="showPurgeLighthouse" :monitor-id="null" target="lighthouse" />
    </div>
</template>
