<script setup lang="ts">
import { Squelette } from '../../theme/src/vue'
// Same card, paddings and row structure as the loaded list in Pages/Monitors/Index.vue (select-all
// row, 20px checkbox in its 44px target below 640px, status dot, name and URL, metrics column), so
// the rows do not jump when the data arrives.
</script>

<template>
    <div class="glass overflow-clip rounded-carte" aria-busy="true">
        <div class="flex flex-col">
            <!-- Select-all row -->
            <div class="flex items-center gap-3 py-1 px-4 sm:px-2 mb-1 border-b border-[var(--bord)] max-sm:[&_.rk-choix]:min-h-11">
                <div class="rk-champ">
                    <div class="rk-choix">
                        <Squelette largeur="20px" hauteur="20px" class="shrink-0" />
                        <Squelette forme="texte" largeur="4.5rem" hauteur="0.75rem" />
                    </div>
                </div>
            </div>

            <div v-for="i in 5" :key="i" class="flex items-center py-4 border-b border-[var(--bord)] px-4 sm:px-2 gap-3">
                <div class="flex items-center gap-3 flex-1 min-w-0">
                    <div class="shrink-0 max-sm:-ml-3 max-sm:-mr-2 max-sm:w-11 max-sm:[&_.rk-choix]:min-h-11 max-sm:[&_.rk-choix]:justify-center">
                        <div class="rk-champ">
                            <div class="rk-choix">
                                <Squelette largeur="20px" hauteur="20px" class="shrink-0" />
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between flex-1 min-w-0">
                        <div class="flex items-center gap-4 min-w-0">
                            <div class="flex items-center justify-center w-4 h-4 shrink-0">
                                <Squelette forme="rond" largeur="0.625rem" />
                            </div>
                            <div class="min-w-0">
                                <div class="flex h-[21px] items-center">
                                    <Squelette forme="texte" largeur="8rem" hauteur="0.875rem" />
                                </div>
                                <div class="flex h-4 items-center">
                                    <Squelette forme="texte" largeur="12rem" hauteur="0.625rem" />
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-3 sm:gap-8 md:gap-12 shrink-0 ml-2 sm:ml-4">
                            <div class="hidden md:flex justify-end w-20">
                                <Squelette largeur="3rem" hauteur="0.875rem" />
                            </div>
                            <div class="hidden sm:flex justify-end w-16">
                                <Squelette largeur="2.5rem" hauteur="0.875rem" />
                            </div>
                            <div class="flex justify-end sm:w-16">
                                <Squelette largeur="2rem" hauteur="0.75rem" />
                            </div>
                            <Squelette largeur="14px" hauteur="14px" />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
