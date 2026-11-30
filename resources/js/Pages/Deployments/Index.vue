<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import { Bouton, CaseACocher, type ColonneTableau, Etiquette, Icone, ListeDeroulante, Modale, Tableau } from '../../../theme/src/vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import { formatLocalDateTime } from '@/lib/format'
import { closeLabel } from '@/lib/radiank-labels'
import { activeState, checkState, passFailState, etiquetteTon } from '@/lib/state'

interface SmokeTestResult {
    url: string
    passed: boolean
    status_code: number | null
    response_time_ms: number | null
    error: string | null
}

interface DeployEvent {
    id: number
    application_id: string
    application_name: string
    commit_sha: string | null
    deployed_at: string
    smoke_test_status: 'pending' | 'passed' | 'failed'
    smoke_test_results: SmokeTestResult[] | null
    rollback_triggered: boolean
}

interface SmokeTestConfig {
    id: number
    application_id: string
    application_name: string
    tests: Array<{
        url: string
        expected_status: number
        expected_keyword?: string
        timeout_ms?: number
    }>
    is_active: boolean
}

interface PaginatedDeployEvents {
    data: DeployEvent[]
    links: { url: string | null; label: string; active: boolean }[]
    current_page: number
    last_page: number
}

const props = defineProps<{
    deployEvents: PaginatedDeployEvents
    smokeTestConfigs: SmokeTestConfig[]
    applicationIds: string[]
    filters: Record<string, string>
}>()

const colonnes: ColonneTableau[] = [
    { cle: 'application_name', libelle: 'Application', principale: true },
    { cle: 'commit_sha', libelle: 'Commit' },
    { cle: 'deployed_at', libelle: 'Deployed At' },
    { cle: 'smoke_test_status', libelle: 'Smoke Tests' },
    { cle: 'rollback_triggered', libelle: 'Rollback' },
    { cle: 'actions', libelle: '', alignement: 'droite' },
]

const filterApplicationId = ref(props.filters.application_id ?? '')
const filterStatus = ref(props.filters.status ?? '')

const applyFilters = () => {
    router.get(route('deployments.index'), {
        application_id: filterApplicationId.value || undefined,
        status: filterStatus.value || undefined,
    }, { preserveState: true, replace: true })
}

const statusOptions = [
    { valeur: '', libelle: 'All statuses' },
    { valeur: 'pending', libelle: 'Pending' },
    { valeur: 'passed', libelle: 'Passed' },
    { valeur: 'failed', libelle: 'Failed' },
]

// Config management
const showConfigDialog = ref(false)
const editingConfig = ref<SmokeTestConfig | null>(null)
const configForm = ref({
    application_id: '',
    application_name: '',
    tests: [{ url: '', expected_status: 200, expected_keyword: '', timeout_ms: 5000 }],
    is_active: true,
})

const openNewConfig = () => {
    editingConfig.value = null
    configForm.value = {
        application_id: '',
        application_name: '',
        tests: [{ url: '', expected_status: 200, expected_keyword: '', timeout_ms: 5000 }],
        is_active: true,
    }
    showConfigDialog.value = true
}

const openEditConfig = (config: SmokeTestConfig) => {
    editingConfig.value = config
    configForm.value = {
        application_id: config.application_id,
        application_name: config.application_name,
        tests: config.tests.map(t => ({
            url: t.url,
            expected_status: t.expected_status,
            expected_keyword: t.expected_keyword ?? '',
            timeout_ms: t.timeout_ms ?? 5000,
        })),
        is_active: config.is_active,
    }
    showConfigDialog.value = true
}

const addTest = () => {
    configForm.value.tests.push({ url: '', expected_status: 200, expected_keyword: '', timeout_ms: 5000 })
}

const removeTest = (index: number) => {
    configForm.value.tests.splice(index, 1)
}

const saveConfig = () => {
    router.post(route('deployments.smoke-test-configs.store'), configForm.value, {
        onSuccess: () => { showConfigDialog.value = false },
        preserveScroll: true,
    })
}

const configToDelete = ref<SmokeTestConfig | null>(null)
const showDeleteConfigDialog = ref(false)

const deleteConfig = (config: SmokeTestConfig) => {
    configToDelete.value = config
    showDeleteConfigDialog.value = true
}

const confirmDeleteConfig = () => {
    const config = configToDelete.value
    if (!config) return
    router.delete(route('deployments.smoke-test-configs.destroy', config.id), {
        preserveScroll: true,
    })
    configToDelete.value = null
}

// Results detail dialog
const showResultsDialog = ref(false)
const selectedResults = ref<SmokeTestResult[]>([])

const viewResults = (event: DeployEvent) => {
    selectedResults.value = event.smoke_test_results ?? []
    showResultsDialog.value = true
}
</script>

<template>
    <Head title="Deploy Gates" />

    <div class="space-y-8">
        <PageHeader title="Deploy Gates" description="Post-deploy smoke tests and deployment history">
            <template #actions>
                <Bouton variante="primaire" @click="openNewConfig">
                    <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                    Add Config
                </Bouton>
            </template>
        </PageHeader>

        <!-- Smoke Test Configs -->
        <GlassCard title="Smoke Test Configurations">
            <div v-if="smokeTestConfigs.length === 0" class="text-center text-faible">
                No configurations yet. Add one to start monitoring deploys.
            </div>
            <div v-else class="-mb-3">
                <div
                    v-for="config in smokeTestConfigs"
                    :key="config.id"
                    class="flex items-center justify-between gap-3 border-t border-border py-3 first:border-t-0 first:pt-0"
                >
                    <div>
                        <div class="font-semibold text-texte">{{ config.application_name }}</div>
                        <div class="text-sm text-faible">{{ config.application_id }} — {{ config.tests.length }} test(s)</div>
                    </div>
                    <div class="flex items-center gap-2">
                        <Etiquette :ton="etiquetteTon(activeState(config.is_active).tone)" point>{{ activeState(config.is_active).label }}</Etiquette>
                        <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" aria-label="Edit config" @click="openEditConfig(config)">
                            <template #icone-avant><Icone nom="modifier" taille="sm" /></template>
                        </Bouton>
                        <Bouton variante="danger" taille="petit" class="max-sm:min-w-11" aria-label="Delete config" @click="deleteConfig(config)">
                            <template #icone-avant><Icone nom="supprimer" taille="sm" /></template>
                        </Bouton>
                    </div>
                </div>
            </div>
        </GlassCard>

        <!-- Filters + deploy events table -->
        <GlassCard :padding="0" class="overflow-hidden">
            <div class="flex flex-wrap gap-3 p-4">
                <div class="w-56 [&_.rk-champ-libelle]:sr-only">
                    <ListeDeroulante
                        v-model="filterApplicationId"
                        libelle="Application"
                        :options="[{ valeur: '', libelle: 'All applications' }, ...applicationIds.map(id => ({ valeur: id, libelle: id }))]"
                        @change="applyFilters"
                    />
                </div>
                <div class="w-44 [&_.rk-champ-libelle]:sr-only">
                    <ListeDeroulante v-model="filterStatus" libelle="Status" :options="statusOptions" @change="applyFilters" />
                </div>
            </div>

        <Tableau
            class="tableau-nu whitespace-nowrap"
            :colonnes="colonnes"
            :lignes="deployEvents.data"
            cle-ligne="id"
            libelle="Deploy events"
            vide="No deploy events yet. Configure a Dokploy webhook to start tracking."
        >
            <template #cellule-application_name="{ ligne: event }">
                {{ event.application_name }}
                <div class="text-xs text-faible">{{ event.application_id }}</div>
            </template>
            <template #cellule-commit_sha="{ ligne: event }">
                <span class="font-mono text-xs text-faible">{{ event.commit_sha ? event.commit_sha.slice(0, 8) : '—' }}</span>
            </template>
            <template #cellule-deployed_at="{ ligne: event }">{{ formatLocalDateTime(event.deployed_at) }}</template>
            <template #cellule-smoke_test_status="{ ligne: event }">
                <Etiquette :ton="etiquetteTon(checkState(event.smoke_test_status).tone)" point>{{ checkState(event.smoke_test_status).label }}</Etiquette>
            </template>
            <template #cellule-rollback_triggered="{ ligne: event }">
                <Etiquette v-if="event.rollback_triggered" ton="alerte" point>Rolled back</Etiquette>
                <span v-else class="text-faible">—</span>
            </template>
            <template #cellule-actions="{ ligne: event }">
                <Bouton
                    v-if="event.smoke_test_results && event.smoke_test_results.length > 0"
                    variante="discret"
                    taille="petit"
                    @click="viewResults(event)"
                >
                    Results
                </Bouton>
            </template>

            <!-- Pagination -->
            <!-- Same pattern as NotificationHistory: v-html on a native
                 element, because Laravel's paginator labels contain HTML
                 entities (&laquo;/&raquo;). -->
            <template v-if="deployEvents.last_page > 1" #pied>
                <div class="ml-auto flex flex-wrap justify-end gap-1">
                    <template v-for="link in deployEvents.links" :key="link.label">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            :class="[
                                'px-3 py-1 rounded text-sm transition-colors',
                                link.active ? 'bg-accent-fond text-accent' : 'text-[var(--doux)] hover:text-white hover:bg-white/5',
                            ]"
                            v-html="link.label"
                            preserve-state
                        />
                        <span v-else class="px-3 py-1 text-sm text-zinc-600" v-html="link.label" />
                    </template>
                </div>
            </template>
        </Tableau>
        </GlassCard>
    </div>

    <!-- Config Dialog -->
    <Modale v-model:ouvert="showConfigDialog" :titre="editingConfig ? 'Edit Smoke Test Config' : 'New Smoke Test Config'" taille="large" :libelle-fermer="closeLabel">
        <div class="space-y-4">
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium mb-1">Application ID</label>
                    <input v-model="configForm.application_id" class="form-input" placeholder="e.g. fr-example-shop" :disabled="!!editingConfig" />
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Application Name</label>
                    <input v-model="configForm.application_name" class="form-input" placeholder="e.g. example-shop FR" />
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-2">
                    <label class="text-sm font-medium">Tests</label>
                    <Bouton variante="discret" taille="petit" @click="addTest">
                        <template #icone-avant><Icone nom="ajouter" taille="sm" /></template>
                        Add test
                    </Bouton>
                </div>
                <div class="space-y-2">
                    <div v-for="(test, index) in configForm.tests" :key="index" class="flex gap-2 items-start rounded-controle border border-bord p-3">
                        <div class="flex-1 grid grid-cols-2 gap-2">
                            <input v-model="test.url" class="form-input col-span-2" placeholder="https://example.com/" />
                            <div class="flex items-center gap-1">
                                <span class="text-xs text-faible whitespace-nowrap">Status:</span>
                                <input v-model.number="test.expected_status" type="number" class="form-input" placeholder="200" />
                            </div>
                            <div class="flex items-center gap-1">
                                <span class="text-xs text-faible whitespace-nowrap">Keyword:</span>
                                <input v-model="test.expected_keyword" class="form-input" placeholder="optional" />
                            </div>
                        </div>
                        <Bouton variante="danger" taille="petit" class="max-sm:min-w-11" aria-label="Remove test" :desactive="configForm.tests.length <= 1" @click="removeTest(index)">
                            <template #icone-avant><Icone nom="fermer" taille="sm" /></template>
                        </Bouton>
                    </div>
                </div>
            </div>

            <CaseACocher v-model="configForm.is_active" name="is_active" libelle="Active" />
        </div>

        <template #pied>
            <Bouton @click="showConfigDialog = false">Cancel</Bouton>
            <Bouton variante="primaire" @click="saveConfig">Save</Bouton>
        </template>
    </Modale>

    <!-- Results Dialog -->
    <Modale v-model:ouvert="showResultsDialog" titre="Smoke Test Results" :libelle-fermer="closeLabel">
        <div class="space-y-2">
            <div
                v-for="(result, index) in selectedResults"
                :key="index"
                class="rounded border p-3"
                :class="result.passed ? 'border-etat-ok/40 bg-succes-fond' : 'border-etat-erreur/40 bg-danger-fond'"
            >
                <div class="flex items-start justify-between">
                    <div class="font-mono text-xs break-all text-doux">{{ result.url }}</div>
                    <Etiquette :ton="etiquetteTon(passFailState(result.passed).tone)" point class="ml-2 shrink-0">{{ passFailState(result.passed).label }}</Etiquette>
                </div>
                <div class="mt-1 flex gap-4 text-xs text-faible">
                    <span v-if="result.status_code">HTTP {{ result.status_code }}</span>
                    <span v-if="result.response_time_ms">{{ result.response_time_ms }}ms</span>
                </div>
                <div v-if="result.error" class="mt-1 text-xs text-danger">{{ result.error }}</div>
            </div>
        </div>
    </Modale>

    <ConfirmDialog
        v-model:show="showDeleteConfigDialog"
        title="Delete smoke test config"
        :message="`Delete the smoke test config for '${configToDelete?.application_name ?? ''}'? This action cannot be undone.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="confirmDeleteConfig"
        @cancel="configToDelete = null"
    />
</template>
