/**
 * Logique sans framework de `Combobox` et de `PaletteCommandes`, partagée par la version Vue et la version React :
 * normalisation du texte, filtrage, option active suivante ou précédente, regroupement, annonce du nombre de résultats.
 */
import { navigationItinerante } from './clavier';

/** Une option de `Combobox`. */
export type OptionCombobox = {
  valeur: string;
  libelle: string;
  /** Ligne secondaire sous le libellé. */
  description?: string | undefined;
  desactive?: boolean | undefined;
  /** Titre du groupe : les options qui le partagent sont rangées ensemble, dans l'ordre de leur première apparition. */
  groupe?: string | undefined;
};

/** Décide si une option reste affichée pour le texte saisi (non normalisé). */
export type FiltreCombobox<T> = (option: T, texte: string) => boolean;

/** Texte sans accents ni casse : « Équipe » et « equipe » se valent. */
export function normaliser(texte: string): string {
  return texte.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

/**
 * Options retenues pour `texte`. Sans `filtre`, le libellé doit contenir le texte, sans tenir compte de la casse ni des accents ;
 * un texte vide, ou fait d'espaces, garde tout. Avec `filtre`, c'est lui seul qui décide (`() => true` coupe le filtrage local).
 */
export function filtrerOptions<T extends { libelle: string }>(options: readonly T[], texte: string, filtre?: FiltreCombobox<T>): T[] {
  if (filtre) return options.filter((o) => filtre(o, texte));
  const cible = normaliser(texte).trim();
  if (cible === '') return [...options];
  return options.filter((o) => normaliser(o.libelle).includes(cible));
}

/**
 * Commandes retenues pour `texte`, pour `PaletteCommandes`. Casse et accents sont ignorés ; un texte vide, ou fait d'espaces, garde tout,
 * dans l'ordre d'origine. Sinon le texte est coupé en mots sur les espaces : une commande reste si chaque mot apparaît dans son libellé
 * ou dans ses mots-clés, dans n'importe quel ordre (chaque mot peut venir d'un endroit différent). Classement stable : d'abord les
 * commandes dont le libellé commence par le texte entier, puis celles dont le libellé le contient, puis les autres ; à rang égal,
 * l'ordre d'origine.
 */
export function filtrerCommandes<T extends { libelle: string; motsCles?: readonly string[] | undefined }>(commandes: readonly T[], texte: string): T[] {
  const cible = normaliser(texte).trim();
  if (cible === '') return [...commandes];
  const mots = cible.split(/\s+/);
  const retenues: { commande: T; rang: number }[] = [];
  for (const commande of commandes) {
    const libelle = normaliser(commande.libelle);
    const motsCles = (commande.motsCles ?? []).map(normaliser);
    if (!mots.every((mot) => libelle.includes(mot) || motsCles.some((m) => m.includes(mot)))) continue;
    retenues.push({ commande, rang: libelle.startsWith(cible) ? 0 : libelle.includes(cible) ? 1 : 2 });
  }
  return retenues.sort((a, b) => a.rang - b.rang).map((r) => r.commande);
}

type Desactivable = { desactive?: boolean | undefined };

/**
 * Indice de l'option active après un pas de `sens` depuis `courant`, en sautant les désactivées et en bouclant.
 * `courant` hors de la liste (-1 : aucune option active) : la première option libre pour `1`, la dernière pour `-1`.
 * `-1` quand aucune option n'est libre.
 */
export function optionActive(options: readonly Desactivable[], courant: number, sens: 1 | -1): number {
  return navigationItinerante({ touche: sens === 1 ? 'ArrowDown' : 'ArrowUp', indice: courant, nombre: options.length, orientation: 'verticale', desactives: (i) => options[i]?.desactive === true }) ?? -1;
}

/** Première option libre (touche Début), ou `-1`. */
export function premiereActive(options: readonly Desactivable[]): number {
  return options.findIndex((o) => !o.desactive);
}

/** Dernière option libre (touche Fin), ou `-1`. */
export function derniereActive(options: readonly Desactivable[]): number {
  return options.findLastIndex((o) => !o.desactive);
}

export type GroupeOptions<T> = {
  /** `null` : les options sans groupe. */
  groupe: string | null;
  /** `index` est la position de l'option dans `plat`, celle que la navigation parcourt. */
  entrees: { option: T; index: number }[];
};

/**
 * Range les options par groupe, dans l'ordre de la première apparition de chaque groupe. `plat` est la liste dans l'ordre d'affichage :
 * c'est elle que le clavier parcourt, et `index` y renvoie.
 */
export function grouper<T extends { groupe?: string | undefined }>(options: readonly T[]): { groupes: GroupeOptions<T>[]; plat: T[] } {
  const parCle = new Map<string | null, T[]>();
  for (const option of options) {
    const cle = option.groupe ? option.groupe : null;
    const liste = parCle.get(cle);
    if (liste) liste.push(option);
    else parCle.set(cle, [option]);
  }
  const plat: T[] = [];
  const groupes: GroupeOptions<T>[] = [];
  for (const [groupe, liste] of parCle) {
    groupes.push({ groupe, entrees: liste.map((option) => ({ option, index: plat.push(option) - 1 })) });
  }
  return { groupes, plat };
}

/** Texte de la région `aria-live` : « 3 résultats disponibles », ou `vide` quand il n'y en a aucun. `formater` remplace le texte pour `nombre` > 0 (traduction). */
export function annonceResultats(nombre: number, vide: string, formater?: (nombre: number) => string): string {
  if (nombre <= 0) return vide;
  if (formater) return formater(nombre);
  return nombre === 1 ? '1 résultat disponible' : `${String(nombre)} résultats disponibles`;
}
