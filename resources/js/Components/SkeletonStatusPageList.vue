<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
</script>

<template>
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <div class="space-y-2">
                <Squelette largeur="8rem" hauteur="1.75rem" />
                <Squelette largeur="16rem" hauteur="0.875rem" />
            </div>
            <Squelette largeur="10rem" hauteur="2.5rem" />
        </div>

        <div class="glass overflow-hidden rounded-carte divide-y divide-white/5">
            <div v-for="i in 4" :key="i" class="p-4">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="space-y-3">
                        <div class="flex items-center gap-3">
                            <Squelette largeur="10rem" hauteur="1.25rem" />
                            <Squelette largeur="4rem" hauteur="1.25rem" />
                        </div>
                        <div class="flex items-center gap-3">
                            <Squelette largeur="8rem" hauteur="0.75rem" />
                            <Squelette largeur="2rem" hauteur="0.75rem" />
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <Squelette largeur="4rem" hauteur="2rem" />
                        <Squelette largeur="4rem" hauteur="2rem" />
                        <Squelette largeur="5rem" hauteur="2rem" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
