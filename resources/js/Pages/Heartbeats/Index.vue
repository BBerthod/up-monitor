<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { computed, nextTick, ref, watch } from 'vue'
import { Bouton, CaseACocher, ChampTexte, EtatVide, Etiquette, Icone, ListeDeroulante } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlobalScopeNote from '@/Components/GlobalScopeNote.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import GlassCard from '@/Components/GlassCard.vue'
import { useTimeAgo } from '@/Composables/useTimeAgo'
import { formatElapsed } from '@/lib/format'
import { heartbeatPingState, heartbeatState, etiquetteTon } from '@/lib/state'
import type {
    Heartbeat,
    HeartbeatKind,
    HeartbeatSite,
    RevealedHeartbeat,
} from '@/Types/heartbeats'

const props = defineProps<{
    heartbeats: Heartbeat[]
    sites: HeartbeatSite[]
}>()

const kindOptions = [
    { valeur: 'cron', libelle: 'Cron job' },
    { valeur: 'backup', libelle: 'Backup (also tracks size)' },
]

const siteOptions = computed(() => [
    { valeur: '', libelle: 'None (fleet-wide)' },
    ...props.sites.map((site) => ({ valeur: String(site.id), libelle: site.name })),
])

const { timeAgo } = useTimeAgo()
const page = usePage()

// ---------------------------------------------------------------------------
// One-time token reveal. The server flashes it once (creation, rotation); the
// local copy stays until dismissed so a later partial reload cannot erase it.
// ---------------------------------------------------------------------------

const revealed = ref<RevealedHeartbeat | null>(null)
const copiedKey = ref<string | null>(null)

watch(
    () => (page.props.flash as { newHeartbeat?: RevealedHeartbeat | null } | undefined)?.newHeartbeat,
    (value) => {
        if (value) revealed.value = value
    },
    { immediate: true },
)

const successCommand = computed(() => (revealed.value ? `curl -fsS --max-time 10 "${revealed.value.url}"` : ''))
const backupCommand = computed(() =>
    revealed.value
        ? `curl -fsS --max-time 10 "${revealed.value.url}?status=success&size_bytes=<bytes>&duration_seconds=<seconds>"`
        : '',
)
const failCommand = computed(() =>
    revealed.value ? `curl -fsS --max-time 10 "${revealed.value.url}?status=fail&exit_code=1"` : '',
)

const copy = async (key: string, text: string) => {
    try {
        await navigator.clipboard.writeText(text)
        copiedKey.value = key
        setTimeout(() => {
            if (copiedKey.value === key) copiedKey.value = null
        }, 2000)
    } catch {
        // Clipboard unavailable: the value stays selectable on screen.
    }
}

// ---------------------------------------------------------------------------
// Create / edit form (one form for both)
// ---------------------------------------------------------------------------

const form = useForm({
    name: '',
    kind: 'cron' as HeartbeatKind,
    expected_period_minutes: 1440,
    grace_minutes: 10,
    site_id: null as number | null,
    is_active: true,
})

const siteIdModel = computed({
    get: () => (form.site_id === null ? '' : String(form.site_id)),
    set: (value: string) => {
        form.site_id = value === '' ? null : Number(value)
    },
})

const showForm = ref(false)
const editing = ref<Heartbeat | null>(null)

const focusForm = async () => {
    await nextTick()
    const field = document.getElementById('heartbeat-name')
    field?.scrollIntoView({ block: 'center' })
    field?.focus()
}

const openCreate = () => {
    editing.value = null
    form.reset()
    form.clearErrors()
    showForm.value = true
    focusForm()
}

const openEdit = (heartbeat: Heartbeat) => {
    editing.value = heartbeat
    form.clearErrors()
    form.name = heartbeat.name
    form.kind = heartbeat.kind
    form.expected_period_minutes = heartbeat.expected_period_minutes
    form.grace_minutes = heartbeat.grace_minutes
    form.site_id = heartbeat.site_id
    form.is_active = heartbeat.is_active
    showForm.value = true
    focusForm()
}

const closeForm = () => {
    showForm.value = false
    editing.value = null
}

const submit = () => {
    const options = { preserveScroll: true, onSuccess: () => closeForm() }
    if (editing.value) {
        form.put(route('heartbeats.update', editing.value.id), options)
    } else {
        form.post(route('heartbeats.store'), options)
    }
}

// ---------------------------------------------------------------------------
// Row actions
// ---------------------------------------------------------------------------

const busyId = ref<number | null>(null)

const toggleActive = (heartbeat: Heartbeat) => {
    busyId.value = heartbeat.id
    router.put(
        route('heartbeats.update', heartbeat.id),
        {
            name: heartbeat.name,
            kind: heartbeat.kind,
            expected_period_minutes: heartbeat.expected_period_minutes,
            grace_minutes: heartbeat.grace_minutes,
            site_id: heartbeat.site_id,
            is_active: !heartbeat.is_active,
        },
        { preserveScroll: true, onFinish: () => { busyId.value = null } },
    )
}

const expanded = ref<Set<number>>(new Set())

const toggleExpanded = (id: number) => {
    if (expanded.value.has(id)) {
        expanded.value.delete(id)
    } else {
        expanded.value.add(id)
    }
}

const showDeleteDialog = ref(false)
const toDelete = ref<Heartbeat | null>(null)

const confirmDelete = (heartbeat: Heartbeat) => {
    toDelete.value = heartbeat
    showDeleteDialog.value = true
}

const doDelete = () => {
    if (!toDelete.value) return
    router.delete(route('heartbeats.destroy', toDelete.value.id), { preserveScroll: true })
}

// Rotation invalidates the old token at once: the job still using it starts
// getting 401s and its next ping is lost. Same confirm treatment as Delete.
const showRotateDialog = ref(false)
const toRotate = ref<Heartbeat | null>(null)

const confirmRotate = (heartbeat: Heartbeat) => {
    toRotate.value = heartbeat
    showRotateDialog.value = true
}

const doRotate = () => {
    if (!toRotate.value) return
    busyId.value = toRotate.value.id
    router.post(route('heartbeats.rotate-token', toRotate.value.id), {}, {
        preserveScroll: true,
        onFinish: () => { busyId.value = null },
    })
}

// ---------------------------------------------------------------------------
// Presentation helpers
// ---------------------------------------------------------------------------

const kindLabel = (kind: HeartbeatKind) => (kind === 'backup' ? 'Backup' : 'Cron job')

const formatMinutes = (minutes: number): string => {
    if (minutes % 1440 === 0) {
        const days = minutes / 1440
        return days === 1 ? '1 day' : `${days} days`
    }
    if (minutes % 60 === 0) {
        const hours = minutes / 60
        return hours === 1 ? '1 hour' : `${hours} hours`
    }
    return `${minutes} min`
}

const formatBytes = (bytes: number | null): string => {
    if (bytes === null) return ''
    const units = ['B', 'KB', 'MB', 'GB', 'TB']
    let value = bytes
    let unit = 0
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024
        unit++
    }
    return `${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`
}

const formatDate = (iso: string | null): string =>
    iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : ''

const dueText = (heartbeat: Heartbeat): string => {
    if (heartbeat.state === 'paused') return 'Paused'
    if (!heartbeat.next_due_at) return 'Waiting for the first ping'
    const diff = new Date(heartbeat.next_due_at).getTime() - Date.now()
    const minutes = Math.round(Math.abs(diff) / 60_000)
    const span = minutes < 90 ? `${minutes}m` : minutes < 2880 ? `${Math.round(minutes / 60)}h` : `${Math.round(minutes / 1440)}d`
    return diff >= 0 ? `Next ping due in ${span}` : `Next ping ${span} overdue`
}

const lastPingText = (heartbeat: Heartbeat): string =>
    heartbeat.last_ping_at ? `Last ping ${timeAgo(heartbeat.last_ping_at).toLowerCase()}` : 'No ping received'
</script>

<template>
    <Head title="Heartbeats" />

    <div class="space-y-6">
        <GlobalScopeNote />

        <PageHeader
            title="Heartbeats"
            description="Scheduled jobs and backups that report to Up. Silence, or a reported failure, raises an alert."
        >
            <template #actions>
                <Bouton variante="primaire" @click="openCreate">
                    Add heartbeat
                </Bouton>
            </template>
        </PageHeader>

        <!-- One-time token reveal -->
        <GlassCard v-if="revealed" notch="ok" role="status" aria-live="polite">
            <div class="space-y-4">
                <div>
                    <h2 class="text-base font-medium text-[var(--texte)] break-words">
                        Token for &ldquo;{{ revealed.name }}&rdquo;
                    </h2>
                    <p class="mt-1 text-sm text-[var(--doux)]">
                        Copy it now: it is stored hashed and will not be shown again. Lost it? Rotate the token.
                    </p>
                </div>

                <div class="space-y-1">
                    <p class="text-xs font-medium text-[var(--doux)]">Ping URL</p>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                        <code class="block min-w-0 flex-1 overflow-x-auto rk-defilement-discret whitespace-nowrap rounded-controle border border-[var(--bord)] bg-[var(--surface-2)] px-3 py-2 font-mono text-xs text-[var(--texte)]">{{ revealed.url }}</code>
                        <Bouton class="shrink-0" @click="copy('url', revealed.url)">
                            {{ copiedKey === 'url' ? 'Copied' : 'Copy URL' }}
                        </Bouton>
                    </div>
                </div>

                <div class="space-y-1">
                    <p class="text-xs font-medium text-[var(--doux)]">Report success, at the end of the job</p>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                        <pre class="min-w-0 flex-1 overflow-x-auto rk-defilement-discret rounded-controle border border-[var(--bord)] bg-[var(--surface-2)] px-3 py-2 font-mono text-xs text-[var(--texte)]">{{ successCommand }}</pre>
                        <Bouton class="shrink-0" @click="copy('success', successCommand)">
                            {{ copiedKey === 'success' ? 'Copied' : 'Copy' }}
                        </Bouton>
                    </div>
                </div>

                <div class="space-y-1">
                    <p class="text-xs font-medium text-[var(--doux)]">
                        {{ revealed.kind === 'backup' ? 'Report a backup, with its size and duration' : 'Optional: add duration and size' }}
                    </p>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                        <pre class="min-w-0 flex-1 overflow-x-auto rk-defilement-discret rounded-controle border border-[var(--bord)] bg-[var(--surface-2)] px-3 py-2 font-mono text-xs text-[var(--texte)]">{{ backupCommand }}</pre>
                        <Bouton class="shrink-0" @click="copy('backup', backupCommand)">
                            {{ copiedKey === 'backup' ? 'Copied' : 'Copy' }}
                        </Bouton>
                    </div>
                </div>

                <div class="space-y-1">
                    <p class="text-xs font-medium text-[var(--doux)]">Report a failure</p>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                        <pre class="min-w-0 flex-1 overflow-x-auto rk-defilement-discret rounded-controle border border-[var(--bord)] bg-[var(--surface-2)] px-3 py-2 font-mono text-xs text-[var(--texte)]">{{ failCommand }}</pre>
                        <Bouton class="shrink-0" @click="copy('fail', failCommand)">
                            {{ copiedKey === 'fail' ? 'Copied' : 'Copy' }}
                        </Bouton>
                    </div>
                </div>

                <p class="text-sm text-[var(--doux)]">
                    Add <code class="font-mono text-xs">&amp;status=start</code> when the job begins to record its duration.
                    The token can also be sent as a Bearer header.
                </p>

                <Bouton variante="primaire" @click="revealed = null">
                    I have saved the token
                </Bouton>
            </div>
        </GlassCard>

        <!-- Create / edit form -->
        <GlassCard v-if="showForm">
            <form class="space-y-4" @submit.prevent="submit">
                <h2 class="text-base font-medium text-[var(--texte)]">
                    {{ editing ? `Edit “${editing.name}”` : 'New heartbeat' }}
                </h2>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <ChampTexte
                            id="heartbeat-name"
                            v-model="form.name"
                            libelle="Name"
                            placeholder="e.g. Nightly database backup"
                            maxlength="255"
                            required
                            :erreur="form.errors.name"
                        />
                    </div>

                    <div>
                        <ListeDeroulante
                            id="heartbeat-kind"
                            v-model="form.kind"
                            libelle="Type"
                            :options="kindOptions"
                            :erreur="form.errors.kind"
                        />
                    </div>

                    <div>
                        <ListeDeroulante
                            id="heartbeat-site"
                            v-model="siteIdModel"
                            libelle="Site"
                            :options="siteOptions"
                            :erreur="form.errors.site_id"
                        />
                    </div>

                    <!-- Native number inputs kept for v-model.number coercion -->
                    <div class="rk-champ">
                        <label for="heartbeat-period" class="rk-champ-libelle">Expected every (minutes)</label>
                        <input
                            id="heartbeat-period"
                            v-model.number="form.expected_period_minutes"
                            type="number"
                            min="1"
                            max="525600"
                            class="rk-saisie"
                            required
                            aria-describedby="heartbeat-period-help"
                            :aria-invalid="!!form.errors.expected_period_minutes || undefined"
                        />
                        <p id="heartbeat-period-help" class="rk-champ-aide">60 is hourly, 1440 is daily, 10080 is weekly.</p>
                        <p v-if="form.errors.expected_period_minutes" class="rk-champ-erreur" role="alert">{{ form.errors.expected_period_minutes }}</p>
                    </div>

                    <div class="rk-champ">
                        <label for="heartbeat-grace" class="rk-champ-libelle">Grace (minutes)</label>
                        <input
                            id="heartbeat-grace"
                            v-model.number="form.grace_minutes"
                            type="number"
                            min="0"
                            max="10080"
                            class="rk-saisie"
                            required
                            aria-describedby="heartbeat-grace-help"
                            :aria-invalid="!!form.errors.grace_minutes || undefined"
                        />
                        <p id="heartbeat-grace-help" class="rk-champ-aide">Extra lateness tolerated before alerting.</p>
                        <p v-if="form.errors.grace_minutes" class="rk-champ-erreur" role="alert">{{ form.errors.grace_minutes }}</p>
                    </div>

                    <div class="sm:col-span-2">
                        <CaseACocher v-model="form.is_active" name="is_active" libelle="Active (alert when pings stop)" />
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Bouton type="submit" variante="primaire" :desactive="form.processing">
                        {{ form.processing ? 'Saving…' : editing ? 'Save changes' : 'Create heartbeat' }}
                    </Bouton>
                    <Bouton :desactive="form.processing" @click="closeForm">
                        Cancel
                    </Bouton>
                </div>
            </form>
        </GlassCard>

        <!-- List -->
        <GlassCard v-if="heartbeats.length > 0" :padding="4">
            <ul class="divide-y divide-[var(--bord)]">
                <li v-for="heartbeat in heartbeats" :key="heartbeat.id" class="py-4 first:pt-0 last:pb-0">
                    <div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.4fr)_auto] lg:items-center lg:gap-6">
                        <!-- Identity -->
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="min-w-0 break-words font-medium text-[var(--texte)]">{{ heartbeat.name }}</span>
                                <Etiquette :ton="etiquetteTon(heartbeatState(heartbeat.state).tone)" point class="w-fit">{{ heartbeatState(heartbeat.state).label }}</Etiquette>
                                <Etiquette v-if="heartbeat.alert === 'size_drop'" ton="alerte" point class="w-fit">Unusually small backup</Etiquette>
                            </div>
                            <p class="text-sm text-[var(--doux)]">
                                {{ kindLabel(heartbeat.kind) }}<template v-if="heartbeat.site_name"> · {{ heartbeat.site_name }}</template>
                            </p>
                            <p v-if="heartbeat.kind === 'backup' && (heartbeat.last_size_bytes !== null || heartbeat.last_duration_seconds !== null)" class="text-sm text-[var(--texte)]">
                                Last backup
                                <template v-if="heartbeat.last_size_bytes !== null"> {{ formatBytes(heartbeat.last_size_bytes) }}</template>
                                <template v-if="heartbeat.last_duration_seconds !== null"> in {{ formatElapsed(heartbeat.last_duration_seconds) }}</template>
                            </p>
                        </div>

                        <!-- Timing -->
                        <div class="min-w-0 space-y-1 text-sm text-[var(--doux)]">
                            <p>Every {{ formatMinutes(heartbeat.expected_period_minutes) }}, {{ heartbeat.grace_minutes }} min grace</p>
                            <p :title="formatDate(heartbeat.last_ping_at)">{{ lastPingText(heartbeat) }}</p>
                            <p :title="formatDate(heartbeat.next_due_at)">{{ dueText(heartbeat) }}</p>
                        </div>

                        <!-- Actions -->
                        <div class="flex flex-wrap gap-2 lg:justify-end">
                            <Bouton
                                :aria-expanded="expanded.has(heartbeat.id)"
                                :aria-controls="`heartbeat-pings-${heartbeat.id}`"
                                @click="toggleExpanded(heartbeat.id)"
                            >
                                Pings
                                <template #icone-apres>
                                    <Icone nom="chevron-bas" taille="sm" class="transition-transform" :class="expanded.has(heartbeat.id) ? 'rotate-180' : ''" />
                                </template>
                            </Bouton>
                            <Bouton :desactive="busyId === heartbeat.id" @click="toggleActive(heartbeat)">
                                {{ heartbeat.is_active ? 'Pause' : 'Resume' }}
                            </Bouton>
                            <Bouton @click="openEdit(heartbeat)">Edit</Bouton>
                            <Bouton :desactive="busyId === heartbeat.id" @click="confirmRotate(heartbeat)">
                                Rotate token
                            </Bouton>
                            <Bouton variante="danger" @click="confirmDelete(heartbeat)">Delete</Bouton>
                        </div>
                    </div>

                    <!-- Recent pings -->
                    <div v-if="expanded.has(heartbeat.id)" :id="`heartbeat-pings-${heartbeat.id}`" class="mt-3 border-t border-[var(--bord)] pt-3">
                        <p v-if="heartbeat.pings.length === 0" class="text-sm text-[var(--doux)]">No ping received yet.</p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="ping in heartbeat.pings"
                                :key="ping.id"
                                class="flex flex-wrap items-baseline gap-x-4 gap-y-1 text-sm"
                            >
                                <Etiquette
                                    :ton="etiquetteTon(heartbeatPingState(ping.status).tone)"
                                    point
                                    class="w-20 shrink-0 self-start"
                                >{{ heartbeatPingState(ping.status).label }}</Etiquette>
                                <span class="text-[var(--doux)]">{{ formatDate(ping.created_at) }}</span>
                                <span v-if="ping.duration_seconds !== null" class="text-[var(--doux)]">Duration {{ formatElapsed(ping.duration_seconds) }}</span>
                                <span v-if="ping.size_bytes !== null" class="text-[var(--doux)]">Size {{ formatBytes(ping.size_bytes) }}</span>
                                <span v-if="ping.exit_code !== null" class="text-[var(--doux)]">Exit code {{ ping.exit_code }}</span>
                                <span v-if="ping.message" class="min-w-0 break-words text-[var(--texte)]">&ldquo;{{ ping.message }}&rdquo;</span>
                            </li>
                        </ul>
                    </div>
                </li>
            </ul>
        </GlassCard>

        <GlassCard v-else>
            <EtatVide
                titre="No heartbeats yet"
                texte="A heartbeat is a dead-man switch: your cron job or backup calls a URL when it finishes, and Up alerts you when the call stops arriving or reports a failure. Create one, then add a curl line at the end of the job."
            >
                <template #icone><Icone nom="cloche" taille="lg" /></template>
                <template #action>
                    <Bouton variante="primaire" @click="openCreate">
                        Create your first heartbeat
                    </Bouton>
                </template>
            </EtatVide>
        </GlassCard>
    </div>

    <ConfirmDialog
        v-model:show="showRotateDialog"
        title="Rotate token"
        :message="`Rotate the token for '${toRotate?.name}'? The current token stops working immediately: the job using it is rejected until you update its URL.`"
        confirm-label="Rotate"
        variant="warning"
        @confirm="doRotate"
    />

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete heartbeat"
        :message="`Delete '${toDelete?.name}'? Its ping history is deleted with it and the job will no longer be monitored.`"
        confirm-label="Delete"
        variant="danger"
        @confirm="doDelete"
    />
</template>
