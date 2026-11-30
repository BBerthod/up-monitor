// Entrée des graphiques, séparée de `./index` : l'enveloppe dépend d'ECharts (dépendance de pair), qu'une application sans graphique n'a pas à fournir.
export { GraphECharts, type GraphEChartsProps } from './GraphECharts';
export type { ContexteGraphique, ElementGraphique, FabriqueGraphique, MiseAJourGraphique } from '../graphiques/enveloppe';
