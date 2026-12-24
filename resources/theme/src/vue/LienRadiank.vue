<script setup lang="ts">
import { computed } from 'vue';
import { utiliserLienRadiank } from './lien';

/** Lien interne : le composant et la prop d'adresse viennent du fournisseur (`fournirLienRadiank`), `a` et `href` par défaut. `actif` force l'état courant. */
// `actif: undefined` : sans cela Vue convertit une prop booléenne absente en `false` et le test du fournisseur ne serait jamais lu.
const props = withDefaults(defineProps<{ href: string; actif?: boolean | undefined }>(), { actif: undefined });
const lien = utiliserLienRadiank();

const attributs = computed(() => ({
  [lien.prop]: props.href,
  'aria-current': (props.actif ?? lien.actif?.(props.href) ?? false) ? 'page' : undefined,
}));
</script>

<template>
  <component :is="lien.composant" v-bind="attributs"><slot /></component>
</template>
