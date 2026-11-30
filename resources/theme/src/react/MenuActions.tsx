import { createContext, useCallback, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { champDeSaisie, cibleMenu, pieger, premierChamp } from '../charte/clavier';
import { placerMenu, type PlacementMenu } from '../charte/placer-menu';
import { Pictogramme } from './Pictogramme';
import { classes } from './types';

const ENTREES = '[role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"]';

type ContexteMenu = {
  /** Vue affichée : `null` pour la vue principale. */
  vue: string | null;
  libelleRetour: string;
  ouvrirVue: (id: string) => void;
  retour: () => void;
  fermer: (rendreFocus: boolean) => void;
};

const ContexteMenuActions = createContext<ContexteMenu | null>(null);
/** Vrai sous une `VueMenu` : ses entrées s'affichent même quand la vue principale est masquée. */
const ContexteDansVue = createContext(false);

function useMenu(): ContexteMenu {
  const menu = useContext(ContexteMenuActions);
  if (menu === null) throw new Error('VueMenu, GroupeMenu et EntreeMenu se placent dans un MenuActions.');
  return menu;
}

export interface MenuActionsProps {
  ouvert: boolean;
  /** Élément déclencheur : le panneau se place sous lui, et le focus lui revient à la fermeture au clavier ou après une sélection. */
  ancre: HTMLElement | null;
  /** Nom accessible du menu. */
  libelle: string;
  /** Appelée à chaque demande de fermeture (Échap, clic extérieur, sélection) ; le parent met `ouvert` à jour. */
  onFermer: () => void;
  /** Libellé du bouton qui quitte une sous-vue. */
  libelleRetour?: string | undefined;
  /** Entrées (`EntreeMenu`), groupes (`GroupeMenu`) et sous-vues (`VueMenu`). */
  children?: ReactNode;
}

function Panneau({ ancre, libelle, onFermer, libelleRetour, children }: Omit<MenuActionsProps, 'ouvert' | 'libelleRetour'> & { libelleRetour: string }) {
  const panneau = useRef<HTMLDivElement>(null);
  const voile = useRef<HTMLDivElement>(null);
  const derniereVue = useRef<string | null>(null);
  const [vue, setVue] = useState<string | null>(null);
  const [place, setPlace] = useState<PlacementMenu | null>(null);

  const fermer = useCallback(
    (rendreFocus: boolean): void => {
      onFermer();
      if (rendreFocus && ancre?.isConnected) ancre.focus();
    },
    [onFermer, ancre],
  );
  const ouvrirVue = useCallback((id: string): void => {
    derniereVue.current = id;
    setVue(id);
  }, []);
  const retour = useCallback((): void => setVue(null), []);
  const contexte = useMemo<ContexteMenu>(() => ({ vue, libelleRetour, ouvrirVue, retour, fermer }), [vue, libelleRetour, ouvrirVue, retour, fermer]);

  // Couche supérieure : le voile d'abord, le panneau par-dessus. Un `<dialog>` en verre (`backdrop-filter`) devient le bloc conteneur des éléments
  // `position: fixed` et son `overflow: hidden` couperait le menu ; en couche supérieure, il se place dans la fenêtre. Déclaré avant le placement,
  // qui mesure un panneau affiché. Garde pour les environnements sans API popover.
  useLayoutEffect(() => {
    for (const el of [voile.current, panneau.current]) if (el && typeof el.showPopover === 'function') el.showPopover();
  }, []);

  // Placement mesuré avant l'affichage, et à chaque changement de vue (la hauteur change). Sous 1024 px le CSS l'ignore : feuille basse.
  const placer = useCallback((): void => {
    const p = panneau.current;
    if (!p || !ancre) return;
    const r = ancre.getBoundingClientRect();
    const neuf = placerMenu({
      ancre: { top: r.top, bottom: r.bottom, right: r.right },
      panneau: { largeur: p.offsetWidth || 256, hauteur: p.scrollHeight + p.offsetHeight - p.clientHeight },
      fenetre: { largeur: window.innerWidth, hauteur: window.innerHeight },
    });
    setPlace((ancien) => (ancien && ancien.x === neuf.x && ancien.y === neuf.y && ancien.hauteurMax === neuf.hauteurMax ? ancien : neuf));
  }, [ancre]);
  useLayoutEffect(placer, [placer, vue]);

  // La hauteur change sans changement de vue (un message d'erreur qui apparaît) : même calcul. Sans `ResizeObserver` (SSR, happy-dom), rien.
  useEffect(() => {
    const p = panneau.current;
    if (!p || typeof ResizeObserver === 'undefined') return;
    const observateur = new ResizeObserver(placer);
    observateur.observe(p);
    return () => observateur.disconnect();
  }, [placer]);

  // Le focus va à la première entrée (« Retour » dans une sous-vue) ; en revenant, à l'entrée qui avait ouvert la vue.
  useEffect(() => {
    const p = panneau.current;
    if (!p) return;
    const ouvreur = vue === null && derniereVue.current !== null ? [...p.querySelectorAll<HTMLElement>('[data-ouvre]')].find((e) => e.dataset.ouvre === derniereVue.current) : undefined;
    (ouvreur ?? premierChamp(p.querySelector('[data-formulaire]')) ?? p.querySelector<HTMLElement>(ENTREES))?.focus();
  }, [vue]);

  const surTouche = (e: KeyboardEvent<HTMLDivElement>): void => {
    const formulaire = panneau.current?.querySelector('[data-formulaire]') != null;
    if (e.key === 'Tab' && formulaire && panneau.current) {
      pieger(e, panneau.current);
      e.stopPropagation();
      return;
    }
    if (e.key === 'Escape' || e.key === 'Tab') {
      e.preventDefault();
      e.stopPropagation();
      if (e.key === 'Escape' && vue !== null) retour();
      else fermer(true);
      return;
    }
    if (champDeSaisie(document.activeElement)) return;
    const entrees = [...(panneau.current?.querySelectorAll<HTMLElement>(ENTREES) ?? [])];
    const cible = cibleMenu(e.key, entrees.indexOf(document.activeElement as HTMLElement), entrees.length);
    if (cible === null) return;
    e.preventDefault();
    entrees[cible]?.focus();
  };

  const style = place
    ? ({ '--rk-menu-actions-x': `${String(place.x)}px`, '--rk-menu-actions-y': `${String(place.y)}px`, '--rk-menu-actions-hauteur-max': place.hauteurMax === null ? undefined : `${String(place.hauteurMax)}px` } as CSSProperties)
    : undefined;

  return (
    <>
      <div ref={voile} popover="manual" className="rk-menu-actions-voile" aria-hidden="true" onClick={() => fermer(false)} />
      <div ref={panneau} popover="manual" role="menu" aria-label={libelle} className="rk-menu-actions verre-flottant" style={style} onKeyDown={surTouche}>
        <ContexteMenuActions.Provider value={contexte}>{children}</ContexteMenuActions.Provider>
      </div>
    </>
  );
}

/**
 * Menu d'actions contextuel (pas la navigation) : panneau `verre-flottant` ancré sous `ancre` à partir de 1024 px, feuille basse en dessous.
 * Rendu dans `body` quand `ouvert` est vrai (dans le `<dialog>` ouvert qui contient l'ancre, s'il y en a un : une modale rend le reste de la page inerte), en couche supérieure (`popover="manual"`) : une modale en verre ne le coupe pas. `role="menu"` : le focus va à la première entrée, flèches haut et bas, Début et Fin naviguent,
 * Échap (qui, dans une sous-vue, revient d'abord à la vue principale) et Tab ferment en rendant le focus à l'ancre, un clic extérieur ferme. Une sélection ferme le menu, sauf si l'entrée ouvre une sous-vue.
 */
export function MenuActions({ ouvert, ancre, libelle, onFermer, libelleRetour = 'Retour', children }: MenuActionsProps) {
  if (!ouvert || typeof document === 'undefined') return null;
  // Une modale ouverte par `showModal()` rend inerte tout ce qui est hors d'elle : l'ancre dans un `<dialog>` ouvert y loge le menu.
  return createPortal(
    <Panneau ancre={ancre} libelle={libelle} onFermer={onFermer} libelleRetour={libelleRetour}>
      {children}
    </Panneau>,
    ancre?.closest('dialog[open]') ?? document.body,
  );
}

export interface VueMenuProps {
  /** Identifiant que `EntreeMenu` donne à sa prop `ouvre`. */
  id: string;
  /** Titre de la sous-vue, sous le bouton « Retour ». */
  titre: string;
  /** Vue de formulaire : des champs de saisie y côtoient les entrées. Tab circule dans le panneau, les flèches, Début et Fin laissent les champs tranquilles, le focus initial va au premier champ. */
  formulaire?: boolean | undefined;
  children?: ReactNode;
}

/** Sous-vue d'un `MenuActions` : affichée à la place de la vue principale quand une entrée l'ouvre, avec un bouton « Retour » en tête. */
export function VueMenu({ id, titre, formulaire = false, children }: VueMenuProps) {
  const menu = useMenu();
  if (menu.vue !== id) return null;
  return (
    <ContexteDansVue.Provider value>
      <div className="rk-menu-actions-vue" data-formulaire={formulaire ? '' : undefined}>
        <button type="button" role="menuitem" tabIndex={-1} className="rk-menu-actions-entree" onClick={menu.retour}>
          <span className="rk-menu-actions-precedent" aria-hidden="true">
            <Pictogramme nom="chevron" />
          </span>
          <span className="rk-menu-actions-texte">
            <span className="rk-menu-actions-libelle">{menu.libelleRetour}</span>
          </span>
        </button>
        <div role="group" aria-label={titre} className="rk-menu-actions-groupe">
          <p className="menu-rubrique" aria-hidden="true">{titre}</p>
          {children}
        </div>
      </div>
    </ContexteDansVue.Provider>
  );
}

export interface GroupeMenuProps {
  /** Titre du groupe, en capitales (`.menu-rubrique`) ; nom accessible du groupe. */
  titre: string;
  children?: ReactNode;
}

/** Groupe titré d'entrées d'un `MenuActions`. */
export function GroupeMenu({ titre, children }: GroupeMenuProps) {
  const menu = useMenu();
  const dansVue = useContext(ContexteDansVue);
  if (menu.vue !== null && !dansVue) return null;
  return (
    <div role="group" aria-label={titre} className="rk-menu-actions-groupe">
      <p className="menu-rubrique" aria-hidden="true">{titre}</p>
      {children}
    </div>
  );
}

export interface EntreeMenuProps {
  libelle: string;
  /** Ligne secondaire sous le libellé. */
  description?: string | undefined;
  /** Désactivée : l'entrée reste atteignable au clavier, mais ne se sélectionne pas. */
  desactive?: boolean | undefined;
  /** Sous-ligne affichée quand l'entrée est désactivée, reliée à l'entrée par `aria-describedby`. */
  raison?: string | undefined;
  danger?: boolean | undefined;
  /** Défini : l'entrée est un `menuitemradio` (`aria-checked`, ou `menuitemcheckbox` avec `typeCoche="case"`) et affiche une coche quand il est vrai. */
  coche?: boolean | undefined;
  /** `radio` (défaut) : un choix parmi d'autres ; `case` : une case à cocher, qui garde le menu ouvert par défaut. Sans effet sans `coche`. */
  typeCoche?: 'radio' | 'case' | undefined;
  /** La sélection ne ferme pas le menu (bascules successives). Par défaut vrai pour une case, faux sinon. */
  garderOuvert?: boolean | undefined;
  /** Faux : la sélection ferme le menu sans rendre le focus à l'ancre (l'action retire l'ancre du document). Vrai par défaut ; sans effet avec `ouvre` ou `garderOuvert`. */
  rendreFocus?: boolean | undefined;
  /** Valeur courante, affichée à droite du libellé (texte court) ; elle fait partie du nom accessible. Avec `ouvre`, le chevron la suit. */
  valeur?: string | undefined;
  /** Identifiant d'une `VueMenu` : l'entrée l'ouvre au lieu de sélectionner. */
  ouvre?: string | undefined;
  /** Appelée à la sélection ; le menu se ferme ensuite, sauf si l'entrée ouvre une vue. */
  onSelection?: (() => void) | undefined;
}

/** Entrée d'un `MenuActions`. */
export function EntreeMenu({ libelle, description, desactive = false, raison, danger = false, coche, typeCoche = 'radio', garderOuvert, rendreFocus = true, valeur, ouvre, onSelection }: EntreeMenuProps) {
  const menu = useMenu();
  const dansVue = useContext(ContexteDansVue);
  const id = useId().replaceAll(':', '');
  if (menu.vue !== null && !dansVue) return null;
  const idDescription = `entree-menu-${id}-description`;
  const idRaison = `entree-menu-${id}-raison`;
  const raisonAffichee = desactive && raison ? raison : undefined;
  const decrit = [description ? idDescription : undefined, raisonAffichee ? idRaison : undefined].filter(Boolean).join(' ') || undefined;
  return (
    <button
      type="button"
      role={coche === undefined ? 'menuitem' : typeCoche === 'case' ? 'menuitemcheckbox' : 'menuitemradio'}
      aria-checked={coche}
      aria-disabled={desactive || undefined}
      aria-describedby={decrit}
      tabIndex={-1}
      data-ouvre={ouvre}
      className={classes('rk-menu-actions-entree', danger && 'rk-menu-actions-danger')}
      onClick={() => {
        if (desactive) return;
        if (ouvre !== undefined) {
          menu.ouvrirVue(ouvre);
          return;
        }
        onSelection?.();
        if (!(garderOuvert ?? (coche !== undefined && typeCoche === 'case'))) menu.fermer(rendreFocus);
      }}
    >
      {coche !== undefined && (
        <span className="rk-menu-actions-coche" aria-hidden="true">
          {coche && (
            <svg className="rk-icone" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" focusable="false">
              <path d="M20 6 9 17l-5-5" />
            </svg>
          )}
        </span>
      )}
      <span className="rk-menu-actions-texte">
        <span className="rk-menu-actions-libelle">{libelle}</span>
        {description && <span id={idDescription} className="rk-menu-actions-detail">{description}</span>}
        {raisonAffichee && <span id={idRaison} className="rk-menu-actions-detail">{raisonAffichee}</span>}
      </span>
      {valeur && <span className="rk-menu-actions-valeur">{valeur}</span>}
      {ouvre !== undefined && (
        <span className="rk-menu-actions-suite" aria-hidden="true">
          <Pictogramme nom="chevron" />
        </span>
      )}
    </button>
  );
}
