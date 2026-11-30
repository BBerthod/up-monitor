import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle, hautLegende, axeValeurs, legendeSeries, lignesSeuils } from './socle';
import { abregerEtiquette, etiquettesAbscisse } from './etiquettes';
import {
  avecAlpha, largeurTexte, couleurSerie, echapper, enteteInfobulle, estFini, etiquetteAxeCategorie, ligneInfobulle, resoudre, type Communes,
} from './outils';
import type { EvenementGraph, OptionsCommunes, SerieGraph, SeuilGraph } from './types';

export type ParamsLigne = {
  comparaison?: SerieGraph | undefined;
  seuils?: readonly SeuilGraph[] | undefined;
  /**
   * Événements datés (trait pointillé au début, bande jusqu'à la fin). Les catégories doivent être des dates ISO (`2026-03-05`, avec
   * ou sans heure) : sinon aucun événement n'est tracé. Un événement hors de la plage de l'axe n'est pas dessiné.
   */
  evenements?: readonly EvenementGraph[] | undefined;
  /** Libellé de l'entrée de légende qui désigne les événements ; absent, ils n'ont pas d'entrée de légende. */
  libelleEvenements?: string | undefined;
  legende?: 'auto' | 'aucune' | undefined;
  categories: readonly string[];
  series: readonly SerieGraph[];
  /** Aire dégradée pour une série unique (active par défaut). */
  aire?: boolean | undefined;
};

type ParamAxe = { value?: unknown; color?: string; seriesName?: string; dataIndex?: number };

export function ligneVide(p: Pick<ParamsLigne, 'categories' | 'series'>): boolean {
  if (p.categories.length === 0 || p.series.length === 0) return true;
  return !p.series.some((s) => s.valeurs.slice(0, p.categories.length).some((v) => estFini(v)));
}

/** Événement posé sur l'axe : indices de catégorie du début et de la fin, et trait visible seulement si le début est dans la plage. */
type EvenementPlace = { libelle: string; debut: number; fin: number | undefined; trait: boolean };

const JOUR_ISO = /^\d{4}-\d{2}-\d{2}/;
const instant = (v: string | number | Date): number => (v instanceof Date ? v.getTime() : typeof v === 'number' ? v : Date.parse(v));

/**
 * Place les événements sur les catégories, découpés à la plage affichée : un événement entièrement hors plage est écarté, un événement
 * qui déborde est coupé à la première ou à la dernière catégorie (et perd son trait de début s'il commence avant). Catégories non
 * datées, date illisible ou `fin` antérieure au `debut` : l'événement n'est pas tracé.
 */
function placerEvenements(categories: readonly string[], evenements: readonly EvenementGraph[]): EvenementPlace[] {
  if (evenements.length === 0 || categories.length === 0) return [];
  const t = categories.map((cat) => (JOUR_ISO.test(cat) ? Date.parse(cat) : Number.NaN));
  if (!t.every(Number.isFinite)) return [];
  const min = Math.min(...t);
  const max = Math.max(...t);
  const proche = (x: number): number => t.reduce((meilleur, v, i) => (Math.abs(v - x) < Math.abs((t[meilleur] as number) - x) ? i : meilleur), 0);
  return evenements.flatMap((e) => {
    const debut = instant(e.debut);
    const fin = e.fin === undefined ? undefined : instant(e.fin);
    if (!Number.isFinite(debut) || (fin !== undefined && !(fin >= debut))) return [];
    if (debut > max || (fin ?? debut) < min) return [];
    return [{ libelle: e.libelle, debut: proche(Math.max(debut, min)), fin: fin === undefined ? undefined : proche(Math.min(fin, max)), trait: debut >= min }];
  });
}

/** Série sans donnée, qui n'existe que pour porter l'entrée de légende des événements : rien à tracer, rien dans l'infobulle. */
function serieLegendeEvenements(nom: string, c: Communes) {
  return {
    type: 'line' as const, name: nom, data: [] as number[], silent: true, symbol: 'none',
    lineStyle: { color: c.j.doux, width: 1.5, type: [2, 3] as number[] }, itemStyle: { color: c.j.doux },
  };
}

/** Courbes (une par série), points au survol, aire dégradée pour une série unique. */
export function optionLigne(params: ParamsLigne, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const n = params.categories.length;
  const sources = [...params.series, ...(params.comparaison ? [params.comparaison] : [])];
  const margeNom = Math.max(12, ...sources.map((s) => largeurTexte(c.txt(s.nom)) + 12));
  const directesPossibles = sources.length >= 2 && sources.length <= 4;
  const etroit = margeNom > c.largeur * 0.3;
  const avecLegende = params.legende !== 'aucune' && (sources.length > 4 || (directesPossibles && etroit));
  const etiquettesDirectes = params.legende !== 'aucune' && directesPossibles && !etroit;
  const margeDroite = etiquettesDirectes ? margeNom : 14;
  const noms = sources.map((s) => s.nom);
  const places = sources.length > 0 ? placerEvenements(params.categories, params.evenements ?? []) : [];
  const libelleEv = places.length > 0 && params.libelleEvenements ? params.libelleEvenements : undefined;
  const nomsLegende = libelleEv === undefined ? noms : avecLegende ? [...noms, libelleEv] : [libelleEv];
  const margeGauche = n > 0 && ligneVide(params) ? Math.max(24, Math.ceil(c.txt(abregerEtiquette(params.categories[0] ?? '')).length * 3.5) + 4) : 4;
  const valeurs = sources.flatMap((s) => s.valeurs.slice(0, n).filter(estFini).map((v) => c.fmtAxe(v)));
  const axeX = etiquettesAbscisse(params.categories, { largeur: c.largeur, gauche: margeGauche, droite: margeDroite, bordDroit: 14, valeurs, ligne: true });
  const series = sources.map((s, k) => {
    const comparaison = params.comparaison !== undefined && k === sources.length - 1;
    const couleur = comparaison ? c.j.doux : couleurSerie(c.j, k, s.couleur);
    const avecAire = !comparaison && sources.length === 1 && params.aire !== false;
    const pointUnique = s.valeurs.slice(0, n).filter(estFini).length === 1;
    return {
      type: 'line' as const,
      name: s.nom,
      ...(etiquettesDirectes ? { endLabel: { show: true, formatter: c.txt(s.nom), color: couleur, fontFamily: POLICES.sans, fontSize: 12 }, labelLayout: { moveOverlap: 'shiftY' as const } } : {}),
      smooth: n > 60 ? false : 0.2,
      sampling: 'lttb' as const,
      symbol: 'circle',
      symbolSize: pointUnique ? 8 : 5,
      showSymbol: pointUnique || (sources.length === 1 && n <= 12),
      connectNulls: false,
      lineStyle: { color: couleur, width: n > 60 ? 1.5 : 2, shadowBlur: 0, ...(comparaison ? { type: 'dashed' as const } : {}), cap: 'round' as const, join: 'round' as const },
      itemStyle: { color: couleur, borderColor: c.j.surface, borderWidth: 2 },
      emphasis: { focus: 'none' as const, scale: 1.3 },
      ...(avecAire
        ? { areaStyle: { color: { type: 'linear' as const, x: 0, y: 0, x2: 0, y2: 1, colorStops: [{ offset: 0, color: avecAlpha(couleur, 0.12) }, { offset: 1, color: avecAlpha(couleur, 0) }] } } }
        : {}),
      data: Array.from({ length: n }, (_, i) => {
        const v = s.valeurs[i];
        return v !== undefined && estFini(v) ? v : null;
      }),
    };
  });
  const negatif = sources.some((s) => s.valeurs.some((v) => estFini(v) && v < 0));
  // Seuils, zéro et événements partagent la première série : le markLine des seuils garde sa forme, les traits d'événements s'y ajoutent.
  const seuilsTraces = negatif || params.seuils?.length ? lignesSeuils(c, params.seuils, false, negatif) : undefined;
  const traits = places.filter((e) => e.trait).map((e) => ({ xAxis: e.debut, lineStyle: { color: c.j.doux, width: 1.5, type: [2, 3] as number[] } }));
  const bandes = places.filter((e) => e.fin !== undefined).map((e) => [{ xAxis: e.debut, itemStyle: { color: c.j.doux, opacity: 0.08 } }, { xAxis: e.fin }]);
  const marquesPremiereSerie = {
    ...(seuilsTraces !== undefined || traits.length > 0
      ? { markLine: { ...(seuilsTraces ?? { silent: true, symbol: 'none', label: { show: false } }), data: [...(seuilsTraces?.data ?? []), ...traits] } }
      : {}),
    ...(bandes.length > 0 ? { markArea: { silent: true, animation: false, label: { show: false }, data: bandes } } : {}),
  };
  return {
    ...socle(c, {
      // L'entrée des événements se déclare dans `data` pour recevoir son propre pictogramme ; la légende des séries, si elle est là, la précède.
      ...(avecLegende || libelleEv !== undefined
        ? { legend: libelleEv === undefined ? legendeSeries(c) : { ...legendeSeries(c), data: [...(avecLegende ? noms : []), { name: libelleEv, icon: 'roundRect' }] } }
        : {}),
      verre: true,
      grid: { left: margeGauche, right: margeDroite, top: avecLegende || libelleEv !== undefined ? hautLegende(c, nomsLegende) : 16, bottom: 4, containLabel: true },
      tooltip: {
        trigger: 'axis',
        axisPointer: { type: 'line', lineStyle: { color: c.j.doux, width: 1, type: 'dashed' } },
        formatter: (brut: unknown): string => {
          const lignes = (Array.isArray(brut) ? brut : [brut]) as ParamAxe[];
          if (lignes.length === 0) return '';
          const index = lignes[0]?.dataIndex ?? 0;
          const cat = c.txt(params.categories[index] ?? '');
          const rows = sources.map((s, k) => ({
            nom: s.nom, valeur: estFini(s.valeurs[index]) ? s.valeurs[index] as number : null,
            couleur: params.comparaison !== undefined && k === sources.length - 1 ? c.j.doux : couleurSerie(c.j, k, s.couleur),
          })).sort((a, b) => (b.valeur ?? -Infinity) - (a.valeur ?? -Infinity));
          const evenements = places.filter((e) => index >= e.debut && index <= (e.fin ?? e.debut))
            .map((e) => `<div style="margin-top:6px;color:${echapper(c.j.texte)};white-space:normal">${echapper(c.txt(e.libelle))}</div>`).join('');
          return enteteInfobulle(cat, c) + rows.map((l) => ligneInfobulle(l.couleur, c.txt(l.nom), l.valeur === null ? '—' : c.fmt(l.valeur))).join('') + evenements;
        },
      },
    }),
    xAxis: {
      type: 'category',
      data: params.categories.map((cat) => c.txt(cat)),
      boundaryGap: false,
      axisLine: { show: true, lineStyle: { color: c.j.bord, width: 1 } },
      axisTick: { show: false },
      axisLabel: { ...etiquetteAxeCategorie(c), interval: (i: number) => (axeX[i] ?? '') !== '', hideOverlap: false, showMinLabel: true, alignMinLabel: 'left', alignMaxLabel: 'right', formatter: (_v: string, i: number) => c.txt(axeX[i] ?? '') },
    },
    yAxis: axeValeurs(c),
    series: [
      ...(seuilsTraces !== undefined || places.length > 0
        ? series.map((s, k) => (k === 0 ? { ...s, ...marquesPremiereSerie } : s))
        : series),
      ...(libelleEv === undefined ? [] : [serieLegendeEvenements(libelleEv, c)]),
    ],
  } as EChartsOption;
}
