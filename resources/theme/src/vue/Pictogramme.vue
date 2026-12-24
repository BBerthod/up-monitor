<script setup lang="ts">
import { computed } from 'vue';
import { ICONES } from '../charte/icones';

/** Pictogrammes internes des composants (trait de 2, repère de 24), décoratifs. Les tracés viennent du catalogue `ICONES` ; les icônes des entrées de navigation viennent de l'application. */
const props = defineProps<{ nom: string }>();
const forme = computed(() => (ICONES as Record<string, string>)[props.nom] ?? '');
</script>

<template>
  <svg class="rk-icone" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" v-html="forme" />
</template>
