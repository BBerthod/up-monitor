<script setup lang="ts">
import { computed } from 'vue';
import Bouton from './Bouton.vue';

/**
 * Conteneur de filtres posé au-dessus d'un contenu : carte, en-tête fixe (titre, compte, actions) et zone de critères (slot par défaut) qui défile
 * quand elle dépasse `--rk-barre-filtres-hauteur-max` (35dvh, 45dvh à partir de 1024 px), pour ne pas écraser le contenu dessous.
 * `reinitialisable` vrai : le bouton « Réinitialiser » s'affiche et émet `reinitialiser`. Un écouteur `@fermer` fait apparaître le bouton « Fermer ».
 */
const props = withDefaults(
  defineProps<{
    /** Titre affiché en tête, et nom accessible de la barre. */
    titre?: string | undefined;
    /** Résumé du filtre (« 12 sur 48 »), en police mono dans un `role="status"` : il est annoncé quand il change. */
    compte?: string | undefined;
    reinitialisable?: boolean | undefined;
    libelleReinitialiser?: string | undefined;
    libelleFermer?: string | undefined;
    /** Déclaré comme prop pour savoir si l'application écoute `fermer` : sans écouteur, pas de bouton. */
    onFermer?: (() => void) | undefined;
  }>(),
  { titre: undefined, compte: undefined, reinitialisable: false, libelleReinitialiser: 'Réinitialiser', libelleFermer: 'Fermer', onFermer: undefined },
);
const emit = defineEmits<{ reinitialiser: [] }>();
const actions = computed(() => props.reinitialisable || props.onFermer !== undefined);
</script>

<template>
  <section class="carte rk-barre-filtres" :aria-label="titre">
    <div v-if="titre || compte !== undefined || actions" class="rk-barre-filtres-entete">
      <p v-if="titre" class="rk-barre-filtres-titre">{{ titre }}</p>
      <p v-if="compte !== undefined" role="status" class="rk-barre-filtres-compte">{{ compte }}</p>
      <div v-if="actions" class="rk-barre-filtres-actions">
        <Bouton v-if="reinitialisable" taille="petit" @click="emit('reinitialiser')">{{ libelleReinitialiser }}</Bouton>
        <Bouton v-if="onFermer !== undefined" taille="petit" @click="onFermer()">{{ libelleFermer }}</Bouton>
      </div>
    </div>
    <div class="rk-barre-filtres-corps"><slot /></div>
  </section>
</template>
