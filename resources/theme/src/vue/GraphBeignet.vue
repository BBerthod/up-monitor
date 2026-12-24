<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { GraphBeignetProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = withDefaults(defineProps<{
  donnees: GraphBeignetProps['donnees'];
  series: GraphBeignetProps['series'];
  hauteur?: GraphBeignetProps['hauteur'];
  formatValeur?: GraphBeignetProps['formatValeur'];
  libelle?: GraphBeignetProps['libelle'];
  libelleTotal?: GraphBeignetProps['libelleTotal'];
  legende?: GraphBeignetProps['legende'];
  textes?: GraphBeignetProps['textes'];
}>(), { legende: true });

</script>
<template>
  <GraphSvg genre="beignet" :graphique="props" />
</template>
