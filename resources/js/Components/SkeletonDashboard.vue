<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
</script>

<template>
    <div class="space-y-8">
        <!-- Tier 1: Triage Banner skeleton -->
        <div class="glass overflow-hidden">
            <div class="flex items-center justify-between px-4 py-3 border-b border-white/5">
                <Squelette largeur="8rem" hauteur="1rem" />
                <Squelette largeur="5rem" hauteur="0.75rem" />
            </div>
            <div v-for="i in 2" :key="i" class="flex items-start gap-3 py-3 px-4 border-b border-white/[0.03] last:border-0">
                <Squelette forme="rond" largeur="0.5rem" hauteur="0.5rem" class="mt-2 flex-shrink-0" />
                <Squelette forme="rond" largeur="1.75rem" hauteur="1.75rem" class="flex-shrink-0" />
                <div class="flex-1 space-y-2">
                    <Squelette largeur="70%" hauteur="0.875rem" />
                    <Squelette largeur="40%" hauteur="0.75rem" />
                </div>
            </div>
        </div>

        <!-- Tier 2: Domain health cards skeleton -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div v-for="i in 4" :key="i" class="glass p-5 space-y-4">
                <Squelette largeur="5rem" hauteur="0.75rem" />
                <Squelette largeur="4rem" hauteur="2rem" />
                <Squelette largeur="6rem" hauteur="0.75rem" />
            </div>
        </div>

        <!-- Tier 3: Portfolio health skeleton -->
        <div class="glass p-6 space-y-4">
            <Squelette largeur="8rem" hauteur="1rem" />
            <div v-for="i in 3" :key="i" class="flex items-center gap-4 py-4 border-b border-white/5 last:border-0">
                <Squelette largeur="3.5rem" hauteur="3.5rem" class="rounded-xl flex-shrink-0" />
                <div class="flex-1 space-y-2">
                    <Squelette largeur="50%" hauteur="0.875rem" />
                    <Squelette largeur="30%" hauteur="0.75rem" />
                </div>
            </div>
        </div>
    </div>
</template>
