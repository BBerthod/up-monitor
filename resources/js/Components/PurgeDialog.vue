<script setup lang="ts">
import { ref, computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../theme/src/vue'
import { useFocusTrap } from '@/Composables/useFocusTrap'

const props = defineProps<{
    show: boolean
    monitorId?: number | null
    monitorName?: string
    target: 'checks' | 'incidents' | 'lighthouse'
}>()

const emit = defineEmits<{
    'update:show': [value: boolean]
}>()

const dialogRef = ref<HTMLElement | null>(null)
const showModel = computed({
    get: () => props.show,
    set: (v) => emit('update:show', v),
})

useFocusTrap(dialogRef, showModel)

const period = ref<string>('90d')

const targetLabels: Record<string, string> = {
    checks: 'Check history',
    incidents: 'Incidents',
    lighthouse: 'Lighthouse scores',
}

const periodOptions = [
    { value: '30d', label: 'Older than 30 days' },
    { value: '90d', label: 'Older than 90 days' },
    { value: '1y', label: 'Older than 1 year' },
    { value: 'all', label: 'All data' },
]

const periodLabel = computed(() => periodOptions.find(p => p.value === period.value)?.label ?? '')
const targetLabel = computed(() => targetLabels[props.target] ?? props.target)
const isGlobal = computed(() => !props.monitorId)

const form = useForm({})

const submit = () => {
    const url = props.monitorId ? route('monitors.purge', props.monitorId) : route('settings.purge')

    form.transform(() => ({
        target: props.target,
        period: period.value,
    })).delete(url, {
        preserveScroll: true,
        onSuccess: () => close(),
    })
}

const close = () => {
    showModel.value = false
}
</script>

<template>
    <Teleport to="body">
        <Transition name="fade">
            <div v-if="show" class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="purge-dialog-title">
                <div class="absolute inset-0 bg-black/60" @click="close" />

                <div
                    ref="dialogRef"
                    class="relative verre-flottant border border-bord-verre rounded-carte w-full max-w-md"
                >
                    <!-- Header -->
                    <div class="flex items-center justify-between px-6 pt-6 pb-4 border-b border-white/5">
                        <div class="flex items-center gap-3">
                            <div class="w-9 h-9 rounded-lg bg-red-500/10 border border-red-500/20 flex items-center justify-center shrink-0">
                                <Icone nom="supprimer" taille="sm" class="text-[var(--danger)]" />
                            </div>
                            <div>
                                <h2 id="purge-dialog-title" class="text-base font-semibold text-white">Purge {{ targetLabel }}</h2>
                                <p class="text-xs text-slate-500">{{ isGlobal ? 'All monitors' : monitorName }}</p>
                            </div>
                        </div>
                        <button @click="close" aria-label="Close" class="inline-flex items-center justify-center text-slate-500 hover:text-white transition-colors p-1 max-sm:min-h-11 max-sm:min-w-11">
                            <Icone nom="fermer" taille="md" />
                        </button>
                    </div>

                    <div class="px-6 py-5 space-y-5">
                        <!-- Period -->
                        <div>
                            <p class="text-sm font-medium text-slate-300 mb-3">Period</p>
                            <div class="grid grid-cols-2 gap-2">
                                <label
                                    v-for="opt in periodOptions"
                                    :key="opt.value"
                                    :class="['flex items-center gap-2.5 px-3 py-2.5 rounded-lg border cursor-pointer transition-colors text-sm', period === opt.value ? 'bg-white/10 border-white/20 text-white' : 'border-white/5 text-slate-400 hover:border-white/10 hover:text-slate-300', opt.value === 'all' ? 'col-span-2' : '']"
                                >
                                    <input type="radio" :value="opt.value" v-model="period" class="hidden" />
                                    <span :class="['w-3.5 h-3.5 rounded-full border-2 shrink-0 flex items-center justify-center', period === opt.value ? 'border-white' : 'border-slate-600']">
                                        <span v-if="period === opt.value" class="w-1.5 h-1.5 rounded-full bg-white" />
                                    </span>
                                    {{ opt.label }}
                                    <span v-if="opt.value === 'all'" class="ml-auto text-xs text-[var(--danger)] font-medium">Irreversible</span>
                                </label>
                            </div>
                        </div>

                        <!-- Warning -->
                        <div class="flex items-start gap-3 px-3 py-3 rounded-lg bg-amber-500/5 border border-amber-500/20">
                            <Icone nom="alerte" taille="sm" class="text-amber-400 shrink-0 mt-0.5" />
                            <p class="text-xs text-amber-400 leading-relaxed">
                                This action is <strong class="text-amber-400">permanent and cannot be undone</strong>.
                                {{ targetLabel }} {{ periodLabel.toLowerCase() }} will be deleted
                                {{ isGlobal ? 'across all monitors' : `for ${monitorName}` }}.
                            </p>
                        </div>
                    </div>

                    <!-- Footer -->
                    <div class="flex items-center justify-end gap-3 px-6 pb-6">
                        <Bouton @click="close">
                            Cancel
                        </Bouton>
                        <Bouton variante="danger" :charge="form.processing" @click="submit">
                            Purge data
                        </Bouton>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
