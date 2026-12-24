<script setup lang="ts">
import LienRadiank from './LienRadiank.vue';
import type { EtapeFil } from './types';

withDefaults(
  defineProps<{ fil: readonly EtapeFil[]; titre: string; libelle?: string | undefined }>(),
  { libelle: "Fil d'Ariane" });
</script>

<template>
  <div class="rk-fil">
    <h1 class="rk-sr">{{ titre }}</h1>
    <nav :aria-label="libelle"><ol>
      <li v-for="(etape, i) in fil" :key="i">
        <strong v-if="i === fil.length - 1" aria-current="page">{{ etape.libelle }}</strong>
        <LienRadiank v-else-if="etape.href" :href="etape.href" :actif="false">{{ etape.libelle }}</LienRadiank>
        <template v-else>{{ etape.libelle }}</template>
      </li>
    </ol></nav>
  </div>
</template>
