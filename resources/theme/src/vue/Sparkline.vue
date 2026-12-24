<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { SparklineProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = defineProps<{
  donnees: SparklineProps['donnees'];
  series: SparklineProps['series'];
  hauteur?: SparklineProps['hauteur'];
  formatValeur?: SparklineProps['formatValeur'];
  libelle?: SparklineProps['libelle'];
  minY?: SparklineProps['minY'];
  maxY?: SparklineProps['maxY'];
  textes?: SparklineProps['textes'];
}>();

</script>
<template>
  <GraphSvg genre="sparkline" :graphique="props" />
</template>
