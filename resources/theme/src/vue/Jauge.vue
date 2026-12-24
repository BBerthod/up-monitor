<script setup lang="ts">

import GraphSvg from './GraphSvg.vue';
import type { JaugeProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = defineProps<{
  donnees: JaugeProps['donnees'];
  series: JaugeProps['series'];
  hauteur?: JaugeProps['hauteur'];
  formatValeur?: JaugeProps['formatValeur'];
  libelle?: JaugeProps['libelle'];
  texteCentre?: JaugeProps['texteCentre'];
  textes?: JaugeProps['textes'];
}>();

</script>
<template>
  <GraphSvg genre="jauge" :graphique="props">
    <template v-if="$slots.centre" #centre>
      <slot name="centre" />
    </template>
  </GraphSvg>
</template>
