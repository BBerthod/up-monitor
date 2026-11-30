<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Actions de niveau page. À partir de 1024 px elles passent dans la zone d'actions de l'en-tête (élément `cible`, posé par `CoqueRadiank`) ;
 * sinon, ou si la zone est absente, elles restent en haut du contenu, accessibles au toucher.
 */
const props = withDefaults(defineProps<{ cible?: string | undefined }>(), { cible: '#actions-page' });

const dansEntete = ref(false);
let requete: MediaQueryList | null = null;

function actualiser(): void {
  dansEntete.value = (requete?.matches ?? false) && document.querySelector(props.cible) !== null;
}

onMounted(() => {
  requete = typeof matchMedia === 'function' ? matchMedia('(min-width: 1024px)') : null;
  requete?.addEventListener('change', actualiser);
  actualiser();
});
onBeforeUnmount(() => requete?.removeEventListener('change', actualiser));
</script>

<template>
  <Teleport v-if="dansEntete" :to="cible"><slot /></Teleport>
  <div v-else class="entete-actions" style="flex-wrap: wrap; justify-content: flex-end" data-actions-page><slot /></div>
</template>
