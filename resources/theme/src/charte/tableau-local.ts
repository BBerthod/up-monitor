/**
 * Tri et pagination côté client de `Tableau`, partagés par la version Vue et la version React.
 * Pour de gros volumes ou une pagination par lien, le tri et le découpage restent côté serveur.
 */
export type TriLocal = { cle: string; sens: 'asc' | 'desc' };

export type OptionsTriLocal<T> = {
  /** Valeur d'une cellule ; `ligne[cle]` par défaut. */
  valeur?: ((ligne: T, cle: string) => unknown) | undefined;
  /** Comparateur ascendant d'une colonne ; il l'emporte sur `valeur` pour sa clé. Le sens `desc` l'inverse. */
  comparateurs?: Record<string, (a: T, b: T) => number> | undefined;
};

export type PagePaginee<T> = {
  lignes: T[];
  /** Page effective, bornée à [1, nombrePages]. */
  page: number;
  nombrePages: number;
  /** Indices 1-based de la première et de la dernière ligne de la page ; 0 et 0 si la liste est vide. */
  debut: number;
  fin: number;
  total: number;
};

const collateur = new Intl.Collator('fr', { numeric: true, sensitivity: 'base' });
const formatMilliers = new Intl.NumberFormat('fr-CH');

const estVide = (v: unknown): boolean => v === null || v === undefined || v === '';

/**
 * Compare deux valeurs de cellule, dans l'ordre croissant : nombres et `Date` par valeur, booléens (false avant true),
 * chaînes par collation française (accents et casse ignorés, « Lot 2 » avant « Lot 10 »). Les valeurs vides
 * (`null`, `undefined`, `''`) viennent après toutes les autres. Des types différents se comparent comme des chaînes.
 */
export function comparerValeurs(a: unknown, b: unknown): number {
  const videA = estVide(a);
  const videB = estVide(b);
  if (videA || videB) return videA === videB ? 0 : videA ? 1 : -1;
  if (typeof a === 'number' && typeof b === 'number') return a - b || 0;
  if (a instanceof Date && b instanceof Date) return a.getTime() - b.getTime() || 0;
  if (typeof a === 'boolean' && typeof b === 'boolean') return Number(a) - Number(b);
  return collateur.compare(String(a), String(b));
}

/**
 * Trie des lignes selon `tri` et rend un nouveau tableau (tri stable). `tri` à `null` rend une copie dans l'ordre d'origine.
 * Les cellules vides vont toujours en fin, quel que soit le sens.
 */
export function trierLignes<T>(lignes: readonly T[], tri: TriLocal | null | undefined, options: OptionsTriLocal<T> = {}): T[] {
  if (!tri) return [...lignes];
  const { cle, sens } = tri;
  const facteur = sens === 'desc' ? -1 : 1;
  const personnalise = options.comparateurs?.[cle];
  if (personnalise) return lignes.map((ligne, i) => ({ ligne, i })).sort((x, y) => facteur * personnalise(x.ligne, y.ligne) || x.i - y.i).map((x) => x.ligne);
  const lire = options.valeur ?? ((ligne: T, c: string): unknown => (ligne as Record<string, unknown>)[c]);
  return lignes
    .map((ligne, i) => ({ ligne, i, v: lire(ligne, cle) }))
    .sort((x, y) => {
      const videX = estVide(x.v);
      const videY = estVide(y.v);
      if (videX || videY) return videX === videY ? x.i - y.i : videX ? 1 : -1;
      return facteur * comparerValeurs(x.v, y.v) || x.i - y.i;
    })
    .map((x) => x.ligne);
}

/**
 * Découpe une liste en pages. `page` est bornée à [1, nombrePages], `nombrePages` vaut au moins 1.
 * `parPage` à 0 ou moins, `Infinity` ou `NaN` donne une seule page.
 */
export function paginer<T>(lignes: readonly T[], page: number, parPage: number): PagePaginee<T> {
  const total = lignes.length;
  const taille = Number.isFinite(parPage) && parPage > 0 ? Math.max(Math.floor(parPage), 1) : Math.max(total, 1);
  const nombrePages = Math.max(Math.ceil(total / taille), 1);
  const courante = Math.min(Math.max(Math.trunc(Number.isFinite(page) ? page : 1), 1), nombrePages);
  const depart = (courante - 1) * taille;
  const extrait = lignes.slice(depart, depart + taille);
  return { lignes: extrait, page: courante, nombrePages, debut: extrait.length === 0 ? 0 : depart + 1, fin: extrait.length === 0 ? 0 : depart + extrait.length, total };
}

/** Libellé d'une plage : « 1–20 sur 134 » (milliers formatés `fr-CH`), « 0 sur 0 » si la liste est vide. */
export function libellePlage({ debut, fin, total }: { debut: number; fin: number; total: number }): string {
  if (total <= 0) return '0 sur 0';
  return `${formatMilliers.format(debut)}–${formatMilliers.format(fin)} sur ${formatMilliers.format(total)}`;
}
