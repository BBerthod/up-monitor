<script setup lang="ts">
import { useId } from 'vue';

/** Zone encadrée pour les actions destructives. S'emploie dans un volet comme dans une page de réglages. */
withDefaults(defineProps<{ titre?: string | undefined }>(), { titre: 'Zone de danger' });
const id = `zone-danger-${useId()}`;
</script>

<template>
  <section :aria-labelledby="id" class="rk-zone-danger">
    <h3 :id="id" class="rk-zone-danger-titre">{{ titre }}</h3>
    <slot />
  </section>
</template>
