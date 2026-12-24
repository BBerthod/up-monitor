import { useEffect, useId, useLayoutEffect, useRef, useState, type KeyboardEvent as EvtClavier, type PointerEvent as EvtPointeur, type ReactNode } from 'react';
import { ANNONCES_REORDONNABLES, deplacer, indiceCible, placementGlisse, type AnnoncesReordonnables, type BoiteVerticale } from '../charte/reordonner';
import { Icone } from './Icone';
import { classes } from './types';

export type ListeReordonnableProps<T> = {
  elements: readonly T[];
  /** Appelée avec le nouvel ordre au dépôt ; un ordre inchangé ne l'appelle pas. */
  onChange: (elements: T[]) => void;
  /** Contenu de chaque élément, après sa poignée (défaut : `libelleElement`). */
  children?: ((element: T, indice: number) => ReactNode) | undefined;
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
};

/** Distance, en pixels, que le pointeur parcourt avant que le glisser ne démarre : un simple clic ne déplace rien. */
const SEUIL = 4;
type Glisse = { de: number; cible: number; dy: number; decalages: number[]; haut: number; hauteur: number };

/**
 * Liste réordonnable au clavier et au pointeur. Chaque élément porte une poignée (`<button>` « Déplacer X ») suivie de son contenu.
 * Clavier, sur la poignée : Espace ou Entrée saisit l'élément ; ↑, ↓, Début et Fin le déplacent (la liste suit, le focus reste sur sa poignée) ;
 * Espace ou Entrée le dépose et appelle `onChange` ; Échap annule et rend l'ordre d'origine ; Tab, ou le focus qui quitte la liste, dépose.
 * Pointeur (souris, doigt, stylet), sur la poignée seulement : le glisser démarre après 4 px, l'élément suit le pointeur, les autres s'écartent ;
 * le relâchement dépose, Échap ou `pointercancel` annulent. Chaque étape est annoncée dans une région `role="status"`.
 * Vertical seulement ; pas de déplacement entre listes.
 */
export function ListeReordonnable<T>({ elements, onChange, children, cleElement, libelleElement, libelle, desactive = false, libelleDeplacer = (l) => `Déplacer ${l}`, libellesAnnonces }: ListeReordonnableProps<T>) {
  const id = `reordonnable-${useId().replaceAll(':', '')}`;
  const textes: AnnoncesReordonnables = { ...ANNONCES_REORDONNABLES, ...libellesAnnonces };
  const racine = useRef<HTMLDivElement>(null);
  const liste = useRef<HTMLUListElement>(null);
  // Ordre affiché pendant une saisie au clavier ; `null` hors saisie (la liste est alors `elements`).
  const [ordre, setOrdre] = useState<T[] | null>(null);
  const [saisie, setSaisie] = useState<{ cle: string | number; origine: number } | null>(null);
  const [glisse, setGlisse] = useState<Glisse | null>(null);
  const [annonce, setAnnonce] = useState('');
  // Suivi du pointeur, hors rendu : `boites` est mesuré au franchissement du seuil.
  const suivi = useRef<{ pointeur: number; de: number; cible: number; x: number; y: number; boites: BoiteVerticale[] | null; hautListe: number } | null>(null);
  // Clé dont la poignée reprend le focus après le rendu : déplacer un nœud du DOM lui fait perdre le focus.
  const aFocaliser = useRef<string | number | null>(null);

  const affiches = ordre ?? elements;
  const cle = (element: T): string | number => (typeof cleElement === 'function' ? cleElement(element) : (element[cleElement] as string | number));
  const indiceDe = (tableau: readonly T[], c: string | number): number => tableau.findIndex((e) => cle(e) === c);
  const elementsDom = (): HTMLElement[] => [...(liste.current?.children ?? [])].filter((e): e is HTMLElement => e instanceof HTMLElement && e.classList.contains('rk-reordonnable-element'));

  useLayoutEffect(() => {
    const c = aFocaliser.current;
    if (c === null) return;
    aFocaliser.current = null;
    const poignee = elementsDom()[indiceDe(affiches, c)]?.querySelector<HTMLElement>('.rk-reordonnable-poignee');
    if (poignee && document.activeElement !== poignee) poignee.focus();
  });

  const saisir = (indice: number): void => {
    const element = affiches[indice];
    if (element === undefined) return;
    setOrdre([...affiches]);
    setSaisie({ cle: cle(element), origine: indice });
    setAnnonce(textes.saisie(libelleElement(element), indice + 1, affiches.length));
  };
  const deplacerSaisi = (de: number, vers: number): void => {
    const element = ordre?.[de];
    if (!ordre || element === undefined) return;
    setOrdre(deplacer(ordre, de, vers));
    setAnnonce(textes.deplacement(libelleElement(element), vers + 1, ordre.length));
    aFocaliser.current = cle(element);
  };
  const deposer = (rendreFocus: boolean): void => {
    if (!saisie || !ordre) return;
    const indice = indiceDe(ordre, saisie.cle);
    setSaisie(null);
    setOrdre(null);
    setAnnonce(textes.depot(libelleElement(ordre[indice] as T), indice + 1, ordre.length));
    if (indice !== saisie.origine) onChange(ordre);
    if (rendreFocus) aFocaliser.current = saisie.cle;
  };
  const annuler = (): void => {
    if (!saisie) return;
    setSaisie(null);
    setOrdre(null);
    const indice = indiceDe(elements, saisie.cle);
    const element = elements[indice];
    if (element !== undefined) setAnnonce(textes.annulation(libelleElement(element), indice + 1, elements.length));
    aFocaliser.current = saisie.cle;
  };

  const surTouche = (e: EvtClavier<HTMLButtonElement>, indice: number): void => {
    if (desactive || suivi.current || e.altKey || e.ctrlKey || e.metaKey) return;
    if (!saisie) {
      if (e.key === ' ' || e.key === 'Enter') {
        e.preventDefault();
        saisir(indice);
      }
      return;
    }
    const courant = indiceDe(affiches, saisie.cle);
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
        const cible = indiceCible(e.key, courant, affiches.length);
        if (cible === null) break;
        e.preventDefault();
        if (cible !== courant) deplacerSaisi(courant, cible);
      }
    }
  };

  const finirGlisse = (): { de: number; cible: number } | null => {
    const s = suivi.current;
    suivi.current = null;
    setGlisse(null);
    return s?.boites ? { de: s.de, cible: s.cible } : null;
  };
  const annulerGlisse = (): void => {
    const g = finirGlisse();
    const element = g ? elements[g.de] : undefined;
    if (g && element !== undefined) setAnnonce(textes.annulation(libelleElement(element), g.de + 1, elements.length));
  };
  const deposerActuel = useRef(deposer);
  const annulerGlisseActuel = useRef(annulerGlisse);
  useLayoutEffect(() => {
    deposerActuel.current = deposer;
    annulerGlisseActuel.current = annulerGlisse;
  });
  // Échap pendant un glisser au pointeur : le focus n'est pas forcément sur la poignée.
  const enGlisse = glisse !== null;
  useEffect(() => {
    if (!enGlisse) return;
    const surEchap = (e: KeyboardEvent): void => {
      if (e.key !== 'Escape') return;
      e.preventDefault();
      e.stopPropagation();
      annulerGlisseActuel.current();
    };
    document.addEventListener('keydown', surEchap);
    return () => document.removeEventListener('keydown', surEchap);
  }, [enGlisse]);

  const surPointeurBas = (e: EvtPointeur<HTMLButtonElement>, indice: number): void => {
    if (desactive || saisie || suivi.current || (e.pointerType === 'mouse' && e.button !== 0)) return;
    suivi.current = { pointeur: e.pointerId, de: indice, cible: indice, x: e.clientX, y: e.clientY, boites: null, hautListe: 0 };
    e.currentTarget.setPointerCapture(e.pointerId);
  };
  const surPointeurBouge = (e: EvtPointeur<HTMLButtonElement>): void => {
    const s = suivi.current;
    if (!s || e.pointerId !== s.pointeur) return;
    const dy = e.clientY - s.y;
    if (!s.boites) {
      if (Math.hypot(e.clientX - s.x, dy) < SEUIL) return;
      s.boites = elementsDom().map((li) => {
        const r = li.getBoundingClientRect();
        return { haut: r.top, hauteur: r.height };
      });
      s.hautListe = liste.current?.getBoundingClientRect().top ?? 0;
    }
    e.preventDefault();
    const { cible, decalages, emplacement } = placementGlisse(s.boites, s.de, e.clientY);
    s.cible = cible;
    setGlisse({ de: s.de, cible, dy, decalages, haut: emplacement - s.hautListe, hauteur: s.boites[s.de]?.hauteur ?? 0 });
  };
  const surPointeurHaut = (e: EvtPointeur<HTMLButtonElement>): void => {
    if (!suivi.current || e.pointerId !== suivi.current.pointeur) return;
    const g = finirGlisse();
    const element = g ? elements[g.de] : undefined;
    if (!g || element === undefined) return;
    setAnnonce(textes.depot(libelleElement(element), g.cible + 1, elements.length));
    if (g.cible === g.de) return;
    if (racine.current?.contains(document.activeElement)) aFocaliser.current = cle(element);
    onChange(deplacer(elements, g.de, g.cible));
  };
  const surPointeurAnnule = (e: EvtPointeur<HTMLButtonElement>): void => {
    if (suivi.current && e.pointerId === suivi.current.pointeur) annulerGlisse();
  };
  // Le focus quitte la liste pendant une saisie (clic ailleurs) : on dépose. Vérifié après le rendu, car un déplacement au clavier fait perdre
  // un instant le focus à la poignée, rendu juste après.
  const surFocusSortant = (): void => {
    if (!saisie) return;
    setTimeout(() => {
      if (racine.current && !racine.current.contains(document.activeElement)) deposerActuel.current(false);
    }, 0);
  };

  const decalage = (indice: number): { transform: string } | undefined => {
    if (!glisse) return undefined;
    const y = indice === glisse.de ? glisse.dy : (glisse.decalages[indice] ?? 0);
    return y === 0 ? undefined : { transform: `translateY(${String(y)}px)` };
  };
  const estSaisi = (element: T, indice: number): boolean => (glisse ? glisse.de === indice : saisie?.cle === cle(element));

  return <div ref={racine} className="rk-reordonnable">
    <ul ref={liste} className={classes('rk-reordonnable-liste', glisse && 'rk-reordonnable-glisse')} aria-label={libelle} aria-describedby={`${id}-consigne`} onBlur={surFocusSortant}>
      {affiches.map((element, indice) => (
        <li key={cle(element)} className={classes('rk-reordonnable-element', estSaisi(element, indice) && 'rk-reordonnable-saisi')} style={decalage(indice)}>
          <button
            type="button"
            className="rk-reordonnable-poignee"
            aria-label={libelleDeplacer(libelleElement(element))}
            aria-describedby={`${id}-consigne`}
            disabled={desactive}
            onKeyDown={(e) => surTouche(e, indice)}
            onPointerDown={(e) => surPointeurBas(e, indice)}
            onPointerMove={surPointeurBouge}
            onPointerUp={surPointeurHaut}
            onPointerCancel={surPointeurAnnule}
          >
            <Icone nom="deplacer" />
          </button>
          <div className="rk-reordonnable-contenu">{children ? children(element, indice) : libelleElement(element)}</div>
        </li>
      ))}
      {glisse && <li className="rk-reordonnable-emplacement" aria-hidden="true" style={{ top: `${String(glisse.haut)}px`, height: `${String(glisse.hauteur)}px` }} />}
    </ul>
    <p id={`${id}-consigne`} className="rk-sr">{textes.consigne}</p>
    <div className="rk-sr" role="status" aria-live="polite" aria-atomic="true">{annonce}</div>
  </div>;
}
