import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle } from './socle';
import { couleurSerie, estFini, etiquetteAxe, etiquetteAxeCategorie, ligneInfobulle, resoudre, type Communes } from './outils';
import { largeurMono } from './etiquettes';
import type { OptionsCommunes, PointNuage } from './types';

export type ParamsNuage = {
  points: readonly PointNuage[];
  nomAbscisse?: string | undefined;
  nomOrdonnee?: string | undefined;
};

/** Points affichables : abscisse finie, ordonnée strictement positive (axe logarithmique), taille strictement positive. */
export const pointsRetenus = (points: readonly PointNuage[]): PointNuage[] =>
  points.filter((p) => estFini(p.x) && estFini(p.y) && p.y > 0 && estFini(p.taille) && p.taille > 0);

/** Nuage de bulles : x linéaire, y logarithmique, surface de la bulle proportionnelle à `taille`. */
export function optionNuage(params: ParamsNuage, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const pts = pointsRetenus(params.points).slice().sort((a, b) => b.taille - a.taille);
  const tMax = Math.max(1, ...pts.map((p) => p.taille));
  // Arrondir vers l'extérieur sur l'échelle 1, 2, 2,5, 5 × 10ⁿ, y compris sous l'unité.
  const borneRonde = (v: number, haut: boolean): number => {
    if (!Number.isFinite(v) || v <= 0) return haut ? 1 : 0.1;
    const puissance = 10 ** Math.floor(Math.log10(v));
    const candidats = [1, 2, 2.5, 5, 10].map((x) => x * puissance);
    return haut ? candidats.find((x) => x >= v) ?? puissance * 10 : candidats.reverse().find((x) => x <= v) ?? puissance;
  };
  const ys = pts.map((p) => p.y);
  const yMin = borneRonde(Math.min(...ys) * 0.8, false);
  // Le double laisse au-dessus de la bulle la plus haute la place de son étiquette, sans toucher le repère du haut.
  const yMax = borneRonde(Math.max(...ys) * 2, true);
  const borneX = (max: number): number => borneRonde(max * 1.15, true);
  // Le dernier repère de l'axe horizontal est centré sur le bord du tracé : sa moitié déborde.
  const droite = Math.max(16, Math.ceil(largeurMono(c.fmtAxe(borneX(Math.max(0, ...pts.map((p) => p.x)))), 12) / 2) + 2);
  const rayon = (t: number): number => 6 + Math.sqrt(t / tMax) * 28;
  const data = pts.map((p, i) => {
    const couleur = couleurSerie(c.j, 0, p.couleur);
    return {
      name: p.libelle,
      value: [p.x, p.y, p.taille],
      symbolSize: rayon(p.taille) * 2 * 0.7,
      itemStyle: { color: couleur, opacity: 0.62, borderColor: couleur, borderWidth: 1.5 },
      label: { show: i < (c.largeur < 480 ? 4 : 8) },
    };
  });
  return {
    ...socle(c, {
      grid: { left: 4, right: droite, top: 20, bottom: 28, containLabel: true },
      tooltip: {
        trigger: 'item',
        formatter: (brut: unknown): string => {
          const p = brut as { name?: string; value?: [number, number, number]; color?: string };
          const [x, y, t] = p.value ?? [0, 0, 0];
          return (
            ligneInfobulle(p.color ?? c.j.doux, c.txt(p.name ?? ''), c.fmt(t)) +
            `<div style="color:${c.j.doux};font-size:12px">${c.discret ? 'panier ' + c.fmt(y) : `panier ${c.fmt(y)}, ${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(x)} ${params.nomAbscisse ?? ''}`}</div>`
          );
        },
      },
    }),
    xAxis: {
      type: 'value',
      splitNumber: c.graduations,
      name: c.txt(params.nomAbscisse ?? 'actions par période'),
      nameLocation: 'middle',
      nameGap: 26,
      nameTextStyle: { ...etiquetteAxeCategorie(c) },
      min: 0,
      max: (v: { max: number }) => borneX(v.max),
      axisLine: { show: true, lineStyle: { color: c.j.bord } },
      axisTick: { show: false },
      splitLine: { show: false },
      axisLabel: { ...etiquetteAxe(c), formatter: (v: number) => c.fmtAxe(v) },
    },
    yAxis: {
      type: 'log',
      min: yMin,
      max: yMax,
      axisLine: { show: false },
      axisTick: { show: false },
      splitLine: { show: true, lineStyle: { color: c.j.bord } },
      axisLabel: { ...etiquetteAxe(c), formatter: (v: number) => c.fmtAxe(v) },
    },
    series: [
      {
        type: 'scatter',
        data,
        emphasis: { focus: 'self', scale: 1.1 },
        label: {
          position: 'top',
          formatter: (brut: unknown) => c.txt((brut as { name?: string }).name ?? ''),
          color: c.j.texte,
          fontFamily: POLICES.sans,
          fontSize: 12,
        },
        labelLayout: { hideOverlap: true },
        animationDelay: (i: number) => (c.animer ? Math.min(240, i * 30) : 0),
      },
    ],
  } as EChartsOption;
}
