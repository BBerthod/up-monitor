<script setup lang="ts">
import { ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { Bouton, EtatVide, Icone } from '../../theme/src/vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import StateDot from '@/Components/StateDot.vue'
import { formatDateTime } from '@/lib/format'
import { TONE_TEXT, checkState } from '@/lib/state'

interface Rule {
    type: string
    value?: string | number
    passed?: boolean
    message?: string
}

interface RuleDetail {
    rule: string
    passed?: boolean
    message?: string
}

interface FunctionalCheckResult {
    status: 'passed' | 'failed'
    duration_ms: number
    details: RuleDetail[]
    checked_at: string
}

interface FunctionalCheck {
    id: number
    name: string
    url: string
    resolved_url: string
    type: string
    rules: Rule[]
    check_interval: number
    is_enabled: boolean
    last_status: 'passed' | 'failed' | 'pending'
    last_checked_at: string | null
    last_result: FunctionalCheckResult | null
}

const props = defineProps<{
    monitorId: number
    checks: FunctionalCheck[]
}>()

const expanded = ref<number | null>(null)
const showAddForm = ref(false)

const ruleTypes: Record<string, string[]> = {
    content:    ['text_present', 'text_absent', 'min_content_length', 'status_code'],
    redirect:   ['redirects_to', 'https_enforced', 'no_redirect', 'max_hops', 'www_canonical'],
    sitemap:    ['is_valid_xml', 'min_urls', 'urls_accessible', 'track_changes'],
    robots_txt: ['no_disallow_all', 'text_present', 'text_absent', 'track_changes'],
}

const addForm = useForm({
    name: '',
    url: '',
    type: 'content',
    rules: [{ type: 'text_absent', value: 'Fatal error' }] as Rule[],
    check_interval: 60,
})

const addRule = () => addForm.rules.push({ type: 'text_present', value: '' })
const removeRule = (i: number) => addForm.rules.splice(i, 1)

const submitAdd = () => {
    addForm.post(route('monitors.functional-checks.store', props.monitorId), {
        onSuccess: () => { addForm.reset(); showAddForm.value = false },
    })
}

const runNow = (check: FunctionalCheck) => {
    router.post(route('monitors.functional-checks.run-now', [props.monitorId, check.id]), {}, {
        preserveScroll: true,
    })
}

const checkToDelete = ref<FunctionalCheck | null>(null)
const showDeleteDialog = ref(false)

const deleteCheck = (check: FunctionalCheck) => {
    checkToDelete.value = check
    showDeleteDialog.value = true
}

const confirmDeleteCheck = () => {
    const check = checkToDelete.value
    if (! check) return
    router.delete(route('monitors.functional-checks.destroy', [props.monitorId, check.id]), {
        preserveScroll: true,
    })
    checkToDelete.value = null
}


const ruleNeedsValue = (type: string) => ! ['https_enforced', 'no_redirect', 'track_changes', 'no_disallow_all', 'is_valid_xml'].includes(type)

const typeLabel: Record<string, string> = {
    content: 'Content', redirect: 'Redirect', sitemap: 'Sitemap', robots_txt: 'Robots.txt',
}

</script>

<template>
    <div class="space-y-3">
        <!-- Check list -->
        <EtatVide v-if="checks.length === 0" titre="No functional checks yet" texte="Functional checks test the content, redirects, sitemap or robots.txt of a page on a schedule. Add one below." />

        <div v-for="check in checks" :key="check.id" class="glass rounded-carte overflow-hidden">
            <!-- Summary row -->
            <div class="flex items-center gap-3 px-4 py-3 cursor-pointer hover:bg-[var(--survol)] transition-colors"
                @click="expanded = expanded === check.id ? null : check.id">
                <StateDot :tone="checkState(check.last_status).tone" :label="checkState(check.last_status).label" decorative />
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2">
                        <span class="text-sm font-medium text-[var(--texte)] truncate">{{ check.name }}</span>
                        <span class="text-xs text-[var(--doux)] bg-[var(--surface-2)] px-1.5 py-0.5 rounded-pastille">{{ typeLabel[check.type] }}</span>
                    </div>
                    <div class="text-xs text-[var(--doux)] truncate">{{ check.resolved_url }}</div>
                </div>
                <div class="text-right flex-shrink-0">
                    <div :class="['text-sm font-medium', TONE_TEXT[checkState(check.last_status).tone]]">
                        {{ checkState(check.last_status).label }}
                    </div>
                    <div class="text-xs text-[var(--doux)]">
                        {{ check.last_checked_at ? formatDateTime(check.last_checked_at) : 'Never' }}
                    </div>
                </div>
                <Icone nom="chevron-bas" taille="sm" class="text-[var(--doux)] transition-transform"
                    :class="expanded === check.id ? 'rotate-180' : ''" />
            </div>

            <!-- Expanded details -->
            <div v-if="expanded === check.id" class="border-t border-[var(--bord)] px-4 py-3 space-y-3">
                <!-- Last result breakdown -->
                <div v-if="check.last_result">
                    <div class="text-xs font-medium text-[var(--texte)] mb-2">Last result — {{ check.last_result.duration_ms }}ms</div>
                    <div class="space-y-1">
                        <div v-for="(detail, i) in check.last_result.details" :key="i"
                            :class="['flex items-start gap-2 text-xs px-2 py-1.5 rounded-controle',
                                detail.passed ? 'bg-[var(--succes-fond)] text-[var(--succes)]' : 'bg-[var(--danger-fond)] text-[var(--danger)]']">
                            <span class="mt-0.5 flex-shrink-0">{{ detail.passed ? '✓' : '✗' }}</span>
                            <span>[{{ detail.rule }}] {{ detail.message }}</span>
                        </div>
                    </div>
                    <div v-if="check.last_result.details.length === 0 && check.last_result.status === 'failed'"
                        class="text-xs text-[var(--danger)] px-2 py-1.5 bg-[var(--danger-fond)] rounded-controle">
                        Error: check failed with exception
                    </div>
                </div>
                <div v-else class="text-xs text-[var(--doux)]">No results yet.</div>

                <!-- Actions -->
                <div class="flex items-center gap-2 pt-1">
                    <Bouton taille="petit" @click="runNow(check)">
                        Run now
                    </Bouton>
                    <Bouton variante="danger" taille="petit" @click="deleteCheck(check)">
                        Delete
                    </Bouton>
                    <span class="text-xs text-[var(--doux)] ml-auto">Every {{ check.check_interval }}min</span>
                </div>
            </div>
        </div>

        <!-- Add check form -->
        <div v-if="showAddForm" class="glass rounded-carte p-4 space-y-4">
            <div class="text-sm font-medium text-[var(--texte)]">New functional check</div>

            <div class="grid grid-cols-2 gap-3">
                <div class="rk-champ">
                    <label for="functional-check-name" class="rk-champ-libelle">Name</label>
                    <input id="functional-check-name" v-model="addForm.name" type="text" placeholder="Page Best Deals"
                        class="rk-saisie" />
                </div>
                <div class="rk-champ">
                    <label for="functional-check-url" class="rk-champ-libelle">URL (relative or absolute)</label>
                    <input id="functional-check-url" v-model="addForm.url" type="text" placeholder="/best-deals or https://..."
                        class="rk-saisie" />
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div class="rk-champ">
                    <label for="functional-check-type" class="rk-champ-libelle">Check type</label>
                    <div class="rk-saisie-selection"><select id="functional-check-type" v-model="addForm.type"
                        class="rk-saisie">
                        <option v-for="(label, key) in typeLabel" :key="key" :value="key">{{ label }}</option>
                    </select></div>
                </div>
                <div class="rk-champ">
                    <label for="functional-check-check-interval" class="rk-champ-libelle">Interval (minutes)</label>
                    <input id="functional-check-check-interval" v-model.number="addForm.check_interval" type="number" min="5" max="1440"
                        class="rk-saisie" />
                </div>
            </div>

            <!-- Rules -->
            <div>
                <div class="rk-champ-libelle mb-2">Rules</div>
                <div class="space-y-2">
                    <div v-for="(rule, i) in addForm.rules" :key="i" class="flex gap-2 items-center">
                        <div class="rk-saisie-selection"><select v-model="rule.type" aria-label="Rule type" class="rk-saisie rk-saisie-s">
                            <option v-for="rt in (ruleTypes[addForm.type] ?? [])" :key="rt" :value="rt">{{ rt }}</option>
                        </select></div>
                        <input v-if="ruleNeedsValue(rule.type)" v-model="rule.value" type="text" placeholder="value" aria-label="Rule value"
                            class="rk-saisie rk-saisie-s flex-1" />
                        <span v-else class="flex-1 text-xs text-[var(--doux)] italic">no value needed</span>
                        <Bouton variante="discret" taille="petit" @click="removeRule(i)">✕</Bouton>
                    </div>
                </div>
                <Bouton variante="discret" taille="petit" class="mt-2" @click="addRule">+ Add rule</Bouton>
            </div>

            <div class="flex gap-2">
                <Bouton variante="primaire" :desactive="addForm.processing" @click="submitAdd">
                    Save check
                </Bouton>
                <Bouton @click="showAddForm = false">
                    Cancel
                </Bouton>
            </div>
        </div>

        <!-- Add button -->
        <Bouton v-if="!showAddForm" bloc @click="showAddForm = true">
            + Add functional check
        </Bouton>

        <ConfirmDialog
            v-model:show="showDeleteDialog"
            title="Delete functional check"
            :message="`Delete '${checkToDelete?.name ?? ''}'? This action cannot be undone.`"
            confirm-label="Delete"
            variant="danger"
            @confirm="confirmDeleteCheck"
            @cancel="checkToDelete = null"
        />
    </div>
</template>
