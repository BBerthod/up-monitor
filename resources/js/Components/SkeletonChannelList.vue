<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
</script>

<template>
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <div class="space-y-2">
                <Squelette largeur="12rem" hauteur="1.75rem" />
                <Squelette largeur="20rem" hauteur="0.875rem" />
            </div>
            <Squelette largeur="7rem" hauteur="2.5rem" />
        </div>

        <div class="space-y-4">
            <div v-for="i in 5" :key="i" class="glass p-4">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <Squelette forme="rond" largeur="0.625rem" />
                        <div class="space-y-2">
                            <Squelette largeur="10rem" hauteur="1rem" />
                            <Squelette largeur="4rem" hauteur="1.25rem" />
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <Squelette largeur="3rem" hauteur="2rem" />
                        <Squelette largeur="3rem" hauteur="2rem" />
                        <Squelette largeur="4rem" hauteur="2rem" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
