<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { GraphBarresHorizontalesProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = withDefaults(defineProps<{
  donnees: GraphBarresHorizontalesProps['donnees'];
  series: GraphBarresHorizontalesProps['series'];
  hauteur?: GraphBarresHorizontalesProps['hauteur'];
  formatValeur?: GraphBarresHorizontalesProps['formatValeur'];
  libelle?: GraphBarresHorizontalesProps['libelle'];
  legende?: GraphBarresHorizontalesProps['legende'];
  textes?: GraphBarresHorizontalesProps['textes'];
}>(), { legende: true });

</script>
<template>
  <GraphSvg genre="horizontal" :graphique="props" />
</template>
