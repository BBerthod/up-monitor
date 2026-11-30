<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
</script>

<template>
    <div class="space-y-8">
        <div class="flex items-center justify-between">
            <div class="space-y-2">
                <Squelette largeur="6rem" hauteur="1.75rem" />
                <Squelette largeur="12rem" hauteur="0.875rem" />
            </div>
            <Squelette largeur="5rem" hauteur="2rem" />
        </div>

        <div class="flex flex-wrap items-center gap-3 pb-6 border-b border-white/5">
            <Squelette v-for="i in 5" :key="i" largeur="6rem" hauteur="2.5rem" />
        </div>

        <div class="hidden md:grid grid-cols-12 gap-4 text-xs font-semibold uppercase tracking-wider px-4">
            <div class="col-span-1"><Squelette largeur="3rem" hauteur="0.75rem" /></div>
            <div class="col-span-4"><Squelette largeur="4rem" hauteur="0.75rem" /></div>
            <div class="col-span-2"><Squelette largeur="3rem" hauteur="0.75rem" /></div>
            <div class="col-span-3"><Squelette largeur="3rem" hauteur="0.75rem" /></div>
            <div class="col-span-2 text-right"><Squelette largeur="4rem" hauteur="0.75rem" class="ml-auto" /></div>
        </div>

        <div class="space-y-1">
            <div v-for="i in 8" :key="i" class="grid grid-cols-1 md:grid-cols-12 gap-4 items-center py-3 px-4 border-b border-white/5">
                <div class="col-span-1">
                    <Squelette forme="rond" largeur="0.625rem" />
                </div>
                <div class="col-span-4 space-y-2">
                    <Squelette largeur="10rem" hauteur="0.875rem" />
                    <Squelette largeur="3rem" hauteur="0.625rem" />
                </div>
                <div class="col-span-2">
                    <Squelette largeur="5rem" hauteur="1.25rem" />
                </div>
                <div class="col-span-3">
                    <Squelette largeur="8rem" hauteur="0.875rem" />
                </div>
                <div class="col-span-2 text-right">
                    <Squelette largeur="4rem" hauteur="0.875rem" class="ml-auto" />
                </div>
            </div>
        </div>
    </div>
</template>
