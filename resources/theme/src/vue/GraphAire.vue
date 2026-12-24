<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { GraphAireProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = withDefaults(defineProps<{
  donnees: GraphAireProps['donnees'];
  series: GraphAireProps['series'];
  hauteur?: GraphAireProps['hauteur'];
  formatValeur?: GraphAireProps['formatValeur'];
  libelle?: GraphAireProps['libelle'];
  periodes?: GraphAireProps['periodes'];
  reperes?: GraphAireProps['reperes'];
  minY?: GraphAireProps['minY'];
  maxY?: GraphAireProps['maxY'];
  legende?: GraphAireProps['legende'];
  textes?: GraphAireProps['textes'];
}>(), { legende: true });

</script>
<template>
  <GraphSvg genre="aire" :graphique="props" />
</template>
