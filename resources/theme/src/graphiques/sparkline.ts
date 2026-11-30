import type { EChartsOption } from 'echarts';
import { socle } from './socle';
import { avecAlpha, couleurSerie, estFini, resoudre, type Communes } from './outils';
import type { OptionsCommunes } from './types';

export type ParamsSparkline = { valeurs: readonly number[]; couleur?: string | undefined };

export const sparklineVide = (p: ParamsSparkline): boolean => !p.valeurs.some((v) => estFini(v));

/** Mini courbe sans axes : trait fin, aire très légère, point sur la dernière valeur. Silencieuse (aucune infobulle). */
export function optionSparkline(params: ParamsSparkline, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const couleur = couleurSerie(c.j, 0, params.couleur);
  const finies = params.valeurs.map((v, i) => ({ v, i })).filter((x) => estFini(x.v));
  const dernier = finies[finies.length - 1];
  return {
    ...socle(c, { sansInfobulle: true }),
    grid: { left: 3, right: 5, top: 3, bottom: 3 },
    xAxis: { type: 'category', show: false, boundaryGap: false, data: params.valeurs.map((_, i) => i) },
    yAxis: { type: 'value', splitNumber: 3, show: false, scale: true },
    series: [
      {
        type: 'line',
        silent: true,
        smooth: 0.25,
        sampling: 'lttb',
        symbol: 'none',
        connectNulls: false,
        lineStyle: { color: couleur, width: 1.5, shadowBlur: 0, cap: 'round', join: 'round' },
        areaStyle: { color: { type: 'linear', x: 0, y: 0, x2: 0, y2: 1, colorStops: [{ offset: 0, color: avecAlpha(couleur, 0.22) }, { offset: 1, color: avecAlpha(couleur, 0) }] } },
        data: params.valeurs.map((v) => (estFini(v) ? v : null)),
        markPoint: dernier
          ? { silent: true, symbol: 'circle', symbolSize: 4, itemStyle: { color: couleur, borderColor: c.j.surface, borderWidth: 1.5 }, label: { show: false }, data: [{ coord: [dernier.i, dernier.v] }] }
          : undefined,
      },
    ],
  } as EChartsOption;
}
