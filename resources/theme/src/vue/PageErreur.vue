<script setup lang="ts">
import { computed, inject } from 'vue';
import { textesErreur } from '../charte/erreurs';
import { CLE_HORS_APPLICATION } from './hors-application';

/**
 * Contenu d'une page d'erreur : code en mono, titre, phrase, puis les actions (emplacement `actions` : retour à l'accueil, nouvel essai).
 * Titre et phrase par défaut viennent de `textesErreur(code)` ; `titre` et `message` les remplacent.
 * Dans `CoqueHorsApplication`, le titre de la page est celui de la coque : passer `textesErreur(code).titre` (ou le sien) à la coque, ce composant n'en rend pas un second.
 * Ailleurs, le titre est un `h1` ; `niveauTitre` change son niveau (2 sous un `h1` déjà présent).
 */
const props = withDefaults(defineProps<{
  code: number;
  titre?: string | undefined;
  message?: string | undefined;
  niveauTitre?: 1 | 2 | 3 | 4;
}>(), { titre: undefined, message: undefined, niveauTitre: 1 });
const texte = computed(() => textesErreur(props.code));
const dansCoque = inject(CLE_HORS_APPLICATION, false);
</script>

<template>
  <div class="rk-page-erreur">
    <p class="rk-page-erreur-code">{{ code }}</p>
    <component :is="`h${niveauTitre}`" v-if="!dansCoque" class="rk-page-erreur-titre">{{ titre ?? texte.titre }}</component>
    <p class="rk-page-erreur-message">{{ message ?? texte.message }}</p>
    <div v-if="$slots.actions" class="rk-page-erreur-actions"><slot name="actions" /></div>
  </div>
</template>
