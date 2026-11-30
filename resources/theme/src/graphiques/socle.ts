import type { EChartsOption } from 'echarts';
import { POLICES } from '../charte/index';
import { animation, etiquetteAxe, infobulle, rangeesLegende, type Communes } from './outils';
import type { SeuilGraph } from './types';

type ParamsSocle = {
  grid?: EChartsOption['grid'];
  tooltip?: Record<string, unknown>;
  legend?: EChartsOption['legend'];
  verre?: boolean;
  sansInfobulle?: boolean;
};

/** Assemblage commun ; chaque fabrique conserve sa géométrie et son interaction. */
export function socle(c: Communes, params: ParamsSocle = {}): EChartsOption {
  return {
    ...animation(c.animer),
    ...(params.grid ? { grid: params.grid } : {}),
    ...(!params.sansInfobulle ? { tooltip: { ...infobulle(c, params.verre), ...params.tooltip } } : {}),
    ...(params.legend ? { legend: params.legend } : {}),
    ...(c.description !== undefined ? { aria: { enabled: true, label: { description: c.txt(c.description) } } } : {}),
  } as EChartsOption;
}

/** Axe numérique compact, sans trait latéral. */
export function axeValeurs(c: Communes) {
  return {
    type: 'value' as const,
    splitNumber: c.graduations,
    axisLine: { show: false },
    axisTick: { show: false },
    splitLine: { show: true, lineStyle: { color: c.j.bord, width: 1 } },
    axisLabel: { ...etiquetteAxe(c), formatter: (v: number) => c.fmtAxe(v) },
  };
}

/** Légende native : le clic masque ou réaffiche la série. */
export function legendeSeries(c: Communes, placement = true) {
  return {
    ...(placement ? { left: 4, right: 4, top: 0, padding: 0, itemGap: 10 } : {}),
    type: 'plain' as const,
    formatter: (nom: string) => c.txt(nom),
    icon: 'circle', itemWidth: 8, itemHeight: 8,
    itemStyle: { color: 'inherit', borderWidth: 0, opacity: 1 },
    textStyle: { fontFamily: POLICES.sans, fontSize: 12, color: c.j.doux },
  };
}

/** Seuils annotés ; le zéro conserve son trait plein historique. */
export function lignesSeuils(c: Communes, seuils: readonly SeuilGraph[] = [], horizontal = false, zero = false) {
  const coord = (valeur: number) => horizontal ? { xAxis: valeur } : { yAxis: valeur };
  return {
    silent: true, symbol: 'none',
    label: { show: false },
    lineStyle: { color: c.j.doux, width: 1, type: 'solid' as const },
    data: [
      ...(zero ? [coord(0)] : []),
      ...seuils.filter((s) => Number.isFinite(s.valeur)).map((s) => ({
        ...coord(s.valeur),
        label: { show: true, position: 'insideStartTop' as const, formatter: c.txt(s.libelle), color: c.j.doux, fontFamily: POLICES.sans, fontSize: 12 },
        lineStyle: { type: 'dashed' as const },
      })),
    ],
  };
}

/** Toutes les rangées estimées de la légende réservent leur place. */
export function hautLegende(c: Communes, noms: readonly string[]): number {
  const rangees = rangeesLegende(noms.map(c.txt), c.largeur - 8);
  return 20 + 20 * rangees + 8;
}
