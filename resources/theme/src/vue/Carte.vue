<script setup lang="ts">
import { computed, useId, type Component } from 'vue';
import Pictogramme from './Pictogramme.vue';

/**
 * Carte. `encoche` : un mot-clé de la charte (`ok`, `avert`, `erreur`, `cat-1` à `cat-5`) devient la classe `.encoche-*`,
 * toute autre valeur est une couleur CSS posée dans `--encoche`. La couleur ne dit jamais seule la catégorie : le titre ou une pastille la redit.
 * L'encoche `avert` ajoute un triangle d'alerte décoratif dans l'en-tête, pour que l'alerte ne tienne pas à la seule couleur.
 * Le titre est un `h2` par défaut (le `h1` appartient à l'en-tête de page).
 */
const props = withDefaults(
  defineProps<{ titre?: string | undefined; icone?: Component | undefined; encoche?: string | undefined; as?: string | Component | undefined; niveauTitre?: 2 | 3 | 4 | 5 | 6 | undefined }>(),
  { titre: undefined, icone: undefined, encoche: undefined, as: 'section', niveauTitre: 2 },
);

const MOTS_CLES = /^(?:ok|avert|erreur|cat-[1-5])$/;
// Balises qu'un nom accessible change en région ou en repère ; une autre balise (div, li) ne prend pas de nom.
// Un composant passé dans `as` choisit lui-même sa balise : il reçoit le nom, comme avant.
const BALISES_NOMMEES = new Set(['section', 'article', 'aside', 'nav', 'form']);
const idTitre = `carte-${useId()}`;
const nommee = computed(() => typeof props.as !== 'string' || BALISES_NOMMEES.has(props.as));

const classeEncoche = computed(() => {
  if (!props.encoche) return undefined;
  return MOTS_CLES.test(props.encoche) ? `encoche encoche-${props.encoche}` : 'encoche';
});
const styleEncoche = computed(() => (props.encoche && !MOTS_CLES.test(props.encoche) ? { '--encoche': props.encoche } : undefined));
</script>

<template>
  <component
    :is="as" class="carte" :class="classeEncoche" :style="styleEncoche"
    :aria-labelledby="titre && nommee ? idTitre : undefined"
  >
    <div v-if="titre || icone || encoche === 'avert' || $slots['entete-droite']" class="rk-carte-entete">
      <component :is="icone" v-if="icone" class="rk-icone" aria-hidden="true" focusable="false" />
      <component :is="`h${niveauTitre}`" v-if="titre" :id="idTitre" class="rk-carte-titre">{{ titre }}</component>
      <span v-if="encoche === 'avert'" class="rk-carte-alerte"><Pictogramme nom="alerte" /></span>
      <div v-if="$slots['entete-droite']" class="rk-carte-droite"><slot name="entete-droite" /></div>
    </div>
    <slot />
  </component>
</template>
