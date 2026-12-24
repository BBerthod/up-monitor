export type SensVariation = 'hausse-favorable' | 'baisse-favorable';
export type FormatVariation = 'pourcent' | 'nombre';
export type TonVariation = 'succes' | 'danger' | 'neutre' | 'indisponible';

/** La direction numérique reste distincte de son interprétation favorable. */
export function tonVariation(valeur: number | null, sens: SensVariation = 'hausse-favorable'): TonVariation {
  if (valeur === null) return 'indisponible';
  if (valeur === 0) return 'neutre';
  return (valeur > 0) === (sens === 'hausse-favorable') ? 'succes' : 'danger';
}

/** Pourcentages exprimés en points : 12,5 devient +12,5 %, sans multiplication par 100. */
export function formaterVariation(valeur: number, format: FormatVariation = 'pourcent', locale = 'fr-CH'): string {
  return new Intl.NumberFormat(locale, {
    style: format === 'pourcent' ? 'percent' : 'decimal',
    signDisplay: 'always',
    maximumFractionDigits: format === 'pourcent' ? 1 : 3,
  }).format((valeur === 0 ? 0 : valeur) / (format === 'pourcent' ? 100 : 1));
}
