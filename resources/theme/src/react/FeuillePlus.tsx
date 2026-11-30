import { useEffect, useRef, type ReactNode } from 'react';
import { modaleDuDessus } from '../charte/modales-ouvertes';

export interface FeuillePlusProps {
  ouvert: boolean;
  /** Demande de fermeture : Échap ou clic sur le voile. L'application passe `ouvert` à `false`. */
  onFermer: () => void;
  /** Identifiant de la feuille, repris par `aria-controls` de l'ouvreur (« menu-plus » par défaut, comme `plusControle` de la coque). */
  id?: string | undefined;
  /** `PanneauPlus` et le compte de l'application. */
  children?: ReactNode;
}

/**
 * Conteneur du panneau « Plus » du mobile (sous 1024 px) : un voile transparent sous la barre d'onglets, qui garde ses clics, et une feuille posée
 * juste au-dessus d'elle. Fermée, elle ne rend rien. Échap et un clic sur le voile appellent `onFermer` ; Échap rend le focus à l'ouvreur actionné (l'élément
 * focalisé à l'ouverture qui porte `aria-controls="<id>"`), sinon au premier bouton ouvreur visible (`[aria-controls="<id>"]`) ; le voile laisse le focus où il est.
 * Une modale ouverte (`Modale`, `ModaleConfirmation`) rend la feuille inerte : Échap, déjà annulé
 * ou destiné à la modale, ne la ferme pas et n'est pas annulé (sinon le navigateur ne fermerait pas la modale). Rien n'est déplacé à l'ouverture : l'ouvreur porte `aria-expanded`, c'est l'application qui le pose.
 * La fermeture au changement de route reste à l'application.
 * Conseil : rendre la feuille après la barre d'onglets dans le document (par exemple juste après `CoqueRadiank`, la position étant fixe), pour que Tab,
 * depuis l'onglet « Plus » ouvert, entre dans la feuille.
 */
export function FeuillePlus({ ouvert, onFermer, id = 'menu-plus', children }: FeuillePlusProps) {
  const fermerActuel = useRef(onFermer);
  useEffect(() => { fermerActuel.current = onFermer; });
  useEffect(() => {
    if (!ouvert) return;
    // L'ouvreur réellement actionné à l'ouverture, au clic comme au clavier ; oublié à la fermeture avec l'écouteur.
    const actif = document.activeElement;
    const memorise = actif instanceof HTMLElement && actif.getAttribute('aria-controls') === id ? actif : undefined;
    const touche = (e: KeyboardEvent): void => {
      if (e.key !== 'Escape' || e.defaultPrevented || modaleDuDessus() !== null) return;
      e.preventDefault();
      fermerActuel.current();
      const cible = memorise && memorise.isConnected && memorise.offsetParent !== null
        ? memorise
        : [...document.querySelectorAll<HTMLElement>(`[aria-controls="${id}"]`)].find((el) => el.offsetParent !== null);
      cible?.focus();
    };
    document.addEventListener('keydown', touche);
    return () => document.removeEventListener('keydown', touche);
  }, [ouvert, id]);
  if (!ouvert) return null;
  return (
    <>
      <div className="rk-feuille-plus-voile" aria-hidden="true" onClick={onFermer} />
      <div id={id} className="rk-feuille-plus">{children}</div>
    </>
  );
}
