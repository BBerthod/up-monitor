import { contraste, depuisOklch, JETONS_CLAIR, POLICES, VERT_MARQUE, versOklch, type JetonsTheme } from '../charte/index';
import type { OptionsCommunes } from './types';

export type Communes = {
  largeur: number;
  fmt: (v: number) => string;
  fmtAxe: (v: number) => string;
  txt: (s: string) => string;
  discret: boolean;
  animer: boolean;
  /** Graduations de l'axe des valeurs. */
  graduations: number;
  /** Vrai si l'appelant a fixé `graduations` : une fabrique n'applique alors aucun plafond de sa géométrie. */
  graduationsFixees: boolean;
  j: JetonsTheme;
  description?: string;
};

export function resoudre(c: OptionsCommunes): Communes {
  const compact = new Intl.NumberFormat('fr-CH', { notation: 'compact', maximumFractionDigits: 2 });
  return {
    largeur: c.largeur !== undefined && Number.isFinite(c.largeur) && c.largeur > 0 ? c.largeur : 320,
    fmt: c.formater,
    fmtAxe: c.formaterAxe ?? (c.discret ? c.formater : (v) => compact.format(v)),
    txt: c.texte ?? ((s) => s),
    discret: c.discret ?? false,
    animer: c.animer ?? !prefereMoinsDeMouvement(),
    graduations: c.graduations !== undefined && Number.isFinite(c.graduations) && c.graduations >= 1 ? Math.round(c.graduations) : 4,
    graduationsFixees: c.graduations !== undefined && Number.isFinite(c.graduations) && c.graduations >= 1,
    ...(c.description !== undefined ? { description: c.description } : {}),
    j: c.jetons ?? JETONS_CLAIR,
  };
}

/** Échappe le texte inséré dans une infobulle HTML (les libellés viennent des données). */
export function echapper(texte: string): string {
  return texte.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string);
}

/** Variables CSS de la charte qu'une couleur `var(--x, repli)` peut désigner, résolues depuis les jetons du mode actif. */
const VARIABLES: Record<string, (j: JetonsTheme) => string> = {
  '--vert': () => VERT_MARQUE,
  '--fond': (j) => j.fond,
  '--surface': (j) => j.surface,
  '--texte': (j) => j.texte,
  '--doux': (j) => j.doux,
  '--accent': (j) => j.accent,
  '--accent-trait': (j) => j.accentTrait,
  '--danger': (j) => j.danger,
  '--succes': (j) => j.succes,
  '--alerte': (j) => j.alerte,
  ...Object.fromEntries(Array.from({ length: 8 }, (_, i) => [`--graph-${String(i + 1)}`, (j: JetonsTheme) => j.graph[i] as string])),
};

/**
 * ECharts ne lit pas les variables CSS : `var(--danger, #a31d12)` devient la couleur du jeton, ou le repli, ou rien.
 * Une couleur déjà littérale passe telle quelle.
 */
export function resoudreCouleur(couleur: string | undefined, j: JetonsTheme): string | undefined {
  if (couleur === undefined) return undefined;
  const m = /^var\(\s*(--[a-z0-9-]+)\s*(?:,\s*([^)]+?)\s*)?\)$/i.exec(couleur.trim());
  if (m === null) return couleur;
  const jeton = VARIABLES[m[1] as string];
  return jeton ? jeton(j) : m[2];
}

export const estFini = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v);

/** `#rrggbb` + opacité en `rgba(...)` (dégradés ECharts). Une couleur non hexadécimale est rendue telle quelle. */
export function avecAlpha(couleur: string, alpha: number): string {
  if (!/^#[0-9a-f]{6}$/i.test(couleur)) return couleur;
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(couleur.slice(i, i + 2), 16));
  return `rgba(${String(r)}, ${String(g)}, ${String(b)}, ${String(alpha)})`;
}

/** Mélange linéaire en sRGB de deux couleurs `#rrggbb` : `t` = 0 rend `a`, 1 rend `b`. Une couleur non hexadécimale rend `b`. */
export function melanger(a: string, b: string, t: number): string {
  if (!/^#[0-9a-f]{6}$/i.test(a) || !/^#[0-9a-f]{6}$/i.test(b)) return b;
  const canal = (couleur: string, i: number): number => parseInt(couleur.slice(i, i + 2), 16);
  return '#' + [1, 3, 5].map((i) => Math.round(canal(a, i) + (canal(b, i) - canal(a, i)) * t).toString(16).padStart(2, '0')).join('');
}

/** Réchauffement des pas faibles d'une rampe d'or, en degrés OKLCH : un or sombre gardé à sa teinte tire vers l'olive. */
const RECHAUFFE_OR = 12;

/**
 * Mélange perceptuel de la surface vers l'or : clarté et chroma interpolées en OKLCH depuis la surface, teinte de l'or réchauffée
 * de `RECHAUFFE_OR` degrés au départ, rendue à l'arrivée. Le mélange sRGB de `melanger` passait par l'olive : la surface, un peu
 * verte, faisait glisser la teinte de 89 à 98. `t` = 0 rend la surface, 1 rend l'or. Une couleur non hexadécimale rend l'or.
 */
export function melangerOr(surface: string, or: string, t: number): string {
  if (!/^#[0-9a-f]{6}$/i.test(surface) || !/^#[0-9a-f]{6}$/i.test(or) || t >= 1) return or.toLowerCase();
  if (t <= 0) return surface.toLowerCase();
  const [ls] = versOklch(surface);
  const [lo, co, ho] = versOklch(or);
  return depuisOklch(ls + (lo - ls) * t, co * t, ho - RECHAUFFE_OR * (1 - t));
}

/**
 * Aplat d'une série de barres, de fourchettes ou de parts : la première couleur de la palette (`graph[0]`, l'or des traits) se pose
 * en aplat d'or (`accentPlein`) bordé de l'or des traits, qui porte le 3:1, comme le bouton primaire ; en sombre les deux sont égaux.
 * Toute autre couleur reste telle quelle. Les courbes et les traits fins gardent `graph[0]`.
 */
export function aplatSerie(couleur: string, j: JetonsTheme): { color: string; borderColor?: string; borderWidth?: number } {
  return couleur.toLowerCase() === (j.graph[0] as string).toLowerCase() ? { color: j.accentPlein, borderColor: j.accentTrait, borderWidth: 1 } : { color: couleur };
}

/** Palette séquentielle opaque : `pas` couleurs mélangées de la surface vers la teinte, la dernière étant la teinte pleine. */
export function paletteSequentielle(surface: string, teinte: string, pas = 5): string[] {
  return Array.from({ length: pas }, (_, i) => melanger(surface, teinte, (i + 1) / pas));
}

/** Palette divergente opaque de 5 pas : `negatif` plein, son demi-mélange, la surface au centre (zéro), le demi-mélange de `positif`, `positif` plein. */
export function paletteDivergente(surface: string, negatif: string, positif: string): string[] {
  return [melanger(surface, negatif, 1), melanger(surface, negatif, 0.5), melanger(surface, surface, 0), melanger(surface, positif, 0.5), melanger(surface, positif, 1)];
}

/** Texte lisible sur une pastille de couleur : le plus contrasté du noir et du blanc. */
export function texteSur(fond: string): string {
  if (!/^#[0-9a-f]{6}$/i.test(fond)) return '#0f0f0f';
  return contraste(fond, '#0f0f0f') >= contraste(fond, '#ffffff') ? '#0f0f0f' : '#ffffff';
}

export function couleurSerie(j: JetonsTheme, index: number, couleur?: string): string {
  return couleur ?? (j.graph[((index % j.graph.length) + j.graph.length) % j.graph.length] as string);
}

/** Animations d'entrée douces ; coupées d'un bloc quand `animer` est faux. */
export function animation(animer: boolean): { animation: boolean; animationDuration: number; animationDurationUpdate: number; animationEasing: 'cubicOut'; animationEasingUpdate: 'cubicOut' } {
  return {
    animation: animer,
    animationDuration: animer ? 600 : 0,
    animationDurationUpdate: animer ? 300 : 0,
    animationEasing: 'cubicOut',
    animationEasingUpdate: 'cubicOut',
  };
}

/** Délai d'apparition en cascade, plafonné pour que l'ensemble reste sous 600 ms. */
export function cascade(animer: boolean, pas = 24, max = 240): ((i: number) => number) | number {
  return animer ? (i: number) => Math.min(max, i * pas) : 0;
}

/** Style de l'infobulle : lisible au toucher à 412 px, contenue dans le graphique. */
export function infobulle(c: Communes, verre = false): Record<string, unknown> {
  return {
    confine: true,
    appendToBody: false,
    triggerOn: 'mousemove|click',
    transitionDuration: 0.15,
    backgroundColor: verre ? c.j.verreFlottant : c.j.fond,
    borderColor: c.j.bord,
    borderWidth: 1,
    padding: [8, 10],
    extraCssText: `border-radius:8px;${verre ? `backdrop-filter:blur(${c.j.flouFlottant});-webkit-backdrop-filter:blur(${c.j.flouFlottant});` : ''}box-shadow:${c.j.ombreFlottante};max-width:min(260px,80vw);white-space:normal;`,
    textStyle: { color: c.j.texte, fontFamily: POLICES.sans, fontSize: 13, fontWeight: 400 },
  };
}

/** Une ligne d'infobulle : pastille, nom, valeur. Tout est échappé ; la valeur arrive déjà formatée. */
export function ligneInfobulle(couleur: string, nom: string, valeur: string): string {
  return (
    `<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;line-height:1.5">` +
    `<span style="display:flex;align-items:center;gap:6px;min-width:0"><i style="flex:none;width:8px;height:8px;border-radius:2px;background:${echapper(couleur)}"></i>` +
    `<span>${echapper(nom)}</span></span>` +
    `<b style="font-weight:500;font-variant-numeric:tabular-nums;white-space:nowrap">${echapper(valeur)}</b></div>`
  );
}

export function enteteInfobulle(texte: string, c: Communes): string {
  return `<div style="font-family:${POLICES.mono};font-size:12px;letter-spacing:0.04em;color:${c.j.doux};margin-bottom:4px">${echapper(texte)}</div>`;
}

/** Style commun des étiquettes d'axe : IBM Plex Mono, discret. */
export function etiquetteAxe(c: Communes): { color: string; fontFamily: string; fontSize: number } {
  return { color: c.j.doux, fontFamily: POLICES.mono, fontSize: 12 };
}

/** Étiquettes d'un axe de catégories : même style que `etiquetteAxe`, en sans (le mono reste aux axes de valeurs et de temps). */
export function etiquetteAxeCategorie(c: Communes): { color: string; fontFamily: string; fontSize: number } {
  return { ...etiquetteAxe(c), fontFamily: POLICES.sans };
}

/** Préférence système ; sans API de média, les animations restent actives. */
export function prefereMoinsDeMouvement(): boolean {
  return typeof globalThis.matchMedia === 'function' && globalThis.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** Estimation sans DOM à 6,5 px par caractère pour un texte de 12 px. */
export function largeurTexte(texte: string, taille = 12): number {
  return Math.ceil(texte.length * 6.5 * taille / 12);
}

/** Remplissage glouton, avec pastille de 8 px, écart texte de 5 px et espace de 10 px. */
export function rangeesLegende(noms: readonly string[], largeur: number): number {
  let rangees = 1;
  let occupe = 0;
  for (const nom of noms) {
    const entree = largeurTexte(nom) + 23;
    if (occupe > 0 && occupe + entree > largeur) { rangees++; occupe = 0; }
    occupe += entree;
  }
  return rangees;
}
