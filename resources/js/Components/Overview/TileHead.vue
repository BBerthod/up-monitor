<script setup lang="ts">
// Header of an Overview tile: a tinted icon pill, the title and, pushed right, a short mention or
// a status badge. One line, always: the title keeps its width and the mention is cut with an ellipsis.
import { Icone, type NomIcone } from '../../../theme/src/vue'

defineProps<{
    id: string
    titre: string
    icone: NomIcone
    /** Name of a `--teinte-*` token of the theme: or, ciel, corail, sauge, lilas, ardoise. */
    teinte: 'or' | 'ciel' | 'corail' | 'sauge' | 'lilas' | 'ardoise'
}>()
</script>

<template>
    <div class="mb-3 flex min-w-0 items-center gap-2">
        <span
            class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full"
            :style="{
                background: `color-mix(in srgb, var(--teinte-${teinte}) 22%, transparent)`,
                color: `var(--teinte-${teinte}-texte)`,
            }"
            aria-hidden="true"
        >
            <Icone :nom="icone" taille="sm" />
        </span>
        <h2 :id="id" class="shrink-0 whitespace-nowrap text-sm font-medium">{{ titre }}</h2>
        <div class="ml-auto flex min-w-0 items-center justify-end"><slot /></div>
    </div>
</template>
