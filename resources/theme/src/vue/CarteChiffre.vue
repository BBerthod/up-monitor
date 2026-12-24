<script setup lang="ts">
import Sparkline from './Sparkline.vue';
import { classeVariationChiffre, decrireVariation } from '../charte/carte-chiffre';
withDefaults(
  defineProps<{
    libelle: string;
    valeur?: string | number | null;
    variation?: number;
    haussePositive?: boolean;
    chargement?: boolean;
    sparkline?: import('../graphiques/props').SparklineProps;
  }>(),
  { haussePositive: true, chargement: false },
);
</script>
<template>
  <div
    class="rk-chiffre"
    :aria-busy="chargement"
  >
    <p>{{ libelle }}</p>
    <p
      v-if="chargement"
      role="status"
    >
      Chargement…
    </p>
    <p v-else-if="valeur == null || valeur === ''">Aucune donnée</p>
    <template v-else>
      <div class="rk-chiffre-mesure">
        <p class="rk-chiffre-valeur">{{ valeur }}</p>
        <p
          v-if="variation !== undefined && Number.isFinite(variation)"
          class="rk-chiffre-variation"
          :class="classeVariationChiffre(variation, haussePositive)"
        >
          {{ (classeVariationChiffre, decrireVariation(variation, haussePositive)) }}
        </p>
      </div>
      <Sparkline
        v-if="sparkline"
        v-bind="sparkline"
      />
    </template>
  </div>
</template>
