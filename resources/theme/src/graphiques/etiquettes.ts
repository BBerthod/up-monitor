import { largeurTexte } from './outils';

const MOIS_COURT: Record<string, string> = {
  janvier: 'janv.',
  février: 'févr.',
  mars: 'mars',
  avril: 'avr.',
  mai: 'mai',
  juin: 'juin',
  juillet: 'juil.',
  août: 'août',
  septembre: 'sept.',
  octobre: 'oct.',
  novembre: 'nov.',
  décembre: 'déc.',
};

/** Abrège les mois français ; les autres libellés reçoivent une ellipse au-delà du budget. */
export function abregerEtiquette(libelle: string, budget = Infinity): string {
  const brut = libelle.trim();
  if (brut === '') return brut;
  const mots = brut.split(/\s+/);
  const premier = (mots[0] ?? '').toLowerCase();
  const court = MOIS_COURT[premier];
  if (court !== undefined) {
    const initiale = mots[0]?.charAt(0) ?? '';
    return initiale !== initiale.toLowerCase() ? court.charAt(0).toUpperCase() + court.slice(1) : court;
  }
  return libelle.length <= budget ? libelle : `${libelle.slice(0, Math.max(0, budget - 1)).trimEnd()}…`;
}

const MOIS = new Set([...Object.keys(MOIS_COURT), ...Object.values(MOIS_COURT)]);

/** Écart entre l'étiquette d'axe et le tracé, défaut d'ECharts. */
const MARGE_ETIQUETTE = 8;

/** Au plus huit étiquettes d'abscisse. */
const MAX_VISIBLES = 8;

type Mesure = (texte: string) => number;

/** IBM Plex Mono, police des étiquettes d'axe : chasse fixe de 0,6 em. */
export function largeurMono(texte: string, taille = 11): number {
  return Math.ceil(texte.length * taille * 6 / 10);
}

/** Temporelle si chaque libellé non vide commence par un chiffre ou un mois français ; nominale sinon. */
export function natureCategories(categories: readonly string[]): 'temporelle' | 'nominale' {
  const temporel = (libelle: string): boolean => /^\d/.test(libelle) || MOIS.has((libelle.split(/\s+/)[0] ?? '').toLowerCase());
  return categories.map((c) => c.trim()).filter((c) => c !== '').every(temporel) ? 'temporelle' : 'nominale';
}

/** Coupe au plus long préfixe qui tient avec « … ». */
function tronquer(texte: string, largeur: number, mesure: Mesure): string {
  if (mesure(texte) <= largeur) return texte;
  for (let k = texte.length - 1; k > 0; k--) {
    const coupe = `${texte.slice(0, k).trimEnd()}…`;
    if (mesure(coupe) <= largeur) return coupe;
  }
  return '…';
}

/** Ajuste un libellé à une largeur : entier, sinon deux lignes coupées au plus près du milieu, sinon seconde ligne avec « … ». */
export function ajusterLibelle(libelle: string, largeur: number, mesure: Mesure): string {
  const texte = libelle.trim();
  if (mesure(texte) <= largeur) return texte;
  const mots = texte.split(/\s+/);
  if (mots.length < 2) return tronquer(texte, largeur, mesure);
  const coupes = mots.slice(1).map((_, k) => [mots.slice(0, k + 1).join(' '), mots.slice(k + 1).join(' ')] as const);
  const milieu = texte.length / 2;
  const tenantes = coupes
    .filter(([tete, reste]) => mesure(tete) <= largeur && mesure(reste) <= largeur)
    .sort(([a], [b]) => Math.abs(a.length - milieu) - Math.abs(b.length - milieu));
  if (tenantes[0]) return tenantes[0].join('\n');
  // Un premier mot trop long est coupé lui aussi : la seconde ligne garde de quoi distinguer les libellés.
  const [debut, reste] = coupes.filter(([tete]) => mesure(tete) <= largeur).at(-1) ?? [tronquer(mots[0] ?? '', largeur, mesure), mots.slice(1).join(' ')];
  return `${debut}\n${tronquer(reste, largeur, mesure)}`;
}

/** Géométrie horizontale d'un axe de catégories en bas, en pixels. */
export type GeometrieAbscisse = {
  /** Largeur du conteneur. */
  largeur: number;
  /** Marges gauche et droite de la grille. */
  gauche: number;
  droite: number;
  /** Marge droite que les étiquettes ne franchissent pas, hors réserve d'étiquettes directes (défaut : `droite`). */
  bordDroit?: number;
  /** Étiquettes de l'axe des valeurs, à gauche du tracé. */
  valeurs?: readonly string[];
  /** Courbe : points sur les bords, première étiquette alignée à gauche, dernière à droite. */
  ligne?: boolean;
};

/** Place prise à gauche du tracé par l'axe des valeurs. */
function reserveValeurs(g: GeometrieAbscisse): number {
  return Math.max(0, ...(g.valeurs ?? []).map((v) => largeurMono(v, 12))) + MARGE_ETIQUETTE;
}

/** Largeur du tracé : conteneur moins marges de grille et axe des valeurs. */
function largeurUtile(g: GeometrieAbscisse): number {
  return Math.max(1, g.largeur - g.gauche - g.droite - reserveValeurs(g));
}

type Ancre = { x: number; alignement: 'gauche' | 'centre' | 'droite' };

/** Position et alignement réels d'une étiquette : centre de bande en barres, point aligné aux extrémités en courbe. */
function ancre(i: number, n: number, ligne: boolean, origine: number, longueur: number): Ancre {
  if (!ligne) return { x: origine + (i + 0.5) * longueur / n, alignement: 'centre' };
  return { x: origine + i * longueur / Math.max(1, n - 1), alignement: i === 0 ? 'gauche' : i === n - 1 ? 'droite' : 'centre' };
}

/** Bords gauche et droit d'une étiquette de largeur donnée. */
function etendue(a: Ancre, largeur: number): [number, number] {
  if (a.alignement === 'gauche') return [a.x, a.x + largeur];
  if (a.alignement === 'droite') return [a.x - largeur, a.x];
  return [a.x - largeur / 2, a.x + largeur / 2];
}

/** Place d'une étiquette : jusqu'à mi-chemin de ses voisines affichées moins 4 px d'air, et dans les bords du graphique. */
function place(a: Ancre, avant: Ancre | undefined, apres: Ancre | undefined, bords: readonly [number, number]): number {
  const gauche = a.x - (avant ? (avant.x + a.x) / 2 + 4 : bords[0]);
  const droite = (apres ? (a.x + apres.x) / 2 - 4 : bords[1]) - a.x;
  return a.alignement === 'gauche' ? droite : a.alignement === 'droite' ? gauche : 2 * Math.min(gauche, droite);
}

/** Index affichés d'un pas régulier depuis 0. */
const regulier = (n: number, pas: number): number[] => Array.from({ length: Math.ceil(n / pas) }, (_, k) => k * pas);

/**
 * Étiquettes d'abscisse. Nominales : jamais sautées jusqu'à huit, ajustées à leur place sur deux lignes au plus.
 * Temporelles : entières, au plus petit pas qui garde 12 px entre voisines ; celles qui débordent du graphique sont omises.
 * Les cases vides ne se dessinent pas.
 */
export function etiquettesAbscisse(categories: readonly string[], g: GeometrieAbscisse): string[] {
  const n = categories.length;
  const origine = g.gauche + reserveValeurs(g);
  const longueur = largeurUtile(g);
  const ancres = categories.map((_, i) => ancre(i, n, g.ligne === true, origine, longueur));
  const bords = [g.gauche, g.largeur - (g.bordDroit ?? g.droite)] as const;
  const pasMinimum = Math.max(1, Math.ceil(n / MAX_VISIBLES));
  const sortie = categories.map(() => '');
  if (natureCategories(categories) === 'nominale') {
    const affiches = regulier(n, pasMinimum);
    const voisine = (j: number | undefined): Ancre | undefined => (j === undefined ? undefined : ancres[j]);
    affiches.forEach((i, k) => {
      sortie[i] = ajusterLibelle(categories[i] ?? '', place(ancres[i] as Ancre, voisine(affiches[k - 1]), voisine(affiches[k + 1]), bords), largeurMono);
    });
    return sortie;
  }
  const textes = categories.map((c) => abregerEtiquette(c));
  const cadre = (i: number): [number, number] => etendue(ancres[i] as Ancre, largeurMono(textes[i] ?? ''));
  const espace = (pas: number): boolean => regulier(n, pas).every((i, k, l) => k === 0 || cadre(i)[0] - cadre(l[k - 1] as number)[1] >= 12);
  let pas = pasMinimum;
  while (pas < n && !espace(pas)) pas++;
  const dedans = regulier(n, pas).filter((i) => cadre(i)[0] >= bords[0] - 0.5 && cadre(i)[1] <= bords[1] + 0.5);
  for (const i of dedans.length > 0 ? dedans : regulier(n, pas).slice(0, 1)) sortie[i] = textes[i] ?? '';
  return sortie;
}

/** Largeur de l'axe de catégories à gauche : le plus long libellé, borné pour laisser 40 % de la largeur au tracé (plancher 56 px). */
export function largeurAxeGauche(libelles: readonly string[], largeur: number, gauche: number, droite: number): number {
  const budget = Math.max(56, Math.floor(largeur * 6 / 10 - gauche - droite - MARGE_ETIQUETTE));
  return Math.min(Math.max(0, ...libelles.map((l) => largeurTexte(l))), budget);
}
