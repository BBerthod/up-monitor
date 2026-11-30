import { POLICES } from '../charte/index';
import type { EChartsOption } from 'echarts';
import { socle } from './socle';
import { aplatSerie, estFini, largeurTexte, ligneInfobulle, resoudre, type Communes } from './outils';
import type { OptionsCommunes } from './types';

export type ParamsJauge = {
  disponible: number | null;
  cible3?: number | null | undefined;
  cible6?: number | null | undefined;
  /** Remplace les cibles historiques lorsqu'il est fourni, même vide. */
  reperes?: readonly { libelle: string; valeur: number }[] | undefined;
};

function reperesJauge(p: ParamsJauge) {
  return (p.reperes ?? ([['3 mois', p.cible3], ['6 mois', p.cible6]] as const).flatMap(([libelle, valeur]) =>
    estFini(valeur) && valeur > 0 ? [{ libelle, valeur }] : [],
  )).filter((r) => estFini(r.valeur) && r.valeur >= 0).slice().sort((a, b) => a.valeur - b.valeur);
}

/** Borne haute de l'axe : le plus grand du disponible et des cibles, avec 15 % de marge. */
export function maxJauge(p: ParamsJauge): number {
  const cibles = reperesJauge(p).map((r) => r.valeur);
  return Math.max(p.disponible ?? 0, ...cibles) * 1.15;
}

export const jaugeVide = (p: ParamsJauge): boolean => p.disponible === null || !estFini(p.disponible) || !(maxJauge(p) > 0);

/** Couleur de remplissage : succès au-delà de 6 mois, or de l'accent (première série) au-delà de 3 mois, danger en dessous. */
export function couleurJauge(p: ParamsJauge, c: Pick<Communes, 'j'>): string {
  const d = p.disponible ?? 0;
  if (estFini(p.cible6) && d >= p.cible6) return c.j.succes;
  if (estFini(p.cible3) && d >= p.cible3) return c.j.graph[0] as string;
  return p.reperes !== undefined ? c.j.graph[0] as string : c.j.danger;
}

/** Barre de progression arrondie sur un rail, repères verticaux libres ou issus des cibles historiques. */
export function optionJauge(params: ParamsJauge, communes: OptionsCommunes): EChartsOption {
  const c: Communes = resoudre(communes);
  const dispo = Math.max(0, params.disponible ?? 0);
  const maximum = maxJauge(params);
  const valeurs = reperesJauge(params);
  const largeur = Math.max(1, c.largeur - 4);
  const complets = valeurs.map((r) => c.txt(r.libelle) + ' · ' + c.fmt(r.valeur));
  const courts = valeurs.map((r) => c.txt(r.libelle));
  const placer = (textes: string[], nombreRangees: number) => {
    const fins = Array.from({ length: nombreRangees }, () => -8);
    return valeurs.map((r, i) => {
      const taille = largeurTexte(textes[i] ?? '', 12);
      const x = maximum > 0 ? r.valeur / maximum * largeur : 0;
      const align = x - taille / 2 < 0 ? 'left' as const : x + taille / 2 > largeur ? 'right' as const : 'center' as const;
      const debut = align === 'left' ? x : align === 'right' ? x - taille : x - taille / 2;
      const rangee = debut < 0 || debut + taille > largeur ? -1 : fins.findIndex((fin) => debut >= fin + 8);
      if (rangee >= 0) fins[rangee] = debut + taille;
      return { rangee, align };
    });
  };
  let textes = complets;
  let places = placer(textes, 1);
  if (places.some((p) => p.rangee < 0)) { textes = courts; places = placer(textes, 1); }
  if (places.some((p) => p.rangee < 0)) places = placer(textes, 2);
  const deuxRangees = places.some((p) => p.rangee === 1);
  const reperes = valeurs.map(({ valeur }, i) => ({
    xAxis: valeur,
    label: {
      show: (places[i]?.rangee ?? -1) >= 0,
      formatter: textes[i],
      position: places[i]?.rangee === 1 ? 'start' as const : 'end' as const,
      align: places[i]?.align,
      color: c.j.doux, fontFamily: POLICES.sans, fontSize: 12, distance: 4,
    },
  }));
  // L'or se pose en aplat (`accentPlein`), bordé de l'or des traits qui porte le 3:1, comme le bouton primaire ; en sombre les deux sont égaux.
  const remplissage = aplatSerie(couleurJauge(params, c), c.j);
  const description = valeurs.length > 0
    ? [c.description, ...valeurs.map((r) => r.libelle + ' · ' + c.fmt(r.valeur))].filter(Boolean).join('. ')
    : c.description;
  return {
    ...socle({ ...c, ...(description !== undefined ? { description } : {}) }, { tooltip: {
      trigger: 'item',
      formatter: () => valeurs.map((r) => ligneInfobulle(c.j.doux, c.txt(r.libelle), c.fmt(r.valeur))).join(''),
    } }),
    // 18 px de grille garantissent la barre historique de 14 px ; deux rangées demandent 70 px.
    grid: { left: 2, right: 2, top: 26, bottom: deuxRangees ? 26 : 2, ...(deuxRangees ? { height: 18 } : {}) },
    xAxis: { type: 'value', splitNumber: 3, min: 0, max: maximum, show: false },
    yAxis: { type: 'category', data: ['jauge'], show: false },
    series: [
      {
        type: 'bar',
        barWidth: 14,
        showBackground: true,
        backgroundStyle: { color: c.j.bord, borderRadius: 7 },
        itemStyle: { ...remplissage, borderRadius: 7 },
        silent: false,
        data: dispo > 0 ? [dispo] : [],
        markLine: {
          silent: true,
          symbol: 'none',
          lineStyle: { color: c.j.doux, width: 2, type: 'solid' },
          data: reperes,
        },
      },
    ],
  } as EChartsOption;
}
