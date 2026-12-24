import type { SparklineProps } from '../graphiques/props';
import { formaterVariation, tonVariation } from './variation';

export interface CarteChiffreProps {
  libelle: string;
  valeur?: string | number | null;
  variation?: number;
  haussePositive?: boolean;
  chargement?: boolean;
  sparkline?: SparklineProps;
}

export function classeVariationChiffre(n: number, haussePositive = true): string {
  const ton = tonVariation(n, haussePositive ? 'hausse-favorable' : 'baisse-favorable');
  return ton === 'succes' ? 'rk-chiffre-bon' : ton === 'danger' ? 'rk-chiffre-mauvais' : '';
}

export function decrireVariation(n: number, haussePositive = true): string {
  const nombre = formaterVariation(n, 'pourcent', 'fr-FR').replace('-', '−');
  const sens = n > 0 ? 'hausse' : n < 0 ? 'baisse' : 'stable';
  const ton = tonVariation(n, haussePositive ? 'hausse-favorable' : 'baisse-favorable');
  const appreciation = ton === 'neutre' ? 'neutre' : ton === 'succes' ? 'favorable' : 'défavorable';
  return `${n === 0 ? nombre.replace('+', '') : nombre} · ${sens} · ${appreciation}`;
}
