<script setup lang="ts">
// The intervention log of a site: confirmed milestones (the ones drawn on the
// curves), the ones proposed by deployments waiting for a decision, and the
// form to add one. Reads and writes go through the web routes of
// SiteMilestoneController; only `milestones` (and the flash) is reloaded.
import { router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Bouton, CaseACocher } from '../../../theme/src/vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import GlassCard from '@/Components/GlassCard.vue'
import MilestoneRow from '@/Components/Sites/MilestoneRow.vue'
import {
    MILESTONE_CATEGORIES,
    MILESTONE_CATEGORY_LABELS,
    MILESTONE_METRICS,
    MILESTONE_METRIC_LABELS,
    type SiteMilestone,
} from '@/Types/milestones'

const props = defineProps<{
    siteId: number
    milestones: SiteMilestone[]
}>()

const RELOAD = { preserveScroll: true, only: ['milestones', 'flash'] }

const confirmed = computed(() => props.milestones.filter((m) => m.status === 'confirmed'))
const proposed = computed(() => props.milestones.filter((m) => m.status === 'proposed'))

// ─── Add ──────────────────────────────────────────────────────────────────────

// Local calendar day, YYYY-MM-DD.
const today = () => new Date().toLocaleDateString('en-CA')

const formOpen = ref(false)
const form = useForm({
    occurred_on: today(),
    ended_on: '',
    category: 'content',
    title: '',
    detail: '',
    expected_metric: '',
    global: false,
})

function submit() {
    form
        .transform((d) => ({ ...d, ended_on: d.ended_on || null, detail: d.detail || null, expected_metric: d.expected_metric || null }))
        .post(route('sites.milestones.store', props.siteId), {
            ...RELOAD,
            onSuccess: () => {
                form.reset()
                form.occurred_on = today()
                formOpen.value = false
            },
        })
}

// ─── Confirm, dismiss, delete ────────────────────────────────────────────────

const busyId = ref<number | null>(null)
const visit = { onFinish: () => { busyId.value = null } }

function confirmProposed(m: SiteMilestone) {
    busyId.value = m.id
    router.patch(route('milestones.update', m.id), { status: 'confirmed' }, { ...RELOAD, ...visit })
}

function remove(m: SiteMilestone) {
    busyId.value = m.id
    router.delete(route('milestones.destroy', m.id), { ...RELOAD, ...visit })
}

const deleteTarget = ref<SiteMilestone | null>(null)
const showDeleteDialog = ref(false)

function askDelete(m: SiteMilestone) {
    deleteTarget.value = m
    showDeleteDialog.value = true
}

function confirmDelete() {
    if (deleteTarget.value) remove(deleteTarget.value)
    deleteTarget.value = null
}
</script>

<template>
    <GlassCard :padding="4">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
            <div class="min-w-0">
                <h2 class="m-0 text-base font-medium text-[var(--texte)]">Milestones</h2>
                <p class="text-xs text-text-muted">What was changed on this site, and when. Confirmed milestones within the period shown are marked on the curves above.</p>
            </div>
            <Bouton taille="petit" :aria-expanded="formOpen" aria-controls="milestone-form" @click="formOpen = !formOpen">
                {{ formOpen ? 'Cancel' : 'Add milestone' }}
            </Bouton>
        </div>

        <!-- ─── Add form ─────────────────────────────────────────────── -->
        <form v-if="formOpen" id="milestone-form" class="mb-5 grid grid-cols-1 gap-4 rounded-md border border-border p-4 sm:grid-cols-2" novalidate @submit.prevent="submit">
            <div class="min-w-0">
                <label for="milestone-date" class="mb-1 block text-sm font-medium text-text-primary">Date</label>
                <input id="milestone-date" v-model="form.occurred_on" type="date" class="form-input" required :aria-invalid="!!form.errors.occurred_on" />
                <p v-if="form.errors.occurred_on" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.occurred_on }}</p>
            </div>
            <div class="min-w-0">
                <label for="milestone-end" class="mb-1 block text-sm font-medium text-text-primary">End date <span class="font-normal text-text-muted">(optional)</span></label>
                <input id="milestone-end" v-model="form.ended_on" type="date" class="form-input" :min="form.occurred_on" :aria-invalid="!!form.errors.ended_on" />
                <p v-if="form.errors.ended_on" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.ended_on }}</p>
            </div>
            <div class="min-w-0">
                <label for="milestone-category" class="mb-1 block text-sm font-medium text-text-primary">Category</label>
                <select id="milestone-category" v-model="form.category" class="form-input" required>
                    <option v-for="c in MILESTONE_CATEGORIES" :key="c" :value="c">{{ MILESTONE_CATEGORY_LABELS[c] }}</option>
                </select>
                <p v-if="form.errors.category" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.category }}</p>
            </div>
            <div class="min-w-0">
                <label for="milestone-metric" class="mb-1 block text-sm font-medium text-text-primary">Expected effect on <span class="font-normal text-text-muted">(optional)</span></label>
                <select id="milestone-metric" v-model="form.expected_metric" class="form-input">
                    <option value="">No metric</option>
                    <option v-for="k in MILESTONE_METRICS" :key="k" :value="k">{{ MILESTONE_METRIC_LABELS[k] }}</option>
                </select>
                <p v-if="form.errors.expected_metric" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.expected_metric }}</p>
            </div>
            <div class="min-w-0 sm:col-span-2">
                <label for="milestone-title" class="mb-1 block text-sm font-medium text-text-primary">Title</label>
                <input id="milestone-title" v-model="form.title" type="text" class="form-input" maxlength="255" required placeholder="Rewrote the category pages" :aria-invalid="!!form.errors.title" />
                <p v-if="form.errors.title" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.title }}</p>
            </div>
            <div class="min-w-0 sm:col-span-2">
                <label for="milestone-detail" class="mb-1 block text-sm font-medium text-text-primary">Detail <span class="font-normal text-text-muted">(optional)</span></label>
                <textarea id="milestone-detail" v-model="form.detail" rows="3" class="form-input" />
                <p v-if="form.errors.detail" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.detail }}</p>
            </div>
            <div class="min-w-0 sm:col-span-2">
                <CaseACocher v-model="form.global" libelle="Applies to all sites" aide="A marker shared by every site of the team, such as a Google update." />
                <p v-if="form.errors.global" class="mt-1 text-sm text-[var(--danger)]">{{ form.errors.global }}</p>
            </div>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Bouton type="submit" variante="primaire" :charge="form.processing">Add milestone</Bouton>
                <Bouton variante="discret" @click="formOpen = false">Cancel</Bouton>
            </div>
        </form>

        <!-- ─── Confirmed, newest first ──────────────────────────────── -->
        <ol v-if="confirmed.length">
            <MilestoneRow v-for="m in confirmed" :key="m.id" :milestone="m">
                <template #actions>
                    <Bouton variante="discret" taille="petit" :charge="busyId === m.id" :aria-label="`Delete milestone: ${m.title}`" @click="askDelete(m)">Delete</Bouton>
                </template>
            </MilestoneRow>
        </ol>
        <p v-else-if="!proposed.length" class="text-sm text-text-secondary">
            No milestone yet. Log what you change on this site (content, links, a migration, a Google update) so that a rise or a drop on the curves can be tied to its cause.
        </p>
        <p v-else class="text-sm text-text-secondary">No confirmed milestone yet.</p>

        <!-- ─── Proposed by deployments: collapsed until opened ──────── -->
        <details v-if="proposed.length" class="mt-4 rounded-md border border-border">
            <summary class="cursor-pointer rounded-md px-3 py-2 text-sm font-medium text-text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">
                {{ proposed.length }} proposed from deployments
            </summary>
            <ol class="px-3 pb-1">
                <MilestoneRow v-for="m in proposed" :key="m.id" :milestone="m">
                    <template #actions>
                        <Bouton variante="primaire" taille="petit" :charge="busyId === m.id" :aria-label="`Confirm milestone: ${m.title}`" @click="confirmProposed(m)">Confirm</Bouton>
                        <Bouton variante="discret" taille="petit" :desactive="busyId === m.id" :aria-label="`Dismiss milestone: ${m.title}`" @click="remove(m)">Dismiss</Bouton>
                    </template>
                </MilestoneRow>
            </ol>
        </details>
    </GlassCard>

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete milestone"
        :message="`Delete '${deleteTarget?.title ?? ''}'? If it is marked on the curves, its marker disappears.`"
        confirm-label="Delete milestone"
        variant="danger"
        @confirm="confirmDelete"
        @cancel="deleteTarget = null"
    />
</template>
