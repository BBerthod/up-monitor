<script setup lang="ts">
import { computed } from 'vue';
import { tonVariation, formaterVariation } from '../charte/variation';
const props = withDefaults(defineProps<{
  valeur: number | null; format?: 'pourcent' | 'nombre'; locale?: string; reference?: string;
  sens?: 'hausse-favorable' | 'baisse-favorable'; libelleIndisponible?: string;
}>(), { format: 'pourcent', locale: 'fr-CH', sens: 'hausse-favorable', libelleIndisponible: '—' });
const ton = computed(() => tonVariation(props.valeur, props.sens));
const texte = computed(() => props.valeur === null ? props.libelleIndisponible : formaterVariation(props.valeur, props.format, props.locale));
</script>
<template>
  <span class="rk-variation" :class="`rk-variation-${ton}`"><span v-if="valeur !== null && valeur !== 0" class="rk-variation-direction" aria-hidden="true">{{ valeur > 0 ? '▲' : '▼' }}</span>{{ texte }}<span v-if="reference" class="rk-sr"> {{ reference }}</span></span>
</template>
