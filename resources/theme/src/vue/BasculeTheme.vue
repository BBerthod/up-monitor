<script setup lang="ts">
import Pictogramme from './Pictogramme.vue';
import { useThemeRadiank } from './theme';

/** Interrupteur « mode sombre » : toute la ligne est la cible, le rond n'est qu'un repère visuel. Sert tel quel dans le bloc compte (`.compte-ligne`). */
withDefaults(defineProps<{ libelle?: string | undefined; tactile?: boolean | undefined }>(), { libelle: 'Mode sombre', tactile: false });
const { estSombre, basculer } = useThemeRadiank();
</script>

<template>
  <button type="button" role="switch" class="compte-ligne rk-bascule" :class="{ 'rk-tactile': tactile }" :aria-checked="estSombre" @click="basculer">
    <Pictogramme nom="lune" />
    <span>{{ libelle }}</span>
    <span class="interrupteur" :aria-checked="estSombre" aria-hidden="true" />
  </button>
</template>
