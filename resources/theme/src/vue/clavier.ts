import { onBeforeUnmount, onMounted, toValue, watch, type MaybeRefOrGetter, type Ref } from 'vue';
import { activerPiegeFocus, champDeSaisie, raccourci, suivreNavigationItinerante, type OptionsNavigationItinerante } from '../charte/clavier';

type RefElement = Readonly<Ref<HTMLElement | null | undefined>>;

/**
 * Piège le focus dans `conteneur` tant que `actif` est vrai : le focus initial va au premier champ de saisie (à défaut, au premier élément tabulable),
 * Tab et Maj+Tab circulent dans le conteneur, et à la désactivation (ou au démontage) le focus revient à l'élément qui l'avait à l'activation, s'il est encore dans le document.
 * Pour un `<dialog>` modal, le navigateur piège déjà le focus : ce composable sert aux panneaux, menus et feuilles qui n'en sont pas.
 */
export function usePiegeFocus(conteneur: RefElement, actif: MaybeRefOrGetter<boolean>): void {
  let lever: (() => void) | null = null;
  const desactiver = (): void => {
    lever?.();
    lever = null;
  };
  watch([conteneur, () => toValue(actif)], ([racine, voulu]) => {
    desactiver();
    if (voulu && racine) lever = activerPiegeFocus(racine);
  }, { immediate: true, flush: 'post' });
  onBeforeUnmount(desactiver);
}

/**
 * Tabindex itinérant sur les éléments de `conteneur` que désigne `options.selecteur` : un seul est à `tabindex="0"`, les flèches, Début et Fin déplacent le focus
 * (`orientation` : `horizontale` par défaut, `verticale` ou `grille` avec `colonnes` ; `boucler` : vrai par défaut). Les éléments désactivés sont sautés.
 * Le composant ne pose pas lui-même `tabindex` sur ces éléments. Rend `rafraichir`, à appeler quand la sélection ou la désactivation change sans que le DOM ne change.
 */
export function useNavigationItinerante(conteneur: RefElement, options: MaybeRefOrGetter<OptionsNavigationItinerante>): { rafraichir: () => void } {
  let suivi: ReturnType<typeof suivreNavigationItinerante> | null = null;
  const arreter = (): void => {
    suivi?.arreter();
    suivi = null;
  };
  watch(conteneur, (racine) => {
    arreter();
    if (racine) suivi = suivreNavigationItinerante(racine, () => toValue(options));
  }, { immediate: true, flush: 'post' });
  onBeforeUnmount(arreter);
  return { rafraichir: () => suivi?.rafraichir() };
}

export type OptionsRaccourciVue = {
  /** Écoute active (défaut `true`) ; relu à chaque touche. */
  actif?: MaybeRefOrGetter<boolean> | undefined;
  /** Déclenche aussi quand le focus est dans un champ éditable (défaut `false` : le raccourci y est ignoré). */
  dansLesChamps?: boolean | undefined;
};

/**
 * Écoute `keydown` sur le document : quand l'événement est le raccourci `motif` (`'mod+k'`, `'shift+?'`, `'escape'`, voir `raccourci`), annule son action par défaut
 * et appelle `gestionnaire`. Ignoré quand le focus est dans un champ éditable, sauf `dansLesChamps`. L'écouteur est posé au montage et retiré au démontage.
 */
export function useRaccourci(motif: MaybeRefOrGetter<string>, gestionnaire: (evenement: KeyboardEvent) => void, { actif = true, dansLesChamps = false }: OptionsRaccourciVue = {}): void {
  function surTouche(e: KeyboardEvent): void {
    if (!toValue(actif)) return;
    if (!dansLesChamps && champDeSaisie(document.activeElement)) return;
    if (!raccourci(e, toValue(motif))) return;
    e.preventDefault();
    gestionnaire(e);
  }
  onMounted(() => document.addEventListener('keydown', surTouche));
  onBeforeUnmount(() => document.removeEventListener('keydown', surTouche));
}
