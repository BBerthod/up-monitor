<script setup lang="ts">
import { computed } from 'vue';
import GraphSvg from './GraphSvg.vue';
import type { GanttProps } from '../graphiques/props';

// Les clés restent locales pour compiler sans TypeScript côté application ; chaque type vient du contrat partagé.
const props = defineProps<{
  donnees: GanttProps['donnees'];
  series: GanttProps['series'];
  hauteur?: GanttProps['hauteur'];
  formatValeur?: GanttProps['formatValeur'];
  libelle?: GanttProps['libelle'];
  aujourdHui?: GanttProps['aujourdHui'];
  textes?: GanttProps['textes'];
}>();
const graphique = computed(() => ({ ...props, donnees: props.donnees.map(donnee => ({ ...donnee, valeurs: {} })) }));
</script>
<template>
  <GraphSvg genre="gantt" :graphique="graphique" />
</template>
