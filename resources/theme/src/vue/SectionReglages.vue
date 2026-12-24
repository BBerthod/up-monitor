<script setup lang="ts">
import { useId } from 'vue';
/** Section de réglages : titre de niveau 2, description courte et contenu. */
defineProps<{ titre: string; description?: string | undefined }>();
const id = `section-reglages-${useId()}`;
</script>
<template>
  <section class="rk-section-reglages" :aria-labelledby="id"><h2 :id="id">{{ titre }}</h2><p v-if="description" class="rk-reglages-description">{{ description }}</p><slot /></section>
</template>
