import type { EChartsOption } from 'echarts';
import { POLICES } from '../charte/index';
import { resoudre, type Communes } from './outils';
import { socle } from './socle';
import type { OptionsCommunes } from './types';

const sansDonnees = (c: Communes): EChartsOption => ({
  ...socle(c, { sansInfobulle: true }),
  tooltip: { show: false },
  xAxis: { show: false },
  yAxis: { show: false },
  series: [],
});

function messageCentre(message: string, communes: OptionsCommunes, erreur: boolean): EChartsOption {
  const c = resoudre(communes);
  return {
    ...sansDonnees(c),
    graphic: {
      type: 'text', left: 'center', top: 'middle', silent: true,
      style: { text: c.txt(message), fill: erreur ? c.j.etatErreur : c.j.faible, fontFamily: POLICES.sans, fontSize: 13, align: 'center' },
    },
  };
}

/** État sans données, choisi explicitement par le consommateur. */
export function optionVide(message: string, communes: OptionsCommunes): EChartsOption {
  return messageCentre(message, communes, false);
}

/** Échec de chargement ; le message suit le passe-plat de discrétion. */
export function optionErreur(message: string, communes: OptionsCommunes): EChartsOption {
  return messageCentre(message, communes, true);
}

/** Squelette proportionnel au conteneur, sans valeur métier ni axe visible. */
export function optionChargement(communes: OptionsCommunes, forme: 'barres' | 'ligne' | 'donut'): EChartsOption {
  const c = resoudre(communes);
  return {
    ...sansDonnees(c),
    series: [{
      type: 'custom', coordinateSystem: 'none', silent: true, data: [0],
      tooltip: { show: false },
      renderItem: (_params, api) => {
        const diametre = Math.min(api.getWidth(), api.getHeight()) * 0.6;
        const largeur = forme === 'donut' ? diametre : api.getWidth() * 0.8;
        const hauteur = forme === 'donut' ? diametre : api.getHeight() * 0.6;
        const enfants = forme === 'barres'
          ? [0.4, 0.7, 0.53, 1, 0.67].map((h, i) => ({
              type: 'rect' as const,
              shape: { x: i * largeur / 4.6, y: hauteur * (1 - h), width: largeur / 7.67, height: hauteur * h, r: 3 },
              style: { fill: c.j.faible },
            }))
          : forme === 'ligne'
            ? [{ type: 'polyline' as const, shape: { points: [[0, hauteur], [largeur / 4, hauteur * 0.4], [largeur / 2, hauteur * 0.6], [largeur * 0.75, 0], [largeur, hauteur * 0.2]] }, style: { stroke: c.j.faible, lineWidth: 8, fill: 'none' } }]
            : [{ type: 'ring' as const, shape: { cx: hauteur / 2, cy: hauteur / 2, r: hauteur / 2, r0: hauteur * 0.375 }, style: { fill: c.j.faible } }];
        return {
          type: 'group', x: (api.getWidth() - largeur) / 2, y: (api.getHeight() - hauteur) / 2,
          children: enfants.map((enfant) => ({
            ...enfant,
            style: { ...enfant.style, opacity: 0.3 },
            ...(c.animer ? { keyframeAnimation: { duration: 1400, loop: true, keyframes: [{ percent: 0, style: { opacity: 0.3 } }, { percent: 0.5, style: { opacity: 0.18 } }, { percent: 1, style: { opacity: 0.3 } }] } } : {}),
          })),
        };
      },
    }],
  } as EChartsOption;
}
