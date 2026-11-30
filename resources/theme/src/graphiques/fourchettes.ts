import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle, axeValeurs, lignesSeuils } from './socle';
import { ajusterLibelle, largeurAxeGauche } from './etiquettes';
import { aplatSerie, couleurSerie, largeurTexte, estFini, etiquetteAxe, ligneInfobulle, resoudre, type Communes } from './outils';
import type { Fourchette, OptionsCommunes } from './types';

export type ParamsFourchettes = { lignes: readonly Fourchette[] };

export const fourchettesRetenues = (lignes: readonly Fourchette[]): Fourchette[] =>
  lignes.filter((l) => estFini(l.max) && l.max > 0 && estFini(l.min) && l.min >= 0);

/** Hauteur d'une rangée, en pixels. */
export const HAUTEUR_FOURCHETTE = 38;

/** Estime à 11 px la place du texte de bout, y compris masqué, sur les seules lignes retenues. */
function margeEtiquettes(lignes: readonly Fourchette[], fmt: Communes['fmt']): number {
  const longueurMax = lignes.reduce((max, l) => Math.max(max, `${fmt(l.min)} – ${fmt(l.max)}`.length), 0);
  return Math.min(150, Math.max(48, Math.ceil(longueurMax * 6.2) + 12));
}

/** Fourchettes min-max en barres horizontales : une base invisible jusqu'au minimum, puis la barre arrondie jusqu'au maximum. */
export function optionFourchettes(params: ParamsFourchettes, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const ls = fourchettesRetenues(params.lignes);
  const maxGlobal = Math.max(...ls.map((l) => l.max));
  const plancher = maxGlobal * 0.012;
  const couleur = (l: Fourchette): string => couleurSerie(c.j, 0, l.couleur);
  const droite = margeEtiquettes(ls, c.fmt);
  const largeurAxe = largeurAxeGauche(ls.map((l) => c.txt(l.libelle)), c.largeur, 4, droite);
  return {
    ...socle(c, {
      grid: { left: 4, right: droite, top: 4, bottom: 4, containLabel: true },
      tooltip: {
        trigger: 'item',
        formatter: (brut: unknown): string => {
          const p = brut as { dataIndex?: number };
          const l = ls[p.dataIndex ?? 0];
          if (!l) return '';
          return ligneInfobulle(couleur(l), c.txt(l.libelle), `${c.fmt(l.min)} à ${c.fmt(l.max)}`);
        },
      },
    }),
    xAxis: {
      ...axeValeurs(c),
      splitNumber: c.largeur < 480 && !c.graduationsFixees ? 2 : c.graduations,
      min: 0,
      axisLine: { show: false },
      axisTick: { show: false },
      splitLine: { show: false },
      axisLabel: { ...etiquetteAxe(c), formatter: (v: number) => c.fmtAxe(v), hideOverlap: true },
    },
    yAxis: {
      type: 'category',
      inverse: true,
      data: ls.map((l) => c.txt(l.libelle)),
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: { color: c.j.texte, fontFamily: POLICES.sans, fontSize: 12, width: largeurAxe, hideOverlap: true, overflow: 'truncate', interval: 0, formatter: (v: string) => ajusterLibelle(v, largeurAxe, (t) => largeurTexte(t)) },
    },
    series: [
      { type: 'bar', stack: 'fourchette', silent: true, itemStyle: { color: 'transparent' }, tooltip: { show: false }, data: ls.map((l) => l.min) },
      {
        type: 'bar',
        stack: 'fourchette',
        markLine: lignesSeuils(c, [], true, true),
        barWidth: 12,
        itemStyle: { borderRadius: 4 },
        label: {
          show: true,
          position: 'right',
          distance: 8,
          color: c.j.doux,
          fontFamily: POLICES.sans,
          fontSize: 12,
          formatter: (brut: unknown) => {
            const l = ls[(brut as { dataIndex?: number }).dataIndex ?? 0];
            return l ? `${c.fmt(l.min)} – ${c.fmt(l.max)}` : '';
          },
        },
        data: ls.map((l) => ({ value: Math.max(l.max - l.min, plancher), itemStyle: aplatSerie(couleur(l), c.j) })),
      },
    ],
  } as EChartsOption;
}
