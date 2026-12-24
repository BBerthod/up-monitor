/**
 * Compensation du verrou de défilement, partagée par `Modale` et `PanneauLateral` (Vue et React). Le verrou pose `overflow: hidden` sur `html` ;
 * la barre de défilement classique disparaît et le contenu s'élargit. La largeur de cette barre, mesurée avant l'ouverture du premier dialogue,
 * est rendue par `padding-inline-end` via `--rk-compensation-defilement`. Une page qui ne défile pas n'a pas de barre : la mesure vaut 0 et rien n'est posé.
 */
const PROPRIETE = '--rk-compensation-defilement';

/** À appeler avant `showModal()`, quand aucun dialogue de la charte n'est encore ouvert. */
export function poserCompensationDefilement(): void {
  const racine = document.documentElement;
  // Une gouttière déjà réservée par la page reste en place malgré `overflow: hidden` : rien à compenser.
  if (getComputedStyle(racine).getPropertyValue('scrollbar-gutter').includes('stable')) return;
  const largeur = window.innerWidth - racine.clientWidth;
  if (largeur > 0) racine.style.setProperty(PROPRIETE, `${largeur}px`);
}

/** À appeler quand le dernier dialogue de la charte se ferme. */
export function retirerCompensationDefilement(): void {
  document.documentElement.style.removeProperty(PROPRIETE);
}
