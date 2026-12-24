<script setup lang="ts">
import { computed } from 'vue';
import { marqueSvg } from '../charte/logo';

/** Marque d'un produit (Radiank, Ecryn, Up, Tascinx) : tuile, tuile pleine ou signe seul. Décorative : le lien ou le titre qui l'entoure porte le nom. */
const props = withDefaults(
  defineProps<{
    produit: 'radiank' | 'ecryn' | 'up' | 'tascinx';
    taille?: number | undefined;
    accent?: string | undefined;
    variante?: 'tuile' | 'pleine' | 'signe' | undefined;
  }>(),
  // Sans accent, la charte choisit : or des traits pour le point, aplat d'or pour la tuile pleine.
  { taille: 30, variante: 'tuile' },
);
const svg = computed(() =>
  marqueSvg(props.produit, { accent: props.accent, taille: Number.isFinite(props.taille) && props.taille > 0 ? props.taille : 30, variante: props.variante }),
);
</script>

<template>
  <span class="rk-marque" :data-produit="produit" style="display: inline-flex; flex: none" aria-hidden="true" v-html="svg" />
</template>
