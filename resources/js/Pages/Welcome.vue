<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { BasculeTheme, Icone, Marque, type NomIcone } from '../../theme/src/vue'
import { useUpTheme } from '@/Composables/useTheme'

defineProps<{
    brandUrl?: string | null
}>()

defineOptions({ layout: false })

useUpTheme()

const features = [
    {
        title: 'HTTP Monitoring',
        text: 'Monitor websites and APIs with status code, keyword and SSL certificate checks.',
        icone: 'globe' as NomIcone,
    },
    {
        title: 'Ping, Port & DNS',
        text: 'ICMP ping, TCP port and DNS record checks for complete infrastructure coverage.',
        icone: 'fleche-droite' as NomIcone,
    },
    {
        title: 'Instant Alerts',
        text: 'Get notified via email, Slack, Discord, Telegram or webhook when something goes wrong.',
        icone: 'cloche' as NomIcone,
    },
    {
        title: 'Status Pages',
        text: 'Public status pages to keep your users informed about service availability.',
        icone: 'page-web' as NomIcone,
    },
]
</script>

<template>
    <Head title="Up by Radiank" />

    <div class="relative flex min-h-screen flex-col overflow-x-clip bg-page text-texte">
        <main class="relative z-10 mx-auto flex w-full max-w-3xl flex-1 flex-col justify-center px-4 py-16 sm:px-6">
            <!-- Brand -->
            <div class="mb-10 flex items-center justify-between">
                <div class="menu-marque" aria-label="Up by Radiank" role="img">
                    <Marque produit="up" />
                    <span class="menu-nom">up</span>
                    <span class="menu-etiquette !ml-1 !bg-[var(--surface)] !text-doux">Radiank</span>
                </div>
                <BasculeTheme libelle="Dark mode" tactile class="w-auto bg-[var(--surface)]" />
            </div>

            <!-- Hero: text lives on a card, never on the page background. -->
            <div class="carte p-6 sm:p-8">
                <h1 class="text-2xl sm:text-[32px] sm:leading-10 font-semibold text-[var(--texte)] max-w-xl">
                    Open-source uptime monitoring
                </h1>
                <p class="mt-4 text-base text-[var(--texte)] max-w-xl">
                    Monitor your websites, APIs and services. Get instant alerts when things go down. Self-hosted and free.
                </p>

                <!-- CTA -->
                <div class="mt-8 flex flex-col sm:flex-row gap-3">
                    <Link :href="route('login')" class="rk-bouton rk-bouton-primaire rk-bouton-moyen">
                        Sign in
                    </Link>
                    <a
                        href="https://github.com/BBerthod/up"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rk-bouton rk-bouton-secondaire rk-bouton-moyen"
                    >
                        View on GitHub
                    </a>
                </div>
            </div>

            <!-- Features -->
            <section class="mt-16" aria-labelledby="features-title">
                <h2 id="features-title" class="mb-3 text-xs font-medium text-[var(--doux)]">What it watches</h2>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4">
                    <div
                        v-for="(f, i) in features"
                        :key="f.title"
                        :class="['carte p-5', `encoche encoche-cat-${i + 1}`]"
                    >
                        <div class="flex items-center gap-2 mb-2">
                            <Icone :nom="f.icone" taille="sm" class="text-accent" />
                            <h3 class="text-sm font-medium text-[var(--texte)]">{{ f.title }}</h3>
                        </div>
                        <p class="text-sm text-[var(--doux)]">{{ f.text }}</p>
                    </div>
                </div>
            </section>
        </main>

        <!-- Footer -->
        <footer class="relative z-10 border-t border-bord bg-[var(--surface)]">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 py-5 flex items-center justify-between gap-4 text-sm text-[var(--doux)]">
                <a
                    v-if="brandUrl"
                    :href="brandUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-2 hover:text-[var(--texte)] transition-colors"
                >
                    <span>by</span>
                    <span class="font-medium text-[var(--texte)]">Radiank</span>
                </a>
                <a
                    href="https://github.com/BBerthod/up"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="ml-auto hover:text-[var(--texte)] transition-colors"
                >
                    GitHub
                </a>
            </div>
        </footer>
    </div>
</template>
