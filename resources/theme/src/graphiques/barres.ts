import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle, hautLegende, axeValeurs, legendeSeries, lignesSeuils } from './socle';
import { etiquettesAbscisse, largeurAxeGauche } from './etiquettes';
import {
  aplatSerie, cascade, largeurTexte, couleurSerie, enteteInfobulle, estFini, etiquetteAxeCategorie, ligneInfobulle, resoudre, type Communes,
} from './outils';
import type { ModeBarres, OptionsCommunes, SerieGraph, SeuilGraph } from './types';

export type ParamsBarres = {
  seuils?: readonly SeuilGraph[] | undefined;
  orientation?: 'verticale' | 'horizontale' | undefined;
  legende?: 'auto' | 'aucune' | undefined;
  categories: readonly string[];
  series: readonly SerieGraph[];
  mode?: ModeBarres | undefined;
  /** Série tracée en ligne par-dessus les barres. */
  ligne?: SerieGraph | undefined;
  /** Épaisseur du trait de la ligne superposée, en pixels (2 par défaut). */
  epaisseurLigne?: number | undefined;
  /** Index de catégories mises en avant ; les autres sont atténuées. */
  selection?: readonly number[] | undefined;
};

type ParamAxe = { axisValueLabel?: string; seriesName?: string; value?: unknown; color?: string; dataIndex?: number };

const valeurAffichable = (v: number | undefined, mode: ModeBarres): number | null => {
  if (v === undefined || !estFini(v)) return null;
  return mode === 'simple' && v < 0 ? null : v;
};

/** Y a-t-il de quoi dessiner : des catégories, une série, au moins une valeur finie ? */
export function barresVides(p: Pick<ParamsBarres, 'categories' | 'series' | 'ligne'>): boolean {
  if (p.categories.length === 0 || p.series.length === 0) return true;
  const toutes = [...p.series, ...(p.ligne ? [p.ligne] : [])];
  return !toutes.some((s) => s.valeurs.slice(0, p.categories.length).some((v) => estFini(v)));
}

/** Barres groupées, empilées ou positif/négatif, avec ligne facultative. Axes en filets fins, infobulle par catégorie. */
export function optionBarres(params: ParamsBarres, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const horizontal = params.orientation === 'horizontale';
  const mode = params.mode ?? 'simple';
  const selection = params.selection ?? [];
  const n = params.categories.length;
  const avecLegende = params.legende !== 'aucune' && params.series.length + (params.ligne ? 1 : 0) >= 2;
  const noms = [...params.series, ...(params.ligne ? [params.ligne] : [])].map((s) => s.nom);
  const empile = mode === 'empile';
  const totaux = Array.from({ length: n }, (_, i) => params.series.reduce((somme, s) => somme + (valeurAffichable(s.valeurs[i], mode) ?? 0), 0));
  const bouts = totaux.map((total, i) => {
    const candidates = params.series.map((s, k) => ({ k, v: valeurAffichable(s.valeurs[i], mode) }));
    return (candidates.filter(({ v }) => v !== null && v !== 0 && (v >= 0) === (total >= 0)).at(-1)
      ?? candidates.filter(({ v }) => v !== null).at(-1))?.k;
  });
  const valeursAffichees = empile ? totaux : params.series.flatMap((s) => s.valeurs.slice(0, n).filter(estFini));
  const margeValeurs = Math.max(0, ...valeursAffichees.map((v) => largeurTexte(c.fmt(v)))) + 8;
  const axeX = etiquettesAbscisse(params.categories, { largeur: c.largeur, gauche: 4, droite: 10, valeurs: valeursAffichees.map((v) => c.fmtAxe(v)) });
  const dim = (i: number): number => (selection.length === 0 || selection.includes(i) ? 1 : 0.35);

  const barres = params.series.map((s, k) => {
    const couleur = couleurSerie(c.j, k, s.couleur);
    // L'or se pose en aplat bordé (`aplatSerie`), sauf dans une pile : la bordure d'or y effacerait le filet de surface entre segments.
    const aplat = empile ? { color: couleur } : aplatSerie(couleur, c.j);
    return {
      type: 'bar' as const,
      name: s.nom,
      ...(horizontal ? { label: {
        show: !empile, position: 'right' as const, color: c.j.doux, fontFamily: POLICES.sans, fontSize: 12,
        formatter: (p: { value?: unknown }) => estFini(p.value) ? c.fmt(p.value) : '—',
      } } : {}),
      stack: empile ? 'total' : undefined,
      barMaxWidth: 28,
      barGap: '8%',
      barCategoryGap: '28%',
      itemStyle: { ...aplat, borderRadius: empile ? 0 : horizontal ? [0, 3, 3, 0] : [3, 3, 0, 0], ...(empile ? { borderColor: c.j.surface, borderWidth: 1 } : {}) },
      emphasis: { focus: 'none' as const, itemStyle: { opacity: 0.8, shadowBlur: 0 } },
      animationDelay: cascade(c.animer),
      data: Array.from({ length: n }, (_, i) => {
        const v = valeurAffichable(s.valeurs[i], mode);
        if (v === null) return null;
        const radius = horizontal ? (v >= 0 ? [0, 3, 3, 0] : [3, 0, 0, 3]) : (v >= 0 ? [3, 3, 0, 0] : [0, 0, 3, 3]);
        // ECharts empile séparément les valeurs de chaque signe ; seule leur extrémité extérieure est arrondie.
        const sommet = !params.series.slice(k + 1).some((suivante) => {
          const autre = valeurAffichable(suivante.valeurs[i], mode);
          return autre !== null && autre !== 0 && (autre > 0) === (v > 0);
        });
        return { value: v, ...(horizontal && empile ? { label: { show: bouts[i] === k, position: v < 0 ? 'left' as const : 'right' as const, formatter: c.fmt(totaux[i] ?? 0) } } : horizontal && v < 0 ? { label: { position: 'left' as const } } : {}), itemStyle: { ...(mode === 'positifNegatif' && v < 0 ? { color: c.j.etatErreur, ...(empile ? {} : { borderWidth: 0 }) } : aplat), opacity: dim(i), borderRadius: empile && (!sommet || v === 0) ? 0 : radius } };
      }),
      ...(k === 0 && (horizontal || params.seuils?.length || mode === 'positifNegatif' || params.series.some((x) => x.valeurs.some((v) => estFini(v) && v < 0)))
        ? { markLine: lignesSeuils(c, params.seuils, horizontal, horizontal || mode === 'positifNegatif' || params.series.some((x) => x.valeurs.some((v) => estFini(v) && v < 0))) }
        : {}),
    };
  });

  const ligne = params.ligne;
  const epaisseurLigne = estFini(params.epaisseurLigne) && params.epaisseurLigne > 0 ? params.epaisseurLigne : 2;
  const courbe = ligne
    ? [{
        type: 'line' as const,
        name: ligne.nom,
        z: 5,
        smooth: 0.2,
        symbol: 'circle',
        symbolSize: 5,
        showSymbol: n <= 14,
        connectNulls: false,
        lineStyle: { color: ligne.couleur ?? c.j.texte, width: epaisseurLigne, shadowBlur: 0 },
        itemStyle: { color: ligne.couleur ?? c.j.texte, borderColor: c.j.surface, borderWidth: 2 },
        data: Array.from({ length: n }, (_, i) => {
          const v = ligne.valeurs[i];
          return v !== undefined && estFini(v) ? v : null;
        }),
      }]
    : [];

  const axeCategories = {
    type: 'category' as const,
    data: params.categories.map((cat) => c.txt(cat)),
    boundaryGap: true,
    axisLine: { show: true, lineStyle: { color: c.j.bord, width: 1 } },
    axisTick: { show: false },
    ...(horizontal ? { inverse: true } : {}),
    axisLabel: { ...etiquetteAxeCategorie(c), ...(horizontal ? { width: largeurAxeGauche(params.categories.map((cat) => c.txt(cat)), c.largeur, 4, margeValeurs), overflow: 'truncate' as const } : {}), interval: horizontal ? 0 : (i: number) => (axeX[i] ?? '') !== '', hideOverlap: horizontal, formatter: (_v: string, i: number) => c.txt(horizontal ? params.categories[i] ?? '' : axeX[i] ?? '') },
  };
  const axeNumerique = { ...axeValeurs(c), ...(horizontal ? { splitLine: { show: false }, splitNumber: c.largeur < 480 && !c.graduationsFixees ? 2 : c.graduations } : {}) };
  return {
    ...socle(c, {
      ...(avecLegende ? { legend: legendeSeries(c) } : {}),
      verre: ligne !== undefined,
      grid: { left: 4, right: horizontal ? margeValeurs : 10, top: avecLegende ? hautLegende(c, noms) : 16, bottom: 4, containLabel: true },
      tooltip: {
        trigger: 'axis',
        axisPointer: { type: 'shadow', shadowStyle: { color: c.j.bord } },
        formatter: (brut: unknown): string => {
          const lignes = (Array.isArray(brut) ? brut : [brut]) as ParamAxe[];
          if (lignes.length === 0) return '';
          const index = lignes[0]?.dataIndex ?? 0;
          const cat = c.txt(params.categories[index] ?? lignes[0]?.axisValueLabel ?? '');
          // Repartir des séries conserve les absences qu'ECharts omet de ses paramètres.
          const rows = params.series.map((s, k) => ({
            nom: s.nom,
            valeur: valeurAffichable(s.valeurs[index], mode),
            couleur: mode === 'positifNegatif' && (s.valeurs[index] ?? 0) < 0 ? c.j.etatErreur : couleurSerie(c.j, k, s.couleur),
          })).sort((a, b) => (b.valeur ?? -Infinity) - (a.valeur ?? -Infinity));
          let html = enteteInfobulle(cat, c) + rows.map((l) => ligneInfobulle(l.couleur, c.txt(l.nom), l.valeur === null ? '—' : c.fmt(l.valeur))).join('');
          if (empile && params.series.length > 1) {
            const total = rows.reduce((s, l) => s + (l.valeur ?? 0), 0);
            html += `<div style="border-top:1px solid ${c.j.bord};margin-top:4px;padding-top:4px">${ligneInfobulle(c.j.doux, 'Total', c.fmt(total))}</div>`;
          }
          if (ligne) {
            const valeur = ligne.valeurs[index];
            html += ligneInfobulle(ligne.couleur ?? c.j.texte, c.txt(ligne.nom), estFini(valeur) ? c.fmt(valeur as number) : '—');
          }
          return html;
        },
      },
    }),
    xAxis: horizontal ? axeNumerique : axeCategories,
    yAxis: horizontal ? axeCategories : axeNumerique,
    series: [...barres, ...courbe],
  } as EChartsOption;
}
