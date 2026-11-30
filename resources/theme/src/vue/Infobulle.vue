<script setup lang="ts">
import { onBeforeUnmount, onMounted, onUpdated, ref, useId } from 'vue';
import { largeurBulle, limitesHorizontales } from '../charte/infobulle';
import type { PositionInfobulle } from './types';

/**
 * Infobulle autour de son déclencheur (le slot) : affichée au survol après 300 ms et au focus, masquée à Échap et à la sortie, et survolable (WCAG 1.4.13).
 * Le premier élément du slot reçoit `aria-describedby`. Jamais pour une information indispensable : elle n'existe pas au toucher.
 */
const props = withDefaults(defineProps<{ texte: string; position?: PositionInfobulle | undefined }>(), { position: 'haut' });

const DELAI = 300;
const MARGE = 8;
const ECART = 8;
const zone = ref<HTMLElement | null>(null);
const bulle = ref<HTMLElement | null>(null);
const visible = ref(false);
const positionEffective = ref<PositionInfobulle | null>(null);
const decalage = ref(0);
const idBulle = `infobulle-${useId()}`;
let minuterie: ReturnType<typeof setTimeout> | undefined;

/** Recale la bulle dans la fenêtre et dans le conteneur qui défile ou rogne : décalage horizontal pour `haut` et `bas`, bascule sur `haut` si `gauche` ou `droite` manquent de place,
 *  puis bascule de `haut` à `bas` (et inversement) si la place manque de ce côté de la fenêtre et suffit de l'autre. */
function recaler(): void {
  const z = zone.value?.getBoundingClientRect();
  const largeur = bulle.value ? largeurBulle(bulle.value) : undefined;
  if (!z || largeur === undefined || !zone.value) return;
  const limites = limitesHorizontales(zone.value);
  let position = props.position;
  if (position === 'gauche' && z.left - ECART - largeur < limites.gauche + MARGE) position = 'haut';
  else if (position === 'droite' && z.right + ECART + largeur > limites.droite - MARGE) position = 'haut';
  if (position === 'haut' || position === 'bas') {
    const hauteur = bulle.value ? bulle.value.offsetHeight || bulle.value.getBoundingClientRect().height : 0;
    const placeHaut = z.top - ECART - hauteur >= MARGE;
    const placeBas = z.bottom + ECART + hauteur <= window.innerHeight - MARGE;
    if (position === 'haut' && !placeHaut && placeBas) position = 'bas';
    else if (position === 'bas' && !placeBas && placeHaut) position = 'haut';
  }
  let delta = 0;
  if (position === 'haut' || position === 'bas') {
    const gauche = z.left + z.width / 2 - largeur / 2;
    if (gauche < limites.gauche + MARGE) delta = limites.gauche + MARGE - gauche;
    else if (gauche + largeur > limites.droite - MARGE) delta = limites.droite - MARGE - (gauche + largeur);
  }
  positionEffective.value = position;
  decalage.value = delta;
}

function relier(): void {
  zone.value?.firstElementChild?.setAttribute('aria-describedby', idBulle);
}
function annuler(): void {
  clearTimeout(minuterie);
  minuterie = undefined;
}
function surEntree(): void {
  annuler();
  minuterie = setTimeout(afficher, DELAI);
}
function afficher(): void {
  recaler();
  visible.value = true;
}
function surSortie(): void {
  annuler();
  visible.value = false;
}
function surFocus(): void {
  annuler();
  afficher();
}
function surPerteFocus(e: FocusEvent): void {
  if (!(e.relatedTarget instanceof Node && zone.value?.contains(e.relatedTarget))) surSortie();
}

onMounted(relier);
onUpdated(relier);
onBeforeUnmount(annuler);
</script>

<template>
  <span ref="zone" class="rk-infobulle-zone rk-infobulle-pilotee" @mouseenter="surEntree" @mouseleave="surSortie" @focusin="surFocus" @focusout="surPerteFocus" @keydown.esc="surSortie">
    <slot />
    <span
      :id="idBulle"
      ref="bulle"
      role="tooltip"
      class="rk-infobulle"
      :class="[`rk-infobulle-${positionEffective ?? props.position}`, { 'rk-infobulle-visible': visible }]"
      :style="{ '--rk-infobulle-decalage': `${decalage}px` }"
    >{{ texte }}</span>
  </span>
</template>
