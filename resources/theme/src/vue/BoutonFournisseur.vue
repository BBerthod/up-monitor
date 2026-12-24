<script setup lang="ts">
import Bouton from './Bouton.vue';

/**
 * Bouton secondaire pleine largeur, de 44 px, pour une autre méthode de connexion : fournisseur d'identité, lien magique, clé d'accès.
 * L'emplacement `icone` reçoit un pictogramme de 20 px. `href`, `type`, `charge`, `desactive` et `@click` passent à `Bouton` par héritage d'attributs
 * (aucune prop propre : une prop absente ne serait pas transmise proprement sous `exactOptionalPropertyTypes`). `variante`, `taille` et `bloc` sont figés.
 */
</script>

<template>
  <Bouton class="rk-bouton-fournisseur" variante="secondaire" taille="large" bloc>
    <template v-if="$slots.icone" #icone-avant><slot name="icone" /></template>
    <slot />
  </Bouton>
</template>
