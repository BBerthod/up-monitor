/**
 * Logique sans framework de `ListeReordonnable`, partagée par la version Vue et la version React : déplacement d'un élément,
 * cible au clavier, placement pendant un glisser au pointeur et annonces des lecteurs d'écran. Positions annoncées comptées à partir de 1.
 */

/**
 * Nouveau tableau où l'élément d'indice `de` est passé à l'indice `vers` (ramené dans la liste) ; `liste` n'est pas modifiée.
 * `de` hors de la liste : une copie inchangée.
 */
export function deplacer<T>(liste: readonly T[], de: number, vers: number): T[] {
  const copie = [...liste];
  if (de < 0 || de >= copie.length) return copie;
  const [element] = copie.splice(de, 1) as [T];
  copie.splice(Math.max(0, Math.min(vers, copie.length)), 0, element);
  return copie;
}

/**
 * Indice où envoyer l'élément saisi après `touche` : ↑ et ↓ d'une place, Début et Fin aux extrémités, sans boucler (au bord, `indice` lui-même).
 * `null` : la touche ne déplace pas, ou `indice` est hors de la liste.
 */
export function indiceCible(touche: string, indice: number, nombre: number): number | null {
  if (indice < 0 || indice >= nombre) return null;
  switch (touche) {
    case 'ArrowUp': return Math.max(0, indice - 1);
    case 'ArrowDown': return Math.min(nombre - 1, indice + 1);
    case 'Home': return 0;
    case 'End': return nombre - 1;
    default: return null;
  }
}

/** Boîte d'un élément de la liste, mesurée au début du glisser (`getBoundingClientRect` : `top`, `height`). */
export type BoiteVerticale = { haut: number; hauteur: number };

export type PlacementGlisse = {
  /** Indice où l'élément serait déposé. */
  cible: number;
  /** Décalage vertical, en pixels, de chaque élément pour ouvrir la place (0 pour l'élément saisi, qui suit le pointeur). */
  decalages: number[];
  /** Haut de l'emplacement cible, dans le repère de `boites`. */
  emplacement: number;
};

/**
 * Placement pendant un glisser au pointeur de l'élément `de`, le pointeur étant à la hauteur `y` (même repère que `boites`) :
 * la cible est le nombre d'autres éléments dont le milieu est au-dessus du pointeur. Les éléments franchis s'écartent de la hauteur
 * de l'élément saisi plus l'écart entre deux éléments.
 */
export function placementGlisse(boites: readonly BoiteVerticale[], de: number, y: number): PlacementGlisse {
  const saisie = boites[de];
  if (!saisie) return { cible: de, decalages: boites.map(() => 0), emplacement: 0 };
  const cible = boites.filter((b, i) => i !== de && b.haut + b.hauteur / 2 < y).length;
  const voisine = boites[de + 1] ?? boites[de - 1];
  const ecart = voisine === undefined ? 0 : voisine.haut > saisie.haut ? voisine.haut - (saisie.haut + saisie.hauteur) : saisie.haut - (voisine.haut + voisine.hauteur);
  const pas = saisie.hauteur + ecart;
  const decalages = boites.map((_, i) => (de < i && i <= cible ? -pas : cible <= i && i < de ? pas : 0));
  const arrivee = boites[cible] as BoiteVerticale;
  const emplacement = cible > de ? arrivee.haut + arrivee.hauteur - saisie.hauteur : arrivee.haut;
  return { cible, decalages, emplacement };
}

/** « Saisi : X, position 2 sur 5. Flèches pour déplacer, Espace pour déposer, Échap pour annuler. » */
export function annonceSaisie(libelle: string, position: number, total: number): string {
  return `Saisi : ${libelle}, position ${String(position)} sur ${String(total)}. Flèches pour déplacer, Espace pour déposer, Échap pour annuler.`;
}

/** « X, position 3 sur 5. » */
export function annonceDeplacement(libelle: string, position: number, total: number): string {
  return `${libelle}, position ${String(position)} sur ${String(total)}.`;
}

/** « X déposé en position 3 sur 5. » */
export function annonceDepot(libelle: string, position: number, total: number): string {
  return `${libelle} déposé en position ${String(position)} sur ${String(total)}.`;
}

/** « Déplacement annulé, X revient en position 2 sur 5. » */
export function annonceAnnulation(libelle: string, position: number, total: number): string {
  return `Déplacement annulé, ${libelle} revient en position ${String(position)} sur ${String(total)}.`;
}

/**
 * Textes de `ListeReordonnable` destinés aux lecteurs d'écran : la consigne liée à la liste par `aria-describedby`, et les annonces
 * de la région `role="status"`, qui reçoivent le libellé de l'élément, sa position (à partir de 1) et le nombre d'éléments.
 */
export type AnnoncesReordonnables = {
  consigne: string;
  saisie: (libelle: string, position: number, total: number) => string;
  deplacement: (libelle: string, position: number, total: number) => string;
  depot: (libelle: string, position: number, total: number) => string;
  annulation: (libelle: string, position: number, total: number) => string;
};

/** Textes français par défaut ; une application en remplace tout ou partie par la prop `libellesAnnonces`. */
export const ANNONCES_REORDONNABLES: AnnoncesReordonnables = {
  consigne: "Pour réordonner au clavier : Espace ou Entrée sur une poignée saisit l'élément, les flèches le déplacent, Espace ou Entrée le dépose, Échap annule.",
  saisie: annonceSaisie,
  deplacement: annonceDeplacement,
  depot: annonceDepot,
  annulation: annonceAnnulation,
};
