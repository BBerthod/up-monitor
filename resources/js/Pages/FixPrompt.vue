<script setup lang="ts">
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../theme/src/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/PageHeader.vue'
import BackLink from '@/Components/BackLink.vue'
import GlassCard from '@/Components/GlassCard.vue'
import CopyButton from '@/Components/CopyButton.vue'

defineOptions({ layout: AppLayout })

interface RepoContext {
    url: string
    branch: string | null
    app_id: string | null
    app_name: string | null
}

// What failed when no HTTP response came back (timeout, DNS, refused, TLS…).
interface NetworkErrorDetail {
    type: string
    errno: number | null
    message: string
    timings_ms?: Partial<Record<'namelookup' | 'connect' | 'appconnect' | 'total', number>>
}

const props = defineProps<{
    kind: 'incident' | 'insight'
    title: string
    prompt: string
    site: string
    repo: RepoContext | null
    responseBodyExcerpt?: string | null
    networkErrorDetail?: NetworkErrorDetail | null
    [key: string]: unknown
}>()

// Large copy button with its own feedback state (CopyButton is icon-only; we want
// a labelled button here, so we replicate the same clipboard logic).
const copied = ref(false)

const copyPrompt = async () => {
    try {
        await navigator.clipboard.writeText(props.prompt)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        // Fallback: silently ignore
    }
}

// Plain-text rendering of the network error detail for the <pre> block.
const networkErrorText = (detail: NetworkErrorDetail): string => {
    const lines = [detail.errno !== null ? `${detail.type} (curl ${detail.errno})` : detail.type, detail.message]
    const labels = { namelookup: 'DNS', connect: 'connect', appconnect: 'TLS', total: 'total' } as const
    const timings = detail.timings_ms
        ? (Object.keys(labels) as (keyof typeof labels)[])
            .filter((phase) => detail.timings_ms?.[phase] !== undefined)
            .map((phase) => `${labels[phase]} ${detail.timings_ms?.[phase]} ms`)
        : []
    if (timings.length) lines.push(timings.join(' · '))
    return lines.join('\n')
}

const backHref = props.kind === 'incident'
    ? route('incidents.index')
    : route('dashboard')

// One-shot terminal command: clone (when the repo is known) and hand the
// prompt straight to a claude session — copy, paste, done.
const shellQuote = (value: string) => "'" + value.replace(/'/g, "'\\''") + "'"

const terminalCommand = () => {
    const claudeCall = 'claude ' + shellQuote(props.prompt)

    if (!props.repo) return claudeCall

    const branch = props.repo.branch ? ` --branch ${props.repo.branch}` : ''

    return `d=$(mktemp -d) && git clone${branch} --depth 1 ${props.repo.url} "$d" && cd "$d" && ${claudeCall}`
}

const copiedCommand = ref(false)

const copyCommand = async () => {
    try {
        await navigator.clipboard.writeText(terminalCommand())
        copiedCommand.value = true
        setTimeout(() => { copiedCommand.value = false }, 2000)
    } catch {
        // Fallback: silently ignore
    }
}
</script>

<template>
    <Head :title="title" />

    <div class="space-y-6">
        <PageHeader
            :title="title"
            description="Copy this prompt into Claude Code to investigate and fix it."
        />

        <BackLink :href="backHref" :label="kind === 'incident' ? 'Back to Incidents' : 'Back to Dashboard'" />

        <GlassCard>
            <!-- Meta row: site badge + repo -->
            <div class="flex flex-wrap items-start justify-between gap-4 mb-5">
                <div class="flex flex-wrap items-center gap-3">
                    <!-- Site badge -->
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs font-mono font-medium bg-transparent text-zinc-400 border border-zinc-800">
                        <Icone nom="globe" taille="xs" />
                        {{ site }}
                    </span>

                    <!-- Repo -->
                    <template v-if="repo">
                        <div class="flex items-center gap-1.5 px-2.5 py-1 rounded bg-transparent border border-zinc-800 text-xs font-mono text-zinc-400">
                            <svg class="w-3 h-3 flex-shrink-0 text-[var(--doux)]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M9 19c-5 1.5-5-2.5-7-3m14 6v-3.87a3.37 3.37 0 0 0-.94-2.61c3.14-.35 6.44-1.54 6.44-7A5.44 5.44 0 0 0 20 4.77 5.07 5.07 0 0 0 19.91 1S18.73.65 16 2.48a13.38 13.38 0 0 0-7 0C6.27.65 5.09 1 5.09 1A5.07 5.07 0 0 0 5 4.77a5.44 5.44 0 0 0-1.5 3.78c0 5.42 3.3 6.61 6.44 7A3.37 3.37 0 0 0 9 18.13V22"/>
                            </svg>
                            <span class="truncate max-w-[240px]">{{ repo.url }}</span>
                            <span v-if="repo.branch" class="text-zinc-600">·</span>
                            <span v-if="repo.branch" class="text-[var(--doux)]">{{ repo.branch }}</span>
                            <CopyButton :text="repo.url" size="sm" />
                        </div>
                    </template>
                    <template v-else>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded text-xs bg-alerte-fond text-alerte border border-alerte/30">
                            <Icone nom="alerte" taille="xs" class="flex-shrink-0" />
                            Repository not resolved — specify it manually in the prompt.
                        </span>
                    </template>
                </div>

                <!-- Primary copy button -->
                <Bouton
                    variante="primaire"
                    @click="copyPrompt"
                    :aria-label="copied ? 'Prompt copied!' : 'Copy prompt to clipboard'"
                >
                    <template #icone-avant>
                        <Transition
                            enter-active-class="transition ease-out duration-150"
                            enter-from-class="opacity-0 scale-75"
                            enter-to-class="opacity-100 scale-100"
                            leave-active-class="transition ease-in duration-100"
                            leave-from-class="opacity-100 scale-100"
                            leave-to-class="opacity-0 scale-75"
                            mode="out-in"
                        >
                            <Icone v-if="copied" key="check" nom="coche" taille="sm" />
                            <Icone v-else key="copy" nom="copier" taille="sm" />
                        </Transition>
                    </template>
                    {{ copied ? 'Copied!' : 'Copy prompt' }}
                </Bouton>
            </div>

            <!-- One-shot terminal command -->
            <div class="mb-5 flex items-center gap-3 rounded-lg bg-zinc-900 border border-white/5 px-4 py-3">
                <div class="flex-1 min-w-0">
                    <p class="text-xs font-semibold uppercase tracking-wider text-texte mb-1">Terminal one-liner</p>
                    <p class="font-mono text-xs text-texte truncate">{{ terminalCommand() }}</p>
                </div>
                <Bouton taille="petit" class="shrink-0" @click="copyCommand">
                    {{ copiedCommand ? 'Copied!' : 'Copy command' }}
                </Bouton>
            </div>

            <!-- 5xx response body excerpt: what the failing server said (first 2 KB, plain text) -->
            <div v-if="responseBodyExcerpt" class="mb-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-texte mb-1">Response body (5xx, first 2 KB)</p>
                <pre class="font-mono text-xs text-texte bg-zinc-900 rounded-lg p-4 whitespace-pre-wrap break-words border border-white/5 max-h-64 overflow-y-auto">{{ responseBodyExcerpt }}</pre>
            </div>

            <!-- Network error detail: why no HTTP response came back (type, curl message, timings) -->
            <div v-if="networkErrorDetail" class="mb-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-texte mb-1">Network error (no HTTP response)</p>
                <pre class="font-mono text-xs text-texte bg-zinc-900 rounded-lg p-4 whitespace-pre-wrap break-words border border-white/5 max-h-64 overflow-y-auto">{{ networkErrorText(networkErrorDetail) }}</pre>
            </div>

            <!-- Prompt block -->
            <pre class="font-mono text-sm text-texte bg-zinc-900 rounded-lg p-4 whitespace-pre-wrap break-words border border-white/5 max-h-[60vh] overflow-y-auto leading-relaxed scrollbar-thin scrollbar-track-transparent scrollbar-thumb-white/10">{{ prompt }}</pre>

            <!-- Footer hint -->
            <p class="mt-4 text-xs text-zinc-600">
                Paste this prompt into a <span class="font-mono text-[var(--doux)]">claude</span> session opened at the repository root. Claude Code will read the relevant files and propose fixes.
            </p>
        </GlassCard>
    </div>
</template>
