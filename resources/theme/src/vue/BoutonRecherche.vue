<script setup lang="ts">
import Pictogramme from './Pictogramme.vue';

/**
 * Déclencheur de recherche de la coque : loupe, libellé et raccourci ⌘K. Interne : le menu latéral et l'en-tête d'ordinateur rendent le même bouton.
 * `rechercher` reçoit le bouton réellement cliqué, pour que l'application y ancre son panneau et y rende le focus.
 */
defineProps<{ libelle: string; titre?: string | undefined }>();
defineEmits<{ rechercher: [declencheur: HTMLElement] }>();
</script>

<template>
  <button
    type="button"
    class="champ-recherche rk-menu-recherche"
    :aria-label="libelle"
    aria-keyshortcuts="Meta+K Control+K"
    :title="titre"
    @click="$emit('rechercher', $event.currentTarget as HTMLElement)"
  >
    <Pictogramme nom="recherche" />
    <span class="rk-libelle">{{ libelle }}</span>
    <kbd aria-hidden="true">⌘K</kbd>
  </button>
</template>
