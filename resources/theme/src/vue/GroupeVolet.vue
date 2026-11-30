<script setup lang="ts">
import { useId } from 'vue';

/** Groupe d'éléments du volet d'une `Modale` (propriétés, actions), avec un titre facultatif (capitales, nom accessible du groupe). */
defineProps<{ titre?: string | undefined }>();
const id = `groupe-volet-${useId()}`;
</script>

<template>
  <div :role="titre ? 'group' : undefined" :aria-labelledby="titre ? id : undefined" class="rk-volet-groupe">
    <h3 v-if="titre" :id="id" class="rk-volet-titre">{{ titre }}</h3>
    <slot />
  </div>
</template>
