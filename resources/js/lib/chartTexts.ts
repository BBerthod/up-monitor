import type { TextesGraphique } from '../../theme/src/vue/graphiques'

/**
 * Interface texts of the design system charts, in English: the theme's defaults are French. Every chart of
 * Up passes this object as its `textes` prop.
 */
export const CHART_TEXTS: TextesGraphique = {
    repere: (position, libelle) => (libelle ? `Marker ${position}: ${libelle}` : `Marker ${position}`),
    periode: (etendue, libelle) => `Period ${etendue}: ${libelle}`,
    entre: (avant, apres) => `between ${avant} and ${apres}`,
    aucuneDonnee: 'No data',
    legende: 'Legend',
    aujourdhui: 'Today',
    aujourdhuiCourt: 'Today',
    datesInvalides: 'Invalid dates',
    valeurManquante: 'no value',
    resumeSparkline: (serie, min, max, derniere) => `${serie}: from ${min} to ${max}, latest ${derniere}`,
}
