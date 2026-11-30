import { Pictogramme } from './Pictogramme';

export interface BoutonRechercheProps {
  libelle: string;
  titre?: string | undefined;
  onRechercher?: ((declencheur: HTMLElement) => void) | undefined;
}

/**
 * Déclencheur de recherche de la coque : loupe, libellé et raccourci ⌘K. Interne : le menu latéral et l'en-tête d'ordinateur rendent le même bouton.
 * `onRechercher` reçoit le bouton réellement cliqué, pour que l'application y ancre son panneau et y rende le focus.
 */
export function BoutonRecherche({ libelle, titre, onRechercher }: BoutonRechercheProps) {
  return (
    <button type="button" className="champ-recherche rk-menu-recherche" aria-label={libelle} aria-keyshortcuts="Meta+K Control+K" title={titre} onClick={(e) => onRechercher?.(e.currentTarget)}>
      <Pictogramme nom="recherche" />
      <span className="rk-libelle">{libelle}</span>
      <kbd aria-hidden="true">⌘K</kbd>
    </button>
  );
}
