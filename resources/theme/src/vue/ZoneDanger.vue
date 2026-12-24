<script setup lang="ts">
import { useId } from 'vue';

/**
 * Zone encadrée pour les actions destructives. S'emploie dans un volet comme dans une page de réglages.
 * Le titre est un `h3` par défaut ; `niveauTitre` le règle selon la page, comme pour `Carte`.
 */
withDefaults(
  defineProps<{ titre?: string | undefined; niveauTitre?: 2 | 3 | 4 | 5 | 6 | undefined }>(),
  { titre: 'Zone de danger', niveauTitre: 3 },
);
const id = `zone-danger-${useId()}`;
</script>

<template>
  <section :aria-labelledby="id" class="rk-zone-danger">
    <component :is="`h${niveauTitre}`" :id="id" class="rk-zone-danger-titre">{{ titre }}</component>
    <slot />
  </section>
</template>
