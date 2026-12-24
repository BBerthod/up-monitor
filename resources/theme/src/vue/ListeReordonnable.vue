<script setup lang="ts" generic="T">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId } from 'vue';
import { ANNONCES_REORDONNABLES, deplacer, indiceCible, placementGlisse, type AnnoncesReordonnables, type BoiteVerticale } from '../charte/reordonner';
import Icone from './Icone.vue';

/**
 * Liste réordonnable au clavier et au pointeur. Chaque élément porte une poignée (`<button>` « Déplacer X ») suivie de son contenu.
 * Clavier, sur la poignée : Espace ou Entrée saisit l'élément ; ↑, ↓, Début et Fin le déplacent (la liste suit, le focus reste sur sa poignée) ;
 * Espace ou Entrée le dépose et émet le nouvel ordre ; Échap annule et rend l'ordre d'origine ; Tab, ou le focus qui quitte la liste, dépose.
 * Pointeur (souris, doigt, stylet), sur la poignée seulement : le glisser démarre après 4 px, l'élément suit le pointeur, les autres s'écartent ;
 * le relâchement dépose, Échap ou `pointercancel` annulent. Chaque étape est annoncée dans une région `role="status"`.
 * Vertical seulement ; pas de déplacement entre listes. Un ordre inchangé n'émet rien.
 */
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript.
const props = withDefaults(
  defineProps<{
    /** Clé stable et unique de chaque élément : une fonction, ou le nom d'un champ. */
    cleElement: ((element: T) => string | number) | Extract<keyof T, string>;
    /** Texte qui nomme l'élément dans « Déplacer X » et dans les annonces. */
    libelleElement: (element: T) => string;
    /** Nom accessible de la liste. */
    libelle: string;
    desactive?: boolean | undefined;
    /** Nom accessible de la poignée, construit depuis `libelleElement` (« Déplacer X » par défaut). */
    libelleDeplacer?: ((libelle: string) => string) | undefined;
    /** Consigne et annonces pour les lecteurs d'écran : chaque entrée fournie remplace le texte français par défaut. */
    libellesAnnonces?: Partial<AnnoncesReordonnables> | undefined;
  }>(),
  { desactive: false, libelleDeplacer: (l: string) => `Déplacer ${l}`, libellesAnnonces: undefined },
);
const elements = defineModel<T[]>({ required: true });
defineSlots<{ default?: (props: { element: T; indice: number }) => unknown }>();

/** Distance, en pixels, que le pointeur parcourt avant que le glisser ne démarre : un simple clic ne déplace rien. */
const SEUIL = 4;
const id = `reordonnable-${useId()}`;
const racine = ref<HTMLElement | null>(null);
const liste = ref<HTMLUListElement | null>(null);
/** Ordre affiché pendant une saisie au clavier ; `null` hors saisie (la liste est alors celle du `v-model`). */
const ordre = shallowRef<T[] | null>(null);
const saisie = shallowRef<{ cle: string | number; origine: number } | null>(null);
const glisse = shallowRef<{ de: number; cible: number; dy: number; decalages: number[]; haut: number; hauteur: number } | null>(null);
const annonce = ref('');
// Suivi du pointeur, hors rendu : `boites` est mesuré au franchissement du seuil.
let suivi: { pointeur: number; de: number; x: number; y: number; boites: BoiteVerticale[] | null; hautListe: number } | null = null;

const affiches = computed<readonly T[]>(() => ordre.value ?? elements.value);
const textes = computed<AnnoncesReordonnables>(() => ({ ...ANNONCES_REORDONNABLES, ...props.libellesAnnonces }));
const cle = (element: T): string | number => (typeof props.cleElement === 'function' ? props.cleElement(element) : (element[props.cleElement] as string | number));
const indiceDe = (tableau: readonly T[], c: string | number): number => tableau.findIndex((e) => cle(e) === c);
const elementsDom = (): HTMLElement[] => [...(liste.value?.children ?? [])].filter((e): e is HTMLElement => e instanceof HTMLElement && e.classList.contains('rk-reordonnable-element'));
const estSaisi = (element: T, indice: number): boolean => (glisse.value ? glisse.value.de === indice : saisie.value?.cle === cle(element));

function decalage(indice: number): { transform: string } | undefined {
  const g = glisse.value;
  if (!g) return undefined;
  const y = indice === g.de ? g.dy : (g.decalages[indice] ?? 0);
  return y === 0 ? undefined : { transform: `translateY(${String(y)}px)` };
}

/** Après le rendu, rend le focus à la poignée de l'élément `c` : déplacer un nœud du DOM lui fait perdre le focus. */
async function refocaliser(c: string | number): Promise<void> {
  await nextTick();
  const poignee = elementsDom()[indiceDe(affiches.value, c)]?.querySelector<HTMLElement>('.rk-reordonnable-poignee');
  if (poignee && document.activeElement !== poignee) poignee.focus();
}

function saisir(indice: number): void {
  const element = affiches.value[indice];
  if (element === undefined) return;
  ordre.value = [...affiches.value];
  saisie.value = { cle: cle(element), origine: indice };
  annonce.value = textes.value.saisie(props.libelleElement(element), indice + 1, affiches.value.length);
}
function deplacerSaisi(de: number, vers: number): void {
  const courant = ordre.value;
  const element = courant?.[de];
  if (!courant || element === undefined) return;
  ordre.value = deplacer(courant, de, vers);
  annonce.value = textes.value.deplacement(props.libelleElement(element), vers + 1, courant.length);
  void refocaliser(cle(element));
}
function deposer(rendreFocus: boolean): void {
  const s = saisie.value;
  const final = ordre.value;
  if (!s || !final) return;
  const indice = indiceDe(final, s.cle);
  saisie.value = null;
  ordre.value = null;
  annonce.value = textes.value.depot(props.libelleElement(final[indice] as T), indice + 1, final.length);
  if (indice !== s.origine) elements.value = final;
  if (rendreFocus) void refocaliser(s.cle);
}
function annuler(): void {
  const s = saisie.value;
  if (!s) return;
  saisie.value = null;
  ordre.value = null;
  const indice = indiceDe(elements.value, s.cle);
  const element = elements.value[indice];
  if (element !== undefined) annonce.value = textes.value.annulation(props.libelleElement(element), indice + 1, elements.value.length);
  void refocaliser(s.cle);
}

function surTouche(e: KeyboardEvent, indice: number): void {
  if (props.desactive || suivi || e.altKey || e.ctrlKey || e.metaKey) return;
  const s = saisie.value;
  if (!s) {
    if (e.key === ' ' || e.key === 'Enter') {
      e.preventDefault();
      saisir(indice);
    }
    return;
  }
  const courant = indiceDe(affiches.value, s.cle);
  switch (e.key) {
    case ' ':
    case 'Enter':
      e.preventDefault();
      deposer(true);
      break;
    case 'Escape':
      e.preventDefault();
      e.stopPropagation();
      annuler();
      break;
    case 'Tab':
      // Le focus suit Tab : il n'est pas rendu à la poignée.
      deposer(false);
      break;
    default: {
      const cible = indiceCible(e.key, courant, affiches.value.length);
      if (cible === null) break;
      e.preventDefault();
      if (cible !== courant) deplacerSaisi(courant, cible);
    }
  }
}
// Le focus quitte la liste pendant une saisie (clic ailleurs) : on dépose. Vérifié après le rendu, car un déplacement au clavier fait perdre
// un instant le focus à la poignée, rendu par `refocaliser`.
function surFocusSortant(): void {
  if (!saisie.value) return;
  setTimeout(() => {
    if (saisie.value && racine.value && !racine.value.contains(document.activeElement)) deposer(false);
  }, 0);
}

function surPointeurBas(e: PointerEvent, indice: number): void {
  if (props.desactive || saisie.value || suivi || (e.pointerType === 'mouse' && e.button !== 0)) return;
  suivi = { pointeur: e.pointerId, de: indice, x: e.clientX, y: e.clientY, boites: null, hautListe: 0 };
  (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
}
function surPointeurBouge(e: PointerEvent): void {
  if (!suivi || e.pointerId !== suivi.pointeur) return;
  const dy = e.clientY - suivi.y;
  if (!suivi.boites) {
    if (Math.hypot(e.clientX - suivi.x, dy) < SEUIL) return;
    suivi.boites = elementsDom().map((li) => {
      const r = li.getBoundingClientRect();
      return { haut: r.top, hauteur: r.height };
    });
    suivi.hautListe = liste.value?.getBoundingClientRect().top ?? 0;
    document.addEventListener('keydown', surEchapGlisse);
  }
  e.preventDefault();
  const { cible, decalages, emplacement } = placementGlisse(suivi.boites, suivi.de, e.clientY);
  glisse.value = { de: suivi.de, cible, dy, decalages, haut: emplacement - suivi.hautListe, hauteur: suivi.boites[suivi.de]?.hauteur ?? 0 };
}
function finirGlisse(): { de: number; cible: number } | null {
  const g = glisse.value;
  document.removeEventListener('keydown', surEchapGlisse);
  suivi = null;
  glisse.value = null;
  return g;
}
function surPointeurHaut(e: PointerEvent): void {
  if (!suivi || e.pointerId !== suivi.pointeur) return;
  const g = finirGlisse();
  const element = g ? elements.value[g.de] : undefined;
  if (!g || element === undefined) return;
  annonce.value = textes.value.depot(props.libelleElement(element), g.cible + 1, elements.value.length);
  if (g.cible === g.de) return;
  const avaitFocus = !!racine.value?.contains(document.activeElement);
  elements.value = deplacer(elements.value, g.de, g.cible);
  if (avaitFocus) void refocaliser(cle(element));
}
function annulerGlisse(): void {
  const g = finirGlisse();
  const element = g ? elements.value[g.de] : undefined;
  if (g && element !== undefined) annonce.value = textes.value.annulation(props.libelleElement(element), g.de + 1, elements.value.length);
}
function surPointeurAnnule(e: PointerEvent): void {
  if (suivi && e.pointerId === suivi.pointeur) annulerGlisse();
}
function surEchapGlisse(e: KeyboardEvent): void {
  if (e.key !== 'Escape') return;
  e.preventDefault();
  e.stopPropagation();
  annulerGlisse();
}
onBeforeUnmount(() => document.removeEventListener('keydown', surEchapGlisse));
</script>

<template>
  <div ref="racine" class="rk-reordonnable">
    <ul ref="liste" class="rk-reordonnable-liste" :class="{ 'rk-reordonnable-glisse': glisse }" :aria-label="libelle" :aria-describedby="`${id}-consigne`" @focusout="surFocusSortant">
      <li v-for="(element, indice) in affiches" :key="cle(element)" class="rk-reordonnable-element" :class="{ 'rk-reordonnable-saisi': estSaisi(element, indice) }" :style="decalage(indice)">
        <button
          type="button"
          class="rk-reordonnable-poignee"
          :aria-label="libelleDeplacer(libelleElement(element))"
          :aria-describedby="`${id}-consigne`"
          :disabled="desactive"
          @keydown="surTouche($event, indice)"
          @pointerdown="surPointeurBas($event, indice)"
          @pointermove="surPointeurBouge"
          @pointerup="surPointeurHaut"
          @pointercancel="surPointeurAnnule"
        >
          <Icone nom="deplacer" />
        </button>
        <div class="rk-reordonnable-contenu"><slot :element="element" :indice="indice">{{ libelleElement(element) }}</slot></div>
      </li>
      <li v-if="glisse" class="rk-reordonnable-emplacement" aria-hidden="true" :style="{ top: `${glisse.haut}px`, height: `${glisse.hauteur}px` }" />
    </ul>
    <p :id="`${id}-consigne`" class="rk-sr">{{ textes.consigne }}</p>
    <div class="rk-sr" role="status" aria-live="polite" aria-atomic="true">{{ annonce }}</div>
  </div>
</template>
