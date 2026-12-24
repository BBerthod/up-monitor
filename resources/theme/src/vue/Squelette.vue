<script setup lang="ts">
import { computed } from 'vue';
import type { FormeSquelette } from './types';

/**
 * Bloc de chargement. `forme` : `texte` (une ligne, ou `lignes` lignes dont la dernière fait 60 %), `bloc` ou `rond` (`largeur` seule donne un disque).
 * Une valeur numérique vaut des pixels. Masqué aux lecteurs d'écran : l'appelant porte `aria-busy` sur la zone qui charge.
 */
const props = withDefaults(defineProps<{ forme?: FormeSquelette | undefined; largeur?: string | number | undefined; hauteur?: string | number | undefined; lignes?: number | undefined }>(), {
  forme: 'bloc',
  largeur: undefined,
  hauteur: undefined,
  lignes: 1,
});

const taille = (v: string | number | undefined): string | undefined => (typeof v === 'number' ? `${v}px` : v);
const largeur = computed(() => taille(props.largeur));
const style = computed(() => ({ '--rk-squelette-largeur': largeur.value, '--rk-squelette-hauteur': taille(props.hauteur) }));
const plusieursLignes = computed(() => props.forme === 'texte' && props.lignes > 1);
</script>

<template>
  <span v-if="plusieursLignes" class="rk-squelette-lignes" aria-hidden="true" :style="{ '--rk-squelette-largeur': largeur }">
    <span v-for="n in lignes" :key="n" class="rk-squelette rk-squelette-texte" :style="{ '--rk-squelette-hauteur': taille(hauteur) }" />
  </span>
  <span v-else class="rk-squelette" :class="`rk-squelette-${forme}`" aria-hidden="true" :style="style" />
</template>
