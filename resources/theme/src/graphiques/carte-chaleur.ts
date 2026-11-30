import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle } from './socle';
import { abregerEtiquette } from './etiquettes';
import { enteteInfobulle, estFini, etiquetteAxeCategorie, ligneInfobulle, melangerOr, paletteDivergente, paletteSequentielle, resoudre, type Communes } from './outils';
import type { OptionsCommunes } from './types';

export type ParamsCarteChaleur = {
  /** Une rangée par ligne (catégories, enseignes...). */
  lignes: readonly string[];
  /** Une colonne par période (mois, semaines...), en général dans l'ordre du temps. */
  colonnes: readonly string[];
  /** valeurs[ligne][colonne] ; une valeur absente ou non finie laisse la case vide. */
  valeurs: readonly (readonly number[])[];
  /** Valeur formatée des bornes de l'échelle et de l'infobulle ; par défaut `formater` des options communes. */
  formaterValeur?: ((valeur: number) => string) | undefined;
};

/** Hauteur d'une rangée, en pixels : le composant en déduit la hauteur du graphique. */
export const HAUTEUR_RANGEE = 26;
export const MARGE_HAUT_CARTE = 28;
/** Place réservée sous la grille à l'échelle de couleur, en pixels. */
export const MARGE_BAS_CARTE = 36;

export function carteVide(p: ParamsCarteChaleur): boolean {
  return p.lignes.length === 0 || p.colonnes.length === 0 || !p.valeurs.some((r) => r.some((v) => estFini(v)));
}

/**
 * Carte de chaleur lignes × périodes, échelle opaque en 5 pas qui garde le signe lisible :
 * - valeurs de deux signes : divergente et symétrique autour de zéro, de `danger` à la teinte de la première série, zéro sur la surface ;
 * - toutes négatives ou nulles : séquentielle de la surface vers `danger`, la plus négative étant la plus saturée ;
 * - sinon : séquentielle de la surface vers l'aplat d'or (`accentPlein`), égal à la teinte de la première série en sombre.
 * Les pas d'or sont mélangés en OKLCH (`melangerOr`) ; ceux de `danger` restent mélangés en sRGB.
 */
export function optionCarteChaleur(params: ParamsCarteChaleur, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const fmt = params.formaterValeur ?? c.fmt;
  const finies = params.valeurs.flatMap((r) => r.filter(estFini));
  const min = finies.length > 0 ? Math.min(...finies) : 0;
  const max = finies.length > 0 ? Math.max(...finies) : 0;
  const teinte = c.j.graph[0] as string;
  const divergente = min < 0 && max > 0;
  const negative = !divergente && min < 0;
  // La rampe d'or passe par `melangerOr` (OKLCH) : le mélange sRGB depuis la surface tirait les pas faibles vers l'olive.
  // La séquentielle finit sur l'aplat d'or, comme les barres de la série 1 : en clair, l'or des traits la finissait en caramel.
  // La divergente garde l'or des traits, plus proche en poids de `danger` à l'autre bout.
  const palette = divergente
    ? [...paletteDivergente(c.j.surface, c.j.danger, teinte).slice(0, 3), melangerOr(c.j.surface, teinte, 0.5), melangerOr(c.j.surface, teinte, 1)]
    : negative ? paletteSequentielle(c.j.surface, c.j.danger).reverse() : [0.2, 0.4, 0.6, 0.8, 1].map((t) => melangerOr(c.j.surface, c.j.accentPlein, t));
  const bas = divergente ? -Math.max(-min, max) : min;
  const haut = divergente ? Math.max(-min, max) : max > min ? max : min + 1;
  // Pas retenu pour une valeur : repli de la pastille d'infobulle quand ECharts ne donne pas la couleur de la case.
  const pas = (v: number): string => palette[Math.max(0, Math.min(4, Math.floor(((v - bas) / (haut - bas)) * 5)))] as string;
  const data: { value: [number, number, number] }[] = [];
  params.valeurs.forEach((rangee, i) => {
    rangee.forEach((v, j) => {
      if (!estFini(v) || j >= params.colonnes.length) return;
      data.push({ value: [j, i, v] });
    });
  });
  return {
    ...socle(c, {
      grid: { left: 4, right: 4, top: MARGE_HAUT_CARTE, bottom: MARGE_BAS_CARTE, containLabel: true },
      tooltip: {
        trigger: 'item',
        formatter: (brut: unknown): string => {
          const p = brut as { value?: [number, number, number]; color?: string };
          const [j, i, v] = p.value ?? [0, 0, 0];
          return enteteInfobulle(c.txt(params.lignes[i] ?? ''), c) + ligneInfobulle(p.color ?? pas(v), c.txt(params.colonnes[j] ?? ''), fmt(v));
        },
      },
    }),
    visualMap: {
      type: 'continuous',
      min: bas,
      max: haut,
      orient: 'horizontal',
      left: 'center',
      bottom: 4,
      itemWidth: 10,
      itemHeight: Math.max(60, Math.min(160, c.largeur - 120)),
      calculable: false,
      realtime: false,
      text: [fmt(divergente ? haut : max), fmt(divergente ? bas : min)],
      textGap: 8,
      textStyle: { color: c.j.doux, fontFamily: POLICES.mono, fontSize: 12 },
      inRange: { color: palette },
    },
    xAxis: {
      type: 'category',
      position: 'top',
      data: params.colonnes.map((col) => abregerEtiquette(c.txt(col), 10)),
      splitArea: { show: false },
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: { ...etiquetteAxeCategorie(c), interval: 0, hideOverlap: true },
    },
    yAxis: {
      type: 'category',
      inverse: true,
      data: params.lignes.map((l) => c.txt(l)),
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: { ...etiquetteAxeCategorie(c), interval: 0, hideOverlap: true, width: 160, overflow: 'truncate' },
    },
    series: [
      {
        type: 'heatmap',
        data,
        label: { show: false },
        itemStyle: { borderRadius: 3, borderColor: 'transparent', borderWidth: 2 },
        emphasis: { itemStyle: { borderColor: c.j.texte, borderWidth: 1.5 } },
        animationDelay: (i: number) => (c.animer ? Math.min(240, i * 6) : 0),
      },
    ],
  } as EChartsOption;
}
