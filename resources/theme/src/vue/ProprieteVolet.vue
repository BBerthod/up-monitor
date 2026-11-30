<script setup lang="ts">
import { useId } from 'vue';

/** Une propriété du volet : un libellé et sa valeur (le slot : texte, étiquette, contrôle). Le libellé nomme le groupe qui porte la valeur. */
defineProps<{ libelle: string }>();
const id = `propriete-volet-${useId()}`;
</script>

<template>
  <div role="group" :aria-labelledby="id" class="rk-volet-propriete">
    <span :id="id" class="rk-volet-propriete-libelle">{{ libelle }}</span>
    <div class="rk-volet-propriete-valeur"><slot /></div>
  </div>
</template>
