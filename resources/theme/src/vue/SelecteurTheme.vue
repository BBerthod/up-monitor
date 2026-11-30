<script setup lang="ts">
import { computed } from 'vue';
import { navigationItinerante } from '../charte/clavier';
import { useThemeRadiank, type ChoixTheme } from './theme';

/**
 * Choix du thème à trois états (clair, sombre, système), en groupe radio à tabindex itinérant. Lit et pose le thème partagé de `useThemeRadiank`.
 * Le cadre prend la largeur de son contenu ; `bloc` le met à la largeur de son conteneur. Dans `FeuillePlus` et `CompteAPlat`, il est déjà pleine largeur.
 */
const props = withDefaults(defineProps<{
  libelle?: string | undefined;
  libelles?: { clair?: string | undefined; sombre?: string | undefined; systeme?: string | undefined } | undefined;
  tactile?: boolean | undefined;
  /** Pleine largeur du conteneur, au lieu de la largeur du contenu. */
  bloc?: boolean | undefined;
}>(), { libelle: 'Apparence', libelles: undefined, tactile: false, bloc: false });
const { choix, definir } = useThemeRadiank();
const choixThemes: ChoixTheme[] = ['clair', 'sombre', 'systeme'];
// Dans un groupe de segments, bas et haut valent droite et gauche : la grille de `navigationItinerante` sauterait d'une ligne entière.
const EQUIVALENTS: Record<string, string> = { ArrowDown: 'ArrowRight', ArrowUp: 'ArrowLeft' };
const textes = computed<Record<ChoixTheme, string>>(() => ({ clair: props.libelles?.clair ?? 'Clair', sombre: props.libelles?.sombre ?? 'Sombre', systeme: props.libelles?.systeme ?? 'Système' }));

function naviguer(e: KeyboardEvent): void {
  if (e.altKey || e.ctrlKey || e.metaKey) return;
  const cible = navigationItinerante({ touche: EQUIVALENTS[e.key] ?? e.key, indice: choixThemes.indexOf(choix.value), nombre: choixThemes.length, orientation: 'horizontale' });
  if (cible === null) return;
  e.preventDefault();
  definir(choixThemes[cible] as ChoixTheme);
  (e.currentTarget as HTMLElement).querySelectorAll('button')[cible]?.focus();
}
</script>

<template>
  <div role="radiogroup" :aria-label="libelle" class="compte-segments rk-selecteur-theme" :class="{ 'rk-tactile': tactile, 'rk-selecteur-theme-bloc': bloc }" @keydown="naviguer">
    <button v-for="c in choixThemes" :key="c" type="button" role="radio" :aria-checked="choix === c" :tabindex="choix === c ? 0 : -1" @click="definir(c)">{{ textes[c] }}</button>
  </div>
</template>
