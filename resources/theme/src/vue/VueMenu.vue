<script setup lang="ts">
import { provide } from 'vue';
import Pictogramme from './Pictogramme.vue';
import { CLE_DANS_VUE_MENU, utiliserMenuActions } from './menu-actions';

/** Sous-vue d'un `MenuActions` : affichée à la place de la vue principale quand une entrée l'ouvre (`ouvre`), avec un bouton « Retour » en tête. */
withDefaults(
  defineProps<{
    /** Identifiant que `EntreeMenu` donne à sa prop `ouvre`. */
    id: string;
    /** Titre de la sous-vue, sous le bouton « Retour ». */
    titre: string;
    /** Vue de formulaire : des champs de saisie y côtoient les entrées. Tab circule dans le panneau, les flèches, Début et Fin laissent les champs tranquilles, le focus initial va au premier champ. */
    formulaire?: boolean | undefined;
  }>(),
  { formulaire: false },
);
const menu = utiliserMenuActions();
provide(CLE_DANS_VUE_MENU, true);
</script>

<template>
  <div v-if="menu.vue.value === id" class="rk-menu-actions-vue" :data-formulaire="formulaire ? '' : undefined">
    <button type="button" role="menuitem" :tabindex="-1" class="rk-menu-actions-entree" @click="menu.retour()">
      <span class="rk-menu-actions-precedent" aria-hidden="true"><Pictogramme nom="chevron" /></span>
      <span class="rk-menu-actions-texte"><span class="rk-menu-actions-libelle">{{ menu.libelleRetour.value }}</span></span>
    </button>
    <div role="group" :aria-label="titre" class="rk-menu-actions-groupe">
      <p class="menu-rubrique" aria-hidden="true">{{ titre }}</p>
      <slot />
    </div>
  </div>
</template>
