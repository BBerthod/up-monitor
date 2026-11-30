<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton } from '../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import ChoiceCard from '@/Components/ChoiceCard.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { computed, watch } from 'vue'

interface Monitor { id: number; name: string; url: string }

const props = defineProps<{
    monitors: Monitor[]
}>()

const form = useForm({
    name: '',
    slug: '',
    description: '',
    is_active: true,
    theme: 'dark',
    monitors: [] as number[],
})

watch(() => form.name, (name) => {
    form.slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')
})

const toggleMonitor = (id: number) => {
    const i = form.monitors.indexOf(id)
    i === -1 ? form.monitors.push(id) : form.monitors.splice(i, 1)
}

const selectedMonitors = computed(() =>
    form.monitors.map(id => props.monitors.find(m => m.id === id)).filter(Boolean) as Monitor[]
)

const moveUp = (i: number) => { if (i > 0) [form.monitors[i], form.monitors[i - 1]] = [form.monitors[i - 1], form.monitors[i]] }
const moveDown = (i: number) => { if (i < form.monitors.length - 1) [form.monitors[i], form.monitors[i + 1]] = [form.monitors[i + 1], form.monitors[i]] }

const submit = () => form.post(route('status-pages.store'))
</script>

<template>
    <Head title="Create Status Page" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('status-pages.index')" label="Back to Status Pages" />
        <PageHeader title="Create Status Page" description="Set up a public status page for your users." />

        <form @submit.prevent="submit" class="glass p-6 space-y-6">
            <div>
                <label class="block text-sm font-medium text-white mb-2">Name</label>
                <input v-model="form.name" type="text" class="form-input w-full" placeholder="My Service Status" required />
                <p v-if="form.errors.name" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.name }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Slug</label>
                <div class="flex items-center gap-2">
                    <span class="text-slate-500 text-sm">/status/</span>
                    <input v-model="form.slug" type="text" class="form-input flex-1" required />
                </div>
                <p v-if="form.errors.slug" class="text-sm text-[var(--danger)] mt-1">{{ form.errors.slug }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-2">Description <span class="text-slate-500 font-normal">(optional)</span></label>
                <textarea v-model="form.description" rows="2" class="form-input w-full" placeholder="Current status of our services" />
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-white mb-2">Theme</label>
                    <select v-model="form.theme" class="form-input w-full">
                        <option value="dark">Dark</option>
                        <option value="light">Light</option>
                        <option value="auto">Follow the visitor</option>
                    </select>
                </div>
                <div class="flex items-end pb-1">
                    <div class="flex items-center gap-3">
                        <button type="button" @click="form.is_active = !form.is_active"
                            :class="['relative inline-flex h-6 w-11 rounded-full transition-colors', form.is_active ? 'bg-accent-plein' : 'bg-slate-600']">
                            <span :class="['inline-block h-5 w-5 transform rounded-full bg-white shadow transition', form.is_active ? 'translate-x-5' : 'translate-x-0']" />
                        </button>
                        <span class="text-sm text-slate-300">Active</span>
                    </div>
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-white mb-3">Monitors</label>
                <div v-if="monitors.length > 0" class="space-y-2">
                    <ChoiceCard v-for="m in monitors" :key="m.id" indicator :checked="form.monitors.includes(m.id)" class="flex w-full items-center gap-3 text-left" @click="toggleMonitor(m.id)">
                        <span class="flex-1">
                            <span class="block text-white text-sm font-medium">{{ m.name }}</span>
                            <span class="block text-slate-500 text-xs">{{ m.url }}</span>
                        </span>
                    </ChoiceCard>
                </div>
                <p v-else class="text-slate-500 text-sm py-4 text-center bg-white/5 rounded-lg">No monitors available</p>

                <div v-if="selectedMonitors.length > 1" class="mt-4 space-y-1">
                    <p class="text-xs text-slate-400 mb-2">Display order:</p>
                    <div v-for="(m, i) in selectedMonitors" :key="m.id" class="flex items-center gap-2 px-3 py-1.5 rounded bg-white/5 text-sm text-slate-300">
                        <span class="text-slate-500 w-4">{{ i + 1 }}.</span>
                        <span class="flex-1">{{ m.name }}</span>
                        <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" :desactive="i === 0" @click.stop="moveUp(i)">&#x25B2;</Bouton>
                        <Bouton variante="discret" taille="petit" class="max-sm:min-w-11" :desactive="i === selectedMonitors.length - 1" @click.stop="moveDown(i)">&#x25BC;</Bouton>
                    </div>
                </div>
            </div>

            <Bouton type="submit" variante="primaire" taille="large" bloc :desactive="form.processing">
                {{ form.processing ? 'Creating...' : 'Create Status Page' }}
            </Bouton>
        </form>
    </div>
</template>
