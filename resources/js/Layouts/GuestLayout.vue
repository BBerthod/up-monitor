<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { BasculeTheme, Marque } from '../../theme/src/vue'
import ReliefBackdrop from '@/Components/ReliefBackdrop.vue'
import { useUpTheme } from '@/Composables/useTheme'

defineProps<{ title?: string }>()

useUpTheme()
</script>

<template>
    <!-- isolate: keeps the z-index:-1 relief above this root's bg-page instead of under it. -->
    <div class="relative isolate min-h-screen overflow-x-clip bg-page text-texte">
        <ReliefBackdrop />

        <div class="relative z-10 flex min-h-screen flex-col items-center justify-center px-4 py-12">
            <div class="absolute right-3 top-3 sm:right-5 sm:top-4">
                <BasculeTheme libelle="Dark mode" tactile class="w-auto bg-[var(--verre-repli)]" />
            </div>

            <div class="w-full max-w-sm">
                <Link href="/" class="menu-marque mb-8 justify-center" aria-label="Up by Radiank">
                    <Marque produit="up" />
                    <span class="menu-nom">up</span>
                    <span class="menu-etiquette !ml-1 !bg-[var(--verre-repli)] !text-doux">Radiank</span>
                </Link>

                <h1 v-if="title" class="mb-4 text-center text-base font-semibold text-zinc-100">{{ title }}</h1>

                <div class="carte p-6 sm:p-8">
                    <slot />
                </div>

                <div class="mt-6 text-center text-sm text-zinc-200">
                    <slot name="footer" />
                </div>
            </div>
        </div>
    </div>
</template>
