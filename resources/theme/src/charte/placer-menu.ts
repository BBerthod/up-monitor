export type PlacementMenu = {
  x: number;
  y: number;
  /** Hauteur maximale (défilement interne) quand le panneau ne tient pas dans la fenêtre ; `null` sinon. */
  hauteurMax: number | null;
};

type Entree = {
  /** Élément déclencheur, en coordonnées de la fenêtre. */
  ancre: { top: number; bottom: number; right: number };
  /** Dimensions naturelles du panneau, bordures comprises. */
  panneau: { largeur: number; hauteur: number };
  fenetre: { largeur: number; hauteur: number };
  marge?: number;
  ecart?: number;
};

/**
 * Place un menu contextuel sur ordinateur : sous l'ancre, bord droit aligné, s'il y a la place ; sinon au-dessus, sinon décalé vers le haut
 * pour rester dans la fenêtre. Un panneau plus haut que la fenêtre prend toute sa hauteur utile et défile.
 */
export function placerMenu({ ancre, panneau, fenetre, marge = 8, ecart = 4 }: Entree): PlacementMenu {
  const x = Math.max(marge, Math.min(ancre.right - panneau.largeur, fenetre.largeur - panneau.largeur - marge));
  const dessous = fenetre.hauteur - ancre.bottom - ecart - marge;
  const dessus = ancre.top - ecart - marge;
  const utile = fenetre.hauteur - 2 * marge;
  if (panneau.hauteur <= dessous) return { x, y: ancre.bottom + ecart, hauteurMax: null };
  if (panneau.hauteur <= dessus) return { x, y: ancre.top - ecart - panneau.hauteur, hauteurMax: null };
  if (panneau.hauteur <= utile) return { x, y: fenetre.hauteur - marge - panneau.hauteur, hauteurMax: null };
  return { x, y: marge, hauteurMax: utile };
}
