<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, provide, ref, watch } from 'vue';
import { champDeSaisie, cibleMenu, pieger, premierChamp } from '../charte/clavier';
import { placerMenu, type PlacementMenu } from '../charte/placer-menu';
import { CLE_MENU_ACTIONS } from './menu-actions';

/**
 * Menu d'actions contextuel (pas la navigation) : panneau `verre-flottant` ancré sous `ancre` à partir de 1024 px, feuille basse en dessous.
 * Rendu dans `body` quand `ouvert` est vrai (dans le `<dialog>` ouvert qui contient l'ancre, s'il y en a un : une modale rend le reste de la page inerte), en couche supérieure (`popover="manual"`) : une modale en verre ne le coupe pas. `role="menu"` : le focus va à la première entrée, flèches haut et bas, Début et Fin naviguent,
 * Échap (qui, dans une sous-vue, revient d'abord à la vue principale) et Tab ferment en rendant le focus à l'ancre, un clic extérieur ferme. Une sélection ferme le menu, sauf si l'entrée ouvre une sous-vue.
 * `ouvert` est contrôlé : `fermer` est émis à chaque demande de fermeture et le parent met `ouvert` à jour.
 * Slot par défaut : `EntreeMenu`, `GroupeMenu` et `VueMenu`.
 */
defineOptions({ inheritAttrs: false });
const props = withDefaults(
  defineProps<{
    ouvert: boolean;
    /** Élément déclencheur : le panneau se place sous lui, et le focus lui revient à la fermeture au clavier ou après une sélection. */
    ancre: HTMLElement | null;
    /** Nom accessible du menu. */
    libelle: string;
    /** Libellé du bouton qui quitte une sous-vue. */
    libelleRetour?: string | undefined;
  }>(),
  { libelleRetour: 'Retour' },
);
const emit = defineEmits<{ fermer: [] }>();

const panneau = ref<HTMLDivElement | null>(null);
const voile = ref<HTMLDivElement | null>(null);
const vue = ref<string | null>(null);
const libelleRetour = computed(() => props.libelleRetour);
const place = ref<PlacementMenu | null>(null);
let derniereVue: string | null = null;
const ENTREES = '[role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"]';

function fermer(rendreFocus: boolean): void {
  emit('fermer');
  if (rendreFocus && props.ancre?.isConnected) props.ancre.focus();
}
provide(CLE_MENU_ACTIONS, {
  vue,
  libelleRetour,
  ouvrirVue(id: string): void {
    derniereVue = id;
    vue.value = id;
  },
  retour(): void {
    vue.value = null;
  },
  fermer,
});

// Le `<dialog>` ouvert qui contient l'ancre, sinon `body`. Relu à chaque ouverture : l'ancre ou le dialogue ont pu changer.
const cible = computed<HTMLElement | string>(() => (props.ouvert ? (props.ancre?.closest<HTMLElement>('dialog[open]') ?? 'body') : 'body'));
const style = computed(() =>
  place.value
    ? { '--rk-menu-actions-x': `${String(place.value.x)}px`, '--rk-menu-actions-y': `${String(place.value.y)}px`, '--rk-menu-actions-hauteur-max': place.value.hauteurMax === null ? undefined : `${String(place.value.hauteurMax)}px` }
    : undefined,
);

// Placement mesuré après le rendu, et à chaque changement de vue (la hauteur change). Sous 1024 px le CSS l'ignore : feuille basse.
function placer(): void {
  const p = panneau.value;
  if (!p || !props.ancre) return;
  const r = props.ancre.getBoundingClientRect();
  place.value = placerMenu({
    ancre: { top: r.top, bottom: r.bottom, right: r.right },
    panneau: { largeur: p.offsetWidth || 256, hauteur: p.scrollHeight + p.offsetHeight - p.clientHeight },
    fenetre: { largeur: window.innerWidth, hauteur: window.innerHeight },
  });
}
// Le focus va à la première entrée (« Retour » dans une sous-vue) ; en revenant, à l'entrée qui avait ouvert la vue.
function focaliser(): void {
  const p = panneau.value;
  if (!p) return;
  const ouvreur = vue.value === null && derniereVue !== null ? [...p.querySelectorAll<HTMLElement>('[data-ouvre]')].find((e) => e.dataset.ouvre === derniereVue) : undefined;
  (ouvreur ?? premierChamp(p.querySelector('[data-formulaire]')) ?? p.querySelector<HTMLElement>(ENTREES))?.focus();
}
// La hauteur change sans changement de vue (un message d'erreur qui apparaît) : même calcul. Sans `ResizeObserver` (SSR, happy-dom), rien.
let observateur: ResizeObserver | null = null;
function observer(element: HTMLElement | null): void {
  observateur?.disconnect();
  observateur = null;
  if (!element || typeof ResizeObserver === 'undefined') return;
  observateur = new ResizeObserver(placer);
  observateur.observe(element);
}
onBeforeUnmount(() => observer(null));
watch(panneau, (element) => {
  observer(element);
  if (!element) return;
  // Couche supérieure : le voile d'abord, le panneau par-dessus (un `<dialog>` en verre couperait un menu `position: fixed`). Avant la mesure du placement.
  for (const el of [voile.value, element]) if (el && typeof el.showPopover === 'function') el.showPopover();
  placer();
  focaliser();
}, { flush: 'post' });
watch(vue, () => {
  void nextTick(() => {
    placer();
    focaliser();
  });
}, { flush: 'post' });
// Fermé, le menu repart de sa vue principale à la réouverture.
watch(() => props.ouvert, (ouvert) => {
  if (ouvert) return;
  vue.value = null;
  derniereVue = null;
  place.value = null;
});

function surTouche(e: KeyboardEvent): void {
  const formulaire = panneau.value?.querySelector('[data-formulaire]') != null;
  if (e.key === 'Tab' && formulaire && panneau.value) {
    pieger(e, panneau.value);
    e.stopPropagation();
    return;
  }
  if (e.key === 'Escape' || e.key === 'Tab') {
    e.preventDefault();
    e.stopPropagation();
    if (e.key === 'Escape' && vue.value !== null) vue.value = null;
    else fermer(true);
    return;
  }
  if (champDeSaisie(document.activeElement)) return;
  const entrees = [...(panneau.value?.querySelectorAll<HTMLElement>(ENTREES) ?? [])];
  const cible = cibleMenu(e.key, entrees.indexOf(document.activeElement as HTMLElement), entrees.length);
  if (cible === null) return;
  e.preventDefault();
  entrees[cible]?.focus();
}
</script>

<template>
  <Teleport :to="cible">
    <template v-if="ouvert">
      <div ref="voile" :popover.attr="'manual'" class="rk-menu-actions-voile" aria-hidden="true" @click="fermer(false)" />
      <div ref="panneau" :popover.attr="'manual'" role="menu" :aria-label="libelle" class="rk-menu-actions verre-flottant" :style="style" @keydown="surTouche"><slot /></div>
    </template>
  </Teleport>
</template>
