import { navigationItinerante, pieger, type ToucheClavier } from './clavier';

export const ongletsParDefaut = [
  { id: 'activite', libelle: 'Activité' },
  { id: 'assistant', libelle: 'Assistant' },
] as const;

export const libellePanneau = 'Activité et assistant';
export const libelleFermerPanneau = 'Fermer le panneau';

export function deplacerOnglet(
  e: ToucheClavier & { target: EventTarget | null; preventDefault(): void },
  liste: HTMLElement
): number | null {
  if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || !(e.target instanceof Element)) return null;
  const onglet = e.target.closest<HTMLButtonElement>('[role="tab"]');
  const boutons = Array.from(liste.querySelectorAll<HTMLButtonElement>('[role="tab"]'));
  const indice = onglet ? boutons.indexOf(onglet) : -1;
  if (indice < 0) return null;
  const cible = navigationItinerante({ touche: e.key, indice, nombre: boutons.length, orientation: 'horizontale' });
  if (cible !== null) {
    e.preventDefault();
    boutons[cible]?.focus();
  }
  return cible;
}

export function suivreLargeurPanneau(panneau: HTMLElement, actualiser: (etroit: boolean) => void): () => void {
  const fenetre = panneau.ownerDocument.defaultView;
  const requete = fenetre?.matchMedia?.('(max-width: 599px)');
  const changer = () => actualiser(requete?.matches ?? false);
  changer();
  requete?.addEventListener?.('change', changer);
  return () => requete?.removeEventListener?.('change', changer);
}

export function activerModalitePanneau(panneau: HTMLElement, fermer: () => void): () => void {
  const document = panneau.ownerDocument;
  const surTouche = (e: KeyboardEvent): void => {
    if (e.defaultPrevented || e.isComposing) return;
    if (e.key === 'Escape') {
      e.preventDefault();
      fermer();
    } else {
      pieger(e, panneau, estTabulableDansPanneau);
    }
  };
  document.addEventListener('keydown', surTouche);
  if (!panneau.contains(document.activeElement)) {
    const cible = panneau.querySelector<HTMLElement>('[role="tab"][tabindex="0"], .rk-panneau-onglets-fermer');
    cible?.focus();
  }
  return () => document.removeEventListener('keydown', surTouche);
}

function estTabulableDansPanneau(element: HTMLElement): boolean {
  if (element.tabIndex < 0 || element.closest('[hidden], [inert]')) return false;
  if (element.checkVisibility) return element.checkVisibility({ checkVisibilityCSS: true });
  const style = element.ownerDocument.defaultView?.getComputedStyle(element);
  return style?.visibility !== 'hidden' && style?.visibility !== 'collapse' && element.getClientRects().length > 0;
}
