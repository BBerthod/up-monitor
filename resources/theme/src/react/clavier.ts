import { useEffect, useRef, type RefObject } from 'react';
import { activerPiegeFocus, champDeSaisie, raccourci, suivreNavigationItinerante, type OptionsNavigationItinerante } from '../charte/clavier';

/**
 * Piège le focus dans `conteneur` tant que `actif` est vrai : le focus initial va au premier champ de saisie (à défaut, au premier élément tabulable),
 * Tab et Maj+Tab circulent dans le conteneur, et à la désactivation (ou au démontage) le focus revient à l'élément qui l'avait à l'activation, s'il est encore dans le document.
 * Pour un `<dialog>` modal, le navigateur piège déjà le focus : ce hook sert aux panneaux, menus et feuilles qui n'en sont pas.
 */
export function usePiegeFocus(conteneur: RefObject<HTMLElement | null>, actif: boolean): void {
  useEffect(() => {
    const racine = conteneur.current;
    if (!actif || !racine) return undefined;
    return activerPiegeFocus(racine);
  }, [conteneur, actif]);
}

/**
 * Tabindex itinérant sur les éléments de `conteneur` que désigne `options.selecteur` : un seul est à `tabindex="0"`, les flèches, Début et Fin déplacent le focus
 * (`orientation` : `horizontale` par défaut, `verticale` ou `grille` avec `colonnes` ; `boucler` : vrai par défaut). Les éléments désactivés sont sautés.
 * Le composant ne rend pas lui-même `tabIndex` sur ces éléments. Rend `rafraichir`, à appeler quand la sélection ou la désactivation change sans que le DOM ne change.
 */
export function useNavigationItinerante(conteneur: RefObject<HTMLElement | null>, options: OptionsNavigationItinerante): { rafraichir: () => void } {
  const courantes = useRef(options);
  const suivi = useRef<ReturnType<typeof suivreNavigationItinerante> | null>(null);
  useEffect(() => {
    courantes.current = options;
  });
  useEffect(() => {
    const racine = conteneur.current;
    if (!racine) return undefined;
    const s = suivreNavigationItinerante(racine, () => courantes.current);
    suivi.current = s;
    return () => {
      s.arreter();
      suivi.current = null;
    };
  }, [conteneur]);
  return { rafraichir: () => suivi.current?.rafraichir() };
}

export type OptionsRaccourciReact = {
  /** Écoute active (défaut `true`). */
  actif?: boolean | undefined;
  /** Déclenche aussi quand le focus est dans un champ éditable (défaut `false` : le raccourci y est ignoré). */
  dansLesChamps?: boolean | undefined;
};

/**
 * Écoute `keydown` sur le document : quand l'événement est le raccourci `motif` (`'mod+k'`, `'shift+?'`, `'escape'`, voir `raccourci`), annule son action par défaut
 * et appelle `gestionnaire`. Ignoré quand le focus est dans un champ éditable, sauf `dansLesChamps`. L'écouteur est posé au montage et retiré au démontage ;
 * `gestionnaire` peut changer à chaque rendu sans le reposer.
 */
export function useRaccourci(motif: string, gestionnaire: (evenement: KeyboardEvent) => void, { actif = true, dansLesChamps = false }: OptionsRaccourciReact = {}): void {
  const courant = useRef({ motif, gestionnaire, actif, dansLesChamps });
  useEffect(() => {
    courant.current = { motif, gestionnaire, actif, dansLesChamps };
  });
  useEffect(() => {
    const surTouche = (e: KeyboardEvent): void => {
      const { motif: m, gestionnaire: g, actif: a, dansLesChamps: d } = courant.current;
      if (!a) return;
      if (!d && champDeSaisie(document.activeElement)) return;
      if (!raccourci(e, m)) return;
      e.preventDefault();
      g(e);
    };
    document.addEventListener('keydown', surTouche);
    return () => document.removeEventListener('keydown', surTouche);
  }, []);
}
