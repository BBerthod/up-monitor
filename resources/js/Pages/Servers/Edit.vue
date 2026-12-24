<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useForm } from '@inertiajs/vue3'
import { ref } from 'vue'
import { Bouton, ChampTexte, Etiquette, Icone, Interrupteur } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'

interface ServerSettings {
    thresholds?: {
        disk_warning?: number | null
        disk_critical?: number | null
        ram_warning?: number | null
        ram_critical?: number | null
        cpu_warning?: number | null
        cpu_critical?: number | null
        cpu_sustained_points?: number | null
        load_cores?: number | null
        load_warning?: number | null
        load_critical?: number | null
    }
}

interface Server {
    id: number
    name: string
    dokploy_server_id: string | null
    is_active: boolean
    settings: ServerSettings
}

interface DefaultThresholds {
    disk_warning: number
    disk_critical: number
    ram_warning: number
    ram_critical: number
    cpu_warning: number
    cpu_critical: number
    cpu_sustained_points: number
    load_warning: number
    load_critical: number
}

const props = defineProps<{
    server: Server
    defaultThresholds: DefaultThresholds
}>()

const showThresholds = ref(
    Object.values(props.server.settings?.thresholds ?? {}).some((v) => v !== null && v !== undefined)
)

const existingThresholds = props.server.settings?.thresholds ?? {}

const form = useForm({
    name: props.server.name,
    dokploy_server_id: props.server.dokploy_server_id ?? '',
    is_active: props.server.is_active,
    settings: {
        thresholds: {
            disk_warning: (existingThresholds.disk_warning ?? null) as number | null,
            disk_critical: (existingThresholds.disk_critical ?? null) as number | null,
            ram_warning: (existingThresholds.ram_warning ?? null) as number | null,
            ram_critical: (existingThresholds.ram_critical ?? null) as number | null,
            cpu_warning: (existingThresholds.cpu_warning ?? null) as number | null,
            cpu_critical: (existingThresholds.cpu_critical ?? null) as number | null,
            cpu_sustained_points: (existingThresholds.cpu_sustained_points ?? null) as number | null,
            load_cores: (existingThresholds.load_cores ?? null) as number | null,
            load_warning: (existingThresholds.load_warning ?? null) as number | null,
            load_critical: (existingThresholds.load_critical ?? null) as number | null,
        },
    },
})

const submit = () => form.put(route('servers.update', props.server.id))
</script>

<template>
    <Head :title="`Edit ${server.name}`" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('servers.show', server.id)" label="Back to Server" />
        <PageHeader
            :title="`Edit ${server.name}`"
            description="Update server configuration and alert thresholds."
        />

        <GlassCard>
            <form @submit.prevent="submit" class="space-y-5">
                <ChampTexte
                    v-model="form.name"
                    libelle="Server name"
                    type="text"
                    required
                    :erreur="form.errors.name"
                />

                <ChampTexte
                    v-model="form.dokploy_server_id"
                    libelle="Dokploy server ID"
                    facultatif
                    libelle-facultatif="(optional)"
                    type="text"
                    placeholder="e.g. srv_abc123"
                    :erreur="form.errors.dokploy_server_id"
                />

                <Interrupteur v-model="form.is_active" libelle="Active" />

                <!-- Alert thresholds (collapsible) -->
                <div class="border-t border-[var(--bord)] pt-2">
                    <button
                        type="button"
                        @click="showThresholds = !showThresholds"
                        class="w-full flex items-center justify-between gap-3 py-3 text-sm text-[var(--doux)] hover:text-[var(--texte)] transition-colors max-sm:min-h-11"
                        :aria-expanded="showThresholds"
                    >
                        <span class="font-medium">
                            Alert thresholds
                            <Etiquette
                                v-if="Object.values(existingThresholds).some(v => v !== null && v !== undefined)"
                                ton="alerte"
                                class="ml-2"
                            >overridden</Etiquette>
                            <span v-else class="text-[var(--doux)]">(optional override)</span>
                        </span>
                        <Icone nom="chevron-bas" taille="sm" class="transition-transform" :class="showThresholds ? 'rotate-180' : ''" />
                    </button>

                    <div v-if="showThresholds" class="pb-2 pt-2 space-y-4">
                        <p class="text-xs text-[var(--doux)]">
                            Leave fields empty to use global defaults.
                            Global defaults: CPU {{ defaultThresholds.cpu_warning }}% / {{ defaultThresholds.cpu_critical }}%,
                            RAM {{ defaultThresholds.ram_warning }}% / {{ defaultThresholds.ram_critical }}%,
                            Disk {{ defaultThresholds.disk_warning }}% / {{ defaultThresholds.disk_critical }}%.
                        </p>

                        <!-- CPU -->
                        <div>
                            <p class="rk-champ-libelle mb-2">CPU</p>
                            <div class="grid grid-cols-2 gap-3">
                                <div class="rk-champ">
                                    <label for="threshold-cpu_warning" class="rk-champ-libelle">Warning %</label>
                                    <input
                                        id="threshold-cpu_warning"
                                        v-model.number="form.settings.thresholds.cpu_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.cpu_warning}`"
                                        class="rk-saisie"
                                    />
                                </div>
                                <div class="rk-champ">
                                    <label for="threshold-cpu_critical" class="rk-champ-libelle">Critical %</label>
                                    <input
                                        id="threshold-cpu_critical"
                                        v-model.number="form.settings.thresholds.cpu_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.cpu_critical}`"
                                        class="rk-saisie"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- RAM -->
                        <div>
                            <p class="rk-champ-libelle mb-2">RAM</p>
                            <div class="grid grid-cols-2 gap-3">
                                <div class="rk-champ">
                                    <label for="threshold-ram_warning" class="rk-champ-libelle">Warning %</label>
                                    <input
                                        id="threshold-ram_warning"
                                        v-model.number="form.settings.thresholds.ram_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.ram_warning}`"
                                        class="rk-saisie"
                                    />
                                </div>
                                <div class="rk-champ">
                                    <label for="threshold-ram_critical" class="rk-champ-libelle">Critical %</label>
                                    <input
                                        id="threshold-ram_critical"
                                        v-model.number="form.settings.thresholds.ram_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.ram_critical}`"
                                        class="rk-saisie"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- Disk -->
                        <div>
                            <p class="rk-champ-libelle mb-2">Disk</p>
                            <div class="grid grid-cols-2 gap-3">
                                <div class="rk-champ">
                                    <label for="threshold-disk_warning" class="rk-champ-libelle">Warning %</label>
                                    <input
                                        id="threshold-disk_warning"
                                        v-model.number="form.settings.thresholds.disk_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.disk_warning}`"
                                        class="rk-saisie"
                                    />
                                </div>
                                <div class="rk-champ">
                                    <label for="threshold-disk_critical" class="rk-champ-libelle">Critical %</label>
                                    <input
                                        id="threshold-disk_critical"
                                        v-model.number="form.settings.thresholds.disk_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.disk_critical}`"
                                        class="rk-saisie"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- CPU sustained points -->
                        <div class="rk-champ">
                            <label for="threshold-cpu_sustained_points" class="rk-champ-libelle">CPU Sustained Points</label>
                            <input
                                id="threshold-cpu_sustained_points"
                                v-model.number="form.settings.thresholds.cpu_sustained_points"
                                type="number" min="1" max="20"
                                :placeholder="`${defaultThresholds.cpu_sustained_points}`"
                                class="rk-saisie"
                            />
                            <p class="rk-champ-aide">Consecutive data points above CPU critical before alerting.</p>
                        </div>

                        <!-- Server load -->
                        <div>
                            <p class="rk-champ-libelle mb-2">Server load</p>
                            <div class="rk-champ mb-3">
                                <label for="threshold-load_cores" class="rk-champ-libelle">CPU cores</label>
                                <input
                                    id="threshold-load_cores"
                                    v-model.number="form.settings.thresholds.load_cores"
                                    type="number" min="1" max="1024" step="1"
                                    placeholder="e.g. 64"
                                    class="rk-saisie"
                                />
                                <p class="rk-champ-aide">Number of CPU cores — required to enable load alerting (e.g. 64). Leave empty to disable load alerts.</p>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div class="rk-champ">
                                    <label for="threshold-load_warning" class="rk-champ-libelle">Warning ratio</label>
                                    <input
                                        id="threshold-load_warning"
                                        v-model.number="form.settings.thresholds.load_warning"
                                        type="number" step="0.05" min="0.1" max="10"
                                        :placeholder="`${defaultThresholds.load_warning}`"
                                        class="rk-saisie"
                                    />
                                </div>
                                <div class="rk-champ">
                                    <label for="threshold-load_critical" class="rk-champ-libelle">Critical ratio</label>
                                    <input
                                        id="threshold-load_critical"
                                        v-model.number="form.settings.thresholds.load_critical"
                                        type="number" step="0.05" min="0.1" max="10"
                                        :placeholder="`${defaultThresholds.load_critical}`"
                                        class="rk-saisie"
                                    />
                                </div>
                            </div>
                            <p class="rk-champ-aide mt-1">load_avg_1 / cores ratio, e.g. 0.85 = warn when load reaches 85% of core count.</p>
                        </div>
                    </div>
                </div>

                <!-- Submit -->
                <div class="flex items-center gap-3 pt-1">
                    <Bouton type="submit" variante="primaire" :charge="form.processing">
                        Save Changes
                    </Bouton>
                    <a :href="route('servers.show', server.id)" class="rk-bouton rk-bouton-discret rk-bouton-moyen">Cancel</a>
                </div>
            </form>
        </GlassCard>
    </div>
</template>
