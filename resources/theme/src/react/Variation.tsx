import type { ComponentPropsWithoutRef } from 'react';
import { tonVariation, formaterVariation, type SensVariation, type FormatVariation } from '../charte/variation';
import { classes } from './types';
export type VariationProps = Omit<ComponentPropsWithoutRef<'span'>, 'children'> & {
  valeur: number | null; format?: FormatVariation; locale?: string; reference?: string;
  sens?: SensVariation; libelleIndisponible?: string;
};
export function Variation({ valeur, format = 'pourcent', locale = 'fr-CH', reference, sens = 'hausse-favorable', libelleIndisponible = '—', className, ...reste }: VariationProps) {
  return <span {...reste} className={classes('rk-variation', `rk-variation-${tonVariation(valeur, sens)}`, className)}>{valeur !== null && valeur !== 0 && <span className="rk-variation-direction" aria-hidden="true">{valeur > 0 ? '▲' : '▼'}</span>}{valeur === null ? libelleIndisponible : formaterVariation(valeur, format, locale)}{reference && <span className="rk-sr"> {reference}</span>}</span>;
}
