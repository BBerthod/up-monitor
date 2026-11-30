<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { Marque } from '../../theme/src/vue'
import ReliefBackdrop from '@/Components/ReliefBackdrop.vue'
import { applyTheme } from '@/Composables/useTheme'

// Inertia hands every page prop to the persistent layout; only the theme and timestamp are used here.
const props = defineProps<{
    theme?: 'dark' | 'light' | 'auto'
    statusPage?: { theme?: 'dark' | 'light' | 'auto' }
    generated_at?: string
}>()

// `app.blade.php` already set the theme before first paint (full page load).
// This keeps it right on client-side navigation, and follows the visitor's
// system live when the page's setting is "auto". It never touches `up-theme`,
// the console preference.
const setting = computed(() => props.theme ?? props.statusPage?.theme ?? 'dark')

// Also keeps <meta name="theme-color"> on the effective theme.
const apply = applyTheme

let media: MediaQueryList | null = null
// The design system's theme state (created by the console layouts, kept for the whole session) also
// listens to the system scheme and re-applies the console preference on every change. The page
// therefore re-asserts its own theme on that same event, whatever its setting: its listener is
// registered after the singleton's, so it runs last.
const sync = () => apply(setting.value === 'auto' ? (media?.matches ? 'light' : 'dark') : setting.value)
let previous: 'dark' | 'light' = 'dark'

onMounted(() => {
    previous = document.documentElement.dataset.theme === 'light' ? 'light' : 'dark'
    media = window.matchMedia('(prefers-color-scheme: light)')
    sync()
    media.addEventListener('change', sync)
})
onBeforeUnmount(() => {
    media?.removeEventListener('change', sync)
    apply(previous)
})

const updatedAt = computed(() => {
    if (!props.generated_at) return null
    return new Intl.DateTimeFormat('en-GB', {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZone: 'UTC',
    }).format(new Date(props.generated_at))
})
</script>

<template>
    <!-- isolate: keeps the z-index:-1 relief above this root's bg-page instead of under it. -->
    <div class="status-page relative isolate min-h-screen overflow-x-clip bg-page font-sans text-texte antialiased">
        <ReliefBackdrop />

        <div class="relative z-10 mx-auto max-w-3xl px-4 py-10 sm:px-6 sm:py-14">
            <main>
                <slot />
            </main>

            <footer class="mt-12 flex flex-wrap items-center justify-center gap-x-2 gap-y-1 border-t border-bord pt-6 text-sm text-zinc-200">
                <template v-if="updatedAt">
                    <span>Last updated <time :datetime="generated_at" class="font-mono tabular-nums">{{ updatedAt }} UTC</time></span>
                    <span aria-hidden="true">·</span>
                </template>
                <span class="inline-flex items-center gap-1.5">
                    Powered by
                    <Marque produit="up" :taille="20" />
                    <span class="font-medium text-zinc-200">up</span>
                </span>
            </footer>
        </div>
    </div>
</template>
