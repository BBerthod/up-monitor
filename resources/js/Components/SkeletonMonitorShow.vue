<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
</script>

<template>
    <div class="space-y-6">
        <Squelette largeur="8rem" hauteur="1.5rem" />

        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="space-y-3">
                <div class="flex items-center gap-3">
                    <Squelette largeur="12rem" hauteur="2rem" />
                    <Squelette largeur="4rem" hauteur="1.5rem" />
                </div>
                <Squelette largeur="20rem" hauteur="1rem" />
            </div>
            <div class="flex items-center gap-3">
                <Squelette largeur="4rem" hauteur="2.5rem" />
                <Squelette largeur="5rem" hauteur="2.5rem" />
                <Squelette largeur="5rem" hauteur="2.5rem" />
            </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div v-for="i in 4" :key="i" class="glass p-4 space-y-2">
                <Squelette largeur="4rem" hauteur="0.75rem" />
                <Squelette largeur="5rem" hauteur="1.5rem" />
            </div>
        </div>

        <div class="glass p-6 space-y-4">
            <Squelette largeur="10rem" hauteur="1.25rem" />
            <Squelette largeur="100%" hauteur="12rem" />
        </div>

        <div class="glass p-6 space-y-4">
            <Squelette largeur="12rem" hauteur="1.25rem" />
            <div class="grid grid-cols-12 gap-2">
                <div v-for="i in 365" :key="i" class="aspect-square">
                    <Squelette class="size-full rounded-none" />
                </div>
            </div>
        </div>

        <div class="glass p-6 space-y-4">
            <Squelette largeur="10rem" hauteur="1.25rem" />
            <div class="grid grid-cols-4 gap-4">
                <div v-for="i in 4" :key="i" class="text-center space-y-2">
                    <Squelette largeur="3rem" hauteur="2rem" class="mx-auto" />
                    <Squelette largeur="2.5rem" hauteur="0.625rem" class="mx-auto" />
                </div>
            </div>
        </div>

        <div class="glass p-6 space-y-4">
            <Squelette largeur="8rem" hauteur="1.25rem" />
            <div class="space-y-3">
                <div v-for="i in 3" :key="i" class="flex items-center justify-between py-3 border-b border-[var(--bord)]">
                    <div class="flex items-center gap-3">
                        <Squelette largeur="5rem" hauteur="1.5rem" />
                    </div>
                    <div class="flex items-center gap-8">
                        <Squelette largeur="6rem" hauteur="0.875rem" />
                        <Squelette largeur="5rem" hauteur="0.875rem" />
                        <Squelette largeur="4rem" hauteur="0.875rem" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
