<script setup lang="ts">
import { Bouton, Icone } from '../../theme/src/vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'

const { showPrompt, install, dismiss } = usePwaInstall()
</script>

<template>
    <Transition
        enter-active-class="transition duration-200 ease-out"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition duration-150 ease-in"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <!-- Thin, closable banner in normal document flow, always placed
             after the page content: it pushes the page taller instead of
             floating over it, so it can never cover a card or a sidebar nav
             item, on any page length or viewport size. -->
        <div
            v-if="showPrompt"
            class="mt-6 flex items-center gap-3 px-3 py-2 rounded-md bg-zinc-900 border border-zinc-800"
            role="banner"
            aria-label="Install app prompt"
        >
            <div class="shrink-0 flex items-center justify-center w-6 h-6 rounded-md bg-zinc-950 border border-zinc-800">
                <Icone nom="fleche-haut" taille="xs" class="text-accent" />
            </div>

            <p class="flex-1 min-w-0 text-xs text-zinc-400">
                <span class="text-zinc-100 font-medium">Install Up</span> for quick access — works offline, no browser chrome.
            </p>

            <Bouton
                variante="primaire"
                taille="petit"
                class="shrink-0"
                aria-label="Install the app"
                @click="install"
            >
                Install
            </Bouton>

            <Bouton
                variante="discret"
                taille="petit"
                class="shrink-0 max-sm:min-w-11"
                aria-label="Dismiss install prompt"
                @click="dismiss"
            >
                <template #icone-avant>
                    <Icone nom="fermer" taille="sm" />
                </template>
            </Bouton>
        </div>
    </Transition>
</template>
