<script setup lang="ts">
import { computed } from 'vue';
import { ICONES, type NomIcone } from '../charte/icones';
import type { TailleIcone } from '../charte/jetons';

/** Icône du catalogue `ICONES` (trait de 2, `currentColor`). Sans `libelle` elle est décorative ; avec `libelle` elle devient une image nommée. */
const props = withDefaults(defineProps<{ nom: NomIcone; taille?: TailleIcone; libelle?: string }>(), { taille: 'md' });
const forme = computed(() => (ICONES as Record<string, string>)[props.nom] ?? '');
</script>

<template>
  <svg
    :class="['rk-icone', `rk-icone-${taille}`]"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="2"
    stroke-linecap="round"
    stroke-linejoin="round"
    :role="libelle ? 'img' : undefined"
    :aria-label="libelle || undefined"
    :aria-hidden="libelle ? undefined : 'true'"
    focusable="false"
    v-html="forme"
  />
</template>
