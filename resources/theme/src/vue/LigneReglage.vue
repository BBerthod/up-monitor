<script setup lang="ts">
/** Libellé à gauche et contrôle à droite, empilés sous 640 px. `pour` est l'identifiant du contrôle. */
defineProps<{ libelle: string; description?: string | undefined; pour?: string | undefined }>();
</script>
<template>
  <div class="rk-ligne-reglage"><div class="rk-reglages-texte"><component :is="pour !== undefined ? 'label' : 'span'" class="rk-reglage-libelle" :for="pour">{{ libelle }}</component><p v-if="description" class="rk-reglages-description">{{ description }}</p></div><div class="rk-reglage-controle"><slot /></div></div>
</template>
