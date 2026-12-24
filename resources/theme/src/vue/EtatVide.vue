<script setup lang="ts">
import Pictogramme from './Pictogramme.vue';

/** État vide : pictogramme discret (emplacement `icone`, une boîte vide par défaut), titre, texte facultatif et zone d'action (emplacement `action`). */
defineProps<{ titre: string; texte?: string | undefined }>();
</script>

<template>
  <div class="rk-etat-vide">
    <div class="rk-etat-vide-icone" aria-hidden="true"><slot name="icone"><Pictogramme nom="vide" /></slot></div>
    <p class="rk-etat-vide-titre">{{ titre }}</p>
    <p v-if="texte" class="rk-etat-vide-texte">{{ texte }}</p>
    <div v-if="$slots.action" class="rk-etat-vide-action"><slot name="action" /></div>
  </div>
</template>
