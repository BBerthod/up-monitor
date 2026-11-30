import { JETONS, POLICES, type ModeCharte } from '../charte/index';
import { infobulle, resoudre } from './outils';

/** Nom sous lequel le thème d'un mode se déclare auprès d'ECharts (`echarts.registerTheme`). */
export const nomTheme = (mode: ModeCharte): string => `radiank-${mode}`;

/**
 * Thème ECharts de la charte : palette, polices (IBM Plex Sans, IBM Plex Mono pour les axes), filets fins, infobulle.
 * Construit depuis les jetons : le clair et le sombre ne diffèrent que par eux.
 */
export function themeEcharts(mode: ModeCharte): Record<string, unknown> {
  const j = JETONS[mode];
  const axe = {
    axisLine: { show: true, lineStyle: { color: j.doux, width: 1 } },
    axisTick: { show: false },
    axisLabel: { color: j.doux, fontFamily: POLICES.mono, fontSize: 12 },
    splitLine: { show: true, lineStyle: { color: j.bord, width: 1 } },
    nameTextStyle: { color: j.doux, fontFamily: POLICES.mono, fontSize: 12 },
  };
  return {
    color: [...j.graph],
    backgroundColor: 'transparent',
    textStyle: { color: j.doux, fontFamily: POLICES.sans, fontSize: 12 },
    animationDuration: 600,
    animationDurationUpdate: 300,
    animationEasing: 'cubicOut',
    categoryAxis: { ...axe, axisLabel: { ...axe.axisLabel, fontFamily: POLICES.sans }, splitLine: { show: false } },
    valueAxis: { ...axe, splitNumber: 4, axisLine: { show: false } },
    logAxis: { ...axe, axisLine: { show: false } },
    line: { symbol: 'circle', symbolSize: 6, smooth: false },
    tooltip: infobulle(resoudre({ jetons: j, formater: String })),
  };
}
