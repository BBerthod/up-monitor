<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { GraphFluxEmpileProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = withDefaults(defineProps<{
  donnees: GraphFluxEmpileProps['donnees'];
  series: GraphFluxEmpileProps['series'];
  hauteur?: GraphFluxEmpileProps['hauteur'];
  formatValeur?: GraphFluxEmpileProps['formatValeur'];
  libelle?: GraphFluxEmpileProps['libelle'];
  legende?: GraphFluxEmpileProps['legende'];
  textes?: GraphFluxEmpileProps['textes'];
}>(), { legende: true });

</script>
<template>
  <GraphSvg genre="flux" :graphique="props" />
</template>
