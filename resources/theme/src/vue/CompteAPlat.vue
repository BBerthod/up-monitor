<script setup lang="ts">
import { computed } from 'vue';
import LienRadiank from './LienRadiank.vue';
import Pictogramme from './Pictogramme.vue';
import type { ActionCompte, LibellesBlocCompte } from './types';

/**
 * Les lignes du compte à plat, sans déclencheur ni menu, pour une feuille déjà ouverte (`FeuillePlus` › `PanneauPlus`) : le slot en tête (le choix du thème,
 * par exemple `<SelecteurTheme tactile />`), « Mon compte », les actions de l'application, un filet, puis « Déconnexion ». Liens et boutons ordinaires,
 * tous tabulables : ni `role="menuitem"` ni `tabindex="-1"`. Même rendu de ligne que `BlocCompte` (`compte-ligne`).
 */
const props = withDefaults(defineProps<{
  hrefCompte: string;
  actions?: readonly ActionCompte[] | undefined;
  tactile?: boolean | undefined;
  /** Pictogramme de la ligne « Mon compte », et d'elle seule : `reglages` quand l'application la renomme « Réglages ». */
  pictogrammeCompte?: string | undefined;
  libelles?: Partial<Pick<LibellesBlocCompte, 'compte' | 'monCompte' | 'deconnexion'>> | undefined;
}>(), { actions: () => [], tactile: false, pictogrammeCompte: 'utilisateur' });
const emit = defineEmits<{ deconnexion: []; action: [cle: string] }>();
const textes = computed(() => ({
  compte: props.libelles?.compte ?? 'Compte',
  monCompte: props.libelles?.monCompte ?? 'Mon compte',
  deconnexion: props.libelles?.deconnexion ?? 'Déconnexion',
}));
</script>

<template>
  <section class="bloc-compte rk-compte-a-plat" :aria-label="textes.compte">
    <slot />
    <LienRadiank :href="hrefCompte" class="compte-ligne" :class="{ 'rk-tactile': tactile }"><Pictogramme :nom="pictogrammeCompte" />{{ textes.monCompte }}</LienRadiank>
    <template v-for="a in actions" :key="a.cle">
      <LienRadiank v-if="a.href !== undefined" :href="a.href" class="compte-ligne" :class="{ 'compte-ligne-erreur': a.danger, 'rk-tactile': tactile }"><component :is="a.icone" v-if="a.icone" class="rk-icone" aria-hidden="true" focusable="false" />{{ a.libelle }}</LienRadiank>
      <button v-else type="button" class="compte-ligne" :class="{ 'compte-ligne-erreur': a.danger, 'rk-tactile': tactile }" @click="emit('action', a.cle)"><component :is="a.icone" v-if="a.icone" class="rk-icone" aria-hidden="true" focusable="false" />{{ a.libelle }}</button>
    </template>
    <div role="separator" class="compte-filet" />
    <button type="button" class="compte-ligne compte-ligne-erreur" :class="{ 'rk-tactile': tactile }" @click="emit('deconnexion')"><Pictogramme nom="sortie" />{{ textes.deconnexion }}</button>
  </section>
</template>
