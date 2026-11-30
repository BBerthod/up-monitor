import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle, legendeSeries } from './socle';
import { aplatSerie, couleurSerie, largeurTexte, rangeesLegende, estFini, ligneInfobulle, resoudre, type Communes } from './outils';
import type { OptionsCommunes, PartDonut } from './types';

export type ParamsDonut = {
  parts: readonly PartDonut[];
  legende?: 'auto' | 'aucune' | undefined;
  largeur?: number | undefined;
  /** Format du total central ; le mode discret conserve le formateur masqué commun. */
  formaterCentre?: ((valeur: number) => string) | undefined;
  /** Légende sous la valeur du centre (« éléments », « par période »...). */
  libelleTotal?: string | undefined;
  /** Libellé de la part mise en avant ; les autres sont atténuées. */
  selection?: string | null;
};

type ParamPart = { name?: string; value?: number; color?: string; percent?: number };

/** Parts retenues : valeurs finies et strictement positives. */
export const partsRetenues = (parts: readonly PartDonut[]): PartDonut[] => parts.filter((p) => estFini(p.valeur) && p.valeur > 0);

/** Anneau épais et plat : coins arrondis, espace entre les parts, valeur totale au centre, la part survolée s'élargit. */
export function optionDonut(params: ParamsDonut, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const retenues = partsRetenues(params.parts);
  const total = retenues.reduce((somme, p) => somme + p.valeur, 0);
  const avecLegende = params.legende !== 'aucune' && retenues.length >= 2;
  const largeur = params.largeur ?? c.largeur;
  const lateral = largeur >= 480;
  let abreger = false;
  const entree = (nom: string): string => {
    const texte = c.txt(nom);
    const libelle = abreger && texte.length > 14 ? texte.slice(0, 13) + '…' : texte;
    const part = retenues.find((p) => p.libelle === nom);
    if (!part || c.discret) return libelle;
    const pourcentage = part.valeur / total * 100;
    return libelle + ' · ' + (Math.round(pourcentage) === 0 ? '< 1' : pourcentage.toFixed(0)) + ' %';
  };
  let noms = retenues.map((p) => entree(p.libelle));
  let rangees = rangeesLegende(noms, Math.max(1, largeur - 8));
  if (!lateral && rangees > 3) {
    abreger = true;
    noms = retenues.map((p) => entree(p.libelle));
    rangees = rangeesLegende(noms, Math.max(1, largeur - 8));
  }
  const reserveBas = avecLegende && !lateral ? 12 + 20 * rangees : 0;
  const plafondDroite = Math.floor(largeur * 0.45);
  // 16 px de marge : ECharts mesure le texte plus large que l'estimation de 6,5 px par caractère.
  const voulueDroite = Math.max(100, ...noms.map((nom) => largeurTexte(nom) + 28 + 16));
  const reserveDroite = avecLegende && lateral ? Math.min(plafondDroite, voulueDroite) : 0;
  // Le texte n'est borné que si la réserve a été plafonnée : l'entrée la plus longue ne tient alors vraiment pas.
  const tronquer = voulueDroite > plafondDroite;
  const selection = params.selection ?? null;
  const complet = c.fmt(total);
  const compact = new Intl.NumberFormat('fr-CH', { notation: 'compact', maximumFractionDigits: 2 }).format(total);
  // Une unité stable autour du nombre est conservée ; un format libre reste intact jusqu'à 9 caractères.
  const decouper = (v: number) => /^([^\d]*?)([+-]?\d[\d\s.,'’]*)([^\d]*)$/.exec(c.fmt(v));
  const un = decouper(1);
  const deux = decouper(2);
  const nombre = (m: RegExpExecArray | null): number => Number(m?.[2]?.replace(/[\s'’]/g, '').replace(',', '.'));
  const uniteSeparable = un && deux && nombre(un) === 1 && nombre(deux) === 2 && un[1] === deux[1] && un[3]?.trim() === deux[3]?.trim();
  let centre = c.discret ? complet : params.formaterCentre?.(total) ?? (uniteSeparable
    ? `${un[1]?.trim() ? un[1].trim() + ' ' : ''}${compact}${un[3]?.trim() ? ' ' + un[3].trim() : ''}`
    : complet.length <= 9 ? complet : compact);
  let sousTitre = c.txt(params.libelleTotal ?? 'total');
  // Sans hauteur fournie, on estime le trou sur la carte de référence de 260 px.
  const trou = Math.max(1, Math.min(largeur - reserveDroite, 260 - reserveBas) * 0.68 - 16);
  if (avecLegende && largeurTexte(centre, 24) > trou && !c.discret) centre = compact;
  if (avecLegende && (largeurTexte(sousTitre, 12) > trou || trou < 72)) sousTitre = '';
  const tailleCentre = avecLegende ? Math.min(24, 12 * trou / Math.max(1, largeurTexte(centre))) : 24;
  const data = retenues.map((p, i) => ({
    name: p.libelle,
    value: p.valeur,
    // La part en or se pose en aplat bordé de l'or des traits (`aplatSerie`) ; les autres gardent le filet de surface entre les parts.
    itemStyle: { borderColor: c.j.surface, borderWidth: 1, ...aplatSerie(couleurSerie(c.j, i, p.couleur), c.j), opacity: selection === null || selection === p.libelle ? 1 : 0.35 },
  }));
  return {
    ...(avecLegende ? { legend: {
      ...legendeSeries(c, false),
      padding: 0, itemGap: 10,
      type: 'plain' as const,
      ...(lateral
        ? { orient: 'vertical' as const, right: 4, top: 'middle', width: reserveDroite - 12, textStyle: { fontFamily: POLICES.sans, fontSize: 12, color: c.j.doux, ...(tronquer ? { width: reserveDroite - 28, overflow: 'truncate' as const } : {}) } }
        : { orient: 'horizontal' as const, left: 'center', bottom: 4, width: Math.max(1, largeur - 8) }),
      data: retenues.map((p) => p.libelle),
      formatter: entree,
    } } : {}),
    title: {
      text: centre,
      subtext: sousTitre,
      left: 'center', top: 'center',
      ...(avecLegende ? { show: false } : {}),
      itemGap: 2,
      textStyle: { color: c.j.texte, fontFamily: POLICES.sans, fontSize: tailleCentre, fontWeight: 500 },
      subtextStyle: { color: c.j.doux, fontFamily: POLICES.sans, fontSize: 12 },
    },
    ...(avecLegende ? { graphic: {
      type: 'group' as const, left: '50%', top: '50%', bounding: 'raw' as const,
      width: 0, height: 0, silent: true,
      children: [{
        type: 'text' as const, x: -reserveDroite / 2, y: -reserveBas / 2,
        style: {
          text: `{total|${centre}}${sousTitre ? `\n{detail|${sousTitre}}` : ''}`,
          align: 'center' as const, verticalAlign: 'middle' as const,
          rich: {
            total: { fill: c.j.texte, fontFamily: POLICES.sans, fontSize: tailleCentre, fontWeight: 500, lineHeight: tailleCentre + 4 },
            detail: { fill: c.j.doux, fontFamily: POLICES.sans, fontSize: 12, lineHeight: 15 },
          },
        },
      }],
    } } : {}),
    ...socle(c, { tooltip: {
      ...(retenues.length === 0 ? { show: false } : {}),
      trigger: 'item',
      formatter: (brut: unknown): string => {
        const p = brut as ParamPart;
        const pourcentage = c.discret || p.percent === undefined ? '' : ` <span style="color:${c.j.doux}">${(p.value ?? 0) > 0 && Math.round(p.percent) === 0 ? '&lt; 1' : p.percent.toFixed(0)} %</span>`;
        return ligneInfobulle(p.color ?? c.j.doux, c.txt(p.name ?? ''), c.fmt(p.value ?? 0)) + (pourcentage === '' ? '' : `<div style="text-align:right">${pourcentage}</div>`);
      },
    } }),
    series: [
      {
        type: 'pie',
        radius: ['68%', '88%'],
        center: ['50%', '50%'],
        ...(avecLegende ? lateral ? { right: reserveDroite } : { bottom: reserveBas } : {}),
        startAngle: 90,
        minAngle: 4,
        padAngle: 2,
        avoidLabelOverlap: true,
        label: { show: false },
        labelLine: { show: false },
        itemStyle: { borderRadius: 4, borderWidth: 0, shadowBlur: 0 },
        emphasis: { scale: true, scaleSize: 6, itemStyle: { shadowBlur: 0 } },
        animationType: 'expansion',
        animationDelay: (i: number) => (c.animer ? Math.min(180, i * 40) : 0),
        data,
        ...(retenues.length === 0 ? {
          silent: true, padAngle: 0, minAngle: 0,
          tooltip: { show: false },
          emphasis: { disabled: true },
          itemStyle: { borderRadius: 0, borderWidth: 0 },
          data: [{ value: 1, itemStyle: { color: c.j.bord } }],
        } : {}),
      },
    ],
  };
}
