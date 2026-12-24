<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { GraphBarresProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = withDefaults(defineProps<{
  donnees: GraphBarresProps['donnees'];
  series: GraphBarresProps['series'];
  hauteur?: GraphBarresProps['hauteur'];
  formatValeur?: GraphBarresProps['formatValeur'];
  libelle?: GraphBarresProps['libelle'];
  legende?: GraphBarresProps['legende'];
  textes?: GraphBarresProps['textes'];
}>(), { legende: true });

</script>
<template>
  <GraphSvg genre="barres" :graphique="props" />
</template>
