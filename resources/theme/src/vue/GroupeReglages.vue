<script setup lang="ts">
import Carte from './Carte.vue';
/** Carte de réglages ; ses lignes sont séparées par un filet. */
defineProps<{ titre?: string | undefined }>();
</script>
<template>
  <Carte class="rk-groupe-reglages" :titre="titre" :niveau-titre="3"><div class="rk-groupe-reglages-lignes"><slot /></div></Carte>
</template>
