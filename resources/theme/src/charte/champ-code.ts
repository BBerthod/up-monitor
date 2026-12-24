/**
 * Noyau de `ChampCode` (Vue et React) : le code est une chaîne de chiffres sans trou, la case `i` affiche le caractère `i`.
 * Fonctions pures : le DOM, le focus et les événements restent dans les composants. Interne au système, non exporté par `index.ts`.
 */

/** Ne garde que les chiffres ASCII. */
export const chiffres = (texte: string): string => texte.replace(/\D/g, '');

/** Écrit `saisie` à partir de la case `index`, par-dessus les chiffres présents, sans trou ni dépassement de `longueur`. `focus` est la case à activer ensuite. */
export function ecrire(valeur: string, index: number, saisie: string, longueur: number): { valeur: string; focus: number } {
  const ajout = chiffres(saisie);
  const debut = Math.max(0, Math.min(index, valeur.length));
  const nouvelle = (valeur.slice(0, debut) + ajout + valeur.slice(debut + ajout.length)).slice(0, longueur);
  return { valeur: nouvelle, focus: Math.min(debut + ajout.length, longueur - 1) };
}

/** Retire le chiffre de la case `index` et décale les suivants : le code reste sans trou. */
export const retirer = (valeur: string, index: number): string => valeur.slice(0, index) + valeur.slice(index + 1);

/**
 * Chiffres d'une saisie dans une case. Une case qui portait déjà un chiffre peut recevoir « 57 » ou « 75 » quand on tape par-dessus : on retire
 * l'ancien chiffre pour ne garder que ce qui vient d'être tapé. Un code complet (saisie semi-automatique) passe tel quel.
 */
export function lireSaisie(brut: string, ancien: string): string {
  const texte = chiffres(brut);
  if (ancien !== '' && texte.length > 1) {
    const i = texte.indexOf(ancien);
    if (i >= 0) return texte.slice(0, i) + texte.slice(i + 1);
  }
  return texte;
}

/** Nombre de cases : entier d'au moins 1. */
export const borner = (longueur: number): number => (Number.isFinite(longueur) ? Math.max(1, Math.floor(longueur)) : 6);

/** Gabarit d'étiquette d'une case : `{n}` devient le rang (à partir de 1), `{total}` le nombre de cases. */
export const etiquetteCase = (gabarit: string, rang: number, total: number): string => gabarit.replaceAll('{n}', String(rang)).replaceAll('{total}', String(total));
