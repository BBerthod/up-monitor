<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useForm } from '@inertiajs/vue3'
import { ref } from 'vue'
import { Bouton, Icone } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'

interface DefaultThresholds {
    disk_warning: number
    disk_critical: number
    ram_warning: number
    ram_critical: number
    cpu_warning: number
    cpu_critical: number
    cpu_sustained_points: number
}

const props = defineProps<{
    defaultThresholds: DefaultThresholds
}>()

const showThresholds = ref(false)

const form = useForm({
    name: '',
    dokploy_server_id: '',
    is_active: true,
    settings: {
        thresholds: {
            disk_warning: null as number | null,
            disk_critical: null as number | null,
            ram_warning: null as number | null,
            ram_critical: null as number | null,
            cpu_warning: null as number | null,
            cpu_critical: null as number | null,
            cpu_sustained_points: null as number | null,
        },
    },
})

const submit = () => form.post(route('servers.store'))
</script>

<template>
    <Head title="Add Server" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('servers.index')" label="Back to Servers" />
        <PageHeader title="Add Server" description="Register a new server to monitor its health metrics." />

        <GlassCard>
            <form @submit.prevent="submit" class="space-y-5">
                <!-- Name -->
                <div>
                    <label class="block text-xs font-medium text-zinc-400 mb-1.5">
                        Server name <span class="text-[var(--danger)]">*</span>
                    </label>
                    <input
                        v-model="form.name"
                        type="text"
                        placeholder="e.g. prod-01"
                        required
                        class="w-full form-input"
                    />
                    <p v-if="form.errors.name" class="mt-1.5 text-xs text-[var(--danger)]">{{ form.errors.name }}</p>
                </div>

                <!-- Dokploy server ID -->
                <div>
                    <label class="block text-xs font-medium text-zinc-400 mb-1.5">
                        Dokploy server ID <span class="text-zinc-600">(optional)</span>
                    </label>
                    <input
                        v-model="form.dokploy_server_id"
                        type="text"
                        placeholder="e.g. srv_abc123"
                        class="w-full form-input"
                    />
                    <p v-if="form.errors.dokploy_server_id" class="mt-1.5 text-xs text-[var(--danger)]">{{ form.errors.dokploy_server_id }}</p>
                </div>

                <!-- Active toggle -->
                <div>
                    <label class="flex items-center gap-3 cursor-pointer group">
                        <div class="relative">
                            <input v-model="form.is_active" type="checkbox" class="sr-only peer" />
                            <div class="w-9 h-5 rounded-full transition-colors bg-zinc-700 peer-checked:bg-accent-plein"></div>
                            <div class="absolute top-0.5 left-0.5 w-4 h-4 rounded-full bg-white transition-transform peer-checked:translate-x-4"></div>
                        </div>
                        <span class="text-sm text-zinc-300 group-hover:text-white transition-colors">Active</span>
                    </label>
                </div>

                <!-- Alert thresholds (collapsible) -->
                <div class="border border-white/5 rounded-carte overflow-hidden">
                    <button
                        type="button"
                        @click="showThresholds = !showThresholds"
                        class="w-full flex items-center justify-between px-4 py-3 text-sm text-zinc-400 hover:text-white hover:bg-white/[0.02] transition-colors"
                    >
                        <span class="font-medium">Alert thresholds <span class="text-zinc-600">(optional override)</span></span>
                        <Icone nom="chevron-bas" taille="sm" class="transition-transform" :class="showThresholds ? 'rotate-180' : ''" />
                    </button>

                    <div v-if="showThresholds" class="px-4 pb-4 pt-2 border-t border-white/5 space-y-4 bg-white/[0.01]">
                        <p class="text-xs text-zinc-600">
                            Leave fields empty to use global defaults.
                            Global defaults: CPU {{ defaultThresholds.cpu_warning }}% / {{ defaultThresholds.cpu_critical }}%,
                            RAM {{ defaultThresholds.ram_warning }}% / {{ defaultThresholds.ram_critical }}%,
                            Disk {{ defaultThresholds.disk_warning }}% / {{ defaultThresholds.disk_critical }}%.
                        </p>

                        <!-- CPU -->
                        <div>
                            <span class="block text-xs font-semibold text-[var(--doux)] uppercase tracking-wider mb-2">CPU</span>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Warning %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.cpu_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.cpu_warning}`"
                                        class="w-full form-input"
                                    />
                                </div>
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Critical %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.cpu_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.cpu_critical}`"
                                        class="w-full form-input"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- RAM -->
                        <div>
                            <span class="block text-xs font-semibold text-[var(--doux)] uppercase tracking-wider mb-2">RAM</span>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Warning %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.ram_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.ram_warning}`"
                                        class="w-full form-input"
                                    />
                                </div>
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Critical %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.ram_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.ram_critical}`"
                                        class="w-full form-input"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- Disk -->
                        <div>
                            <span class="block text-xs font-semibold text-[var(--doux)] uppercase tracking-wider mb-2">Disk</span>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Warning %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.disk_warning"
                                        type="number" min="1" max="99"
                                        :placeholder="`${defaultThresholds.disk_warning}`"
                                        class="w-full form-input"
                                    />
                                </div>
                                <div>
                                    <label class="block text-xs text-[var(--doux)] mb-1">Critical %</label>
                                    <input
                                        v-model.number="form.settings.thresholds.disk_critical"
                                        type="number" min="1" max="100"
                                        :placeholder="`${defaultThresholds.disk_critical}`"
                                        class="w-full form-input"
                                    />
                                </div>
                            </div>
                        </div>

                        <!-- CPU sustained points -->
                        <div>
                            <label class="block text-xs font-semibold text-[var(--doux)] uppercase tracking-wider mb-2">CPU Sustained Points</label>
                            <input
                                v-model.number="form.settings.thresholds.cpu_sustained_points"
                                type="number" min="1"
                                :placeholder="`${defaultThresholds.cpu_sustained_points}`"
                                class="w-full form-input"
                            />
                            <p class="mt-1 text-xs text-zinc-600">Consecutive data points above CPU critical before alerting.</p>
                        </div>
                    </div>
                </div>

                <!-- Submit -->
                <div class="flex items-center gap-3 pt-1">
                    <Bouton type="submit" variante="primaire" :charge="form.processing">
                        Create Server
                    </Bouton>
                    <a :href="route('servers.index')" class="rk-bouton rk-bouton-discret rk-bouton-moyen">Cancel</a>
                </div>
            </form>
        </GlassCard>
    </div>
</template>
