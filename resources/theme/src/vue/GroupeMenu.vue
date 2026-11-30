<script setup lang="ts">
import { computed, inject } from 'vue';
import { CLE_DANS_VUE_MENU, utiliserMenuActions } from './menu-actions';

/** Groupe titré d'entrées d'un `MenuActions`. `titre` : capitales (`.menu-rubrique`) et nom accessible du groupe. */
defineProps<{ titre: string }>();
const menu = utiliserMenuActions();
const dansVue = inject(CLE_DANS_VUE_MENU, false);
const visible = computed(() => menu.vue.value === null || dansVue);
</script>

<template>
  <div v-if="visible" role="group" :aria-label="titre" class="rk-menu-actions-groupe">
    <p class="menu-rubrique" aria-hidden="true">{{ titre }}</p>
    <slot />
  </div>
</template>
