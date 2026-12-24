import type { Donnee, Periode, Repere, Serie, TextesGraphique } from './svg';

export interface PropsCommunes {
  hauteur?: number | undefined;
  libelle?: string | undefined;
  formatValeur?: ((nombre: number) => string) | undefined;
  textes?: Partial<TextesGraphique> | undefined;
}
export interface PropsCartesiennes extends PropsCommunes {
  donnees: readonly Donnee[];
  series: readonly Serie[];
  legende?: boolean | undefined;
}
export interface GraphAireProps extends PropsCartesiennes {
  /** Bandes de période derrière l’aire, de `debut` à `fin` inclus. */
  periodes?: readonly Periode[] | undefined;
  /** Repères verticaux libellés, annoncés par l’infobulle et le clavier. */
  reperes?: readonly Repere[] | undefined;
  /** Bornes de l’axe Y ; une borne omise reste calculée. Hors bornes, une valeur est écrêtée. */
  minY?: number | undefined;
  maxY?: number | undefined;
}
export interface GraphBarresProps extends PropsCartesiennes {}
export interface GraphBarresHorizontalesProps extends PropsCartesiennes {}
export interface GraphFluxEmpileProps extends PropsCartesiennes {}
/** Les catégories utilisent la première série pour leur valeur ; les couleurs suivent leur ordre. */
export interface GraphBeignetProps extends PropsCommunes {
  libelleTotal?: string | undefined;
  donnees: readonly Donnee[];
  series: readonly Serie[];
  legende?: boolean | undefined;
}
export interface SparklineProps extends PropsCommunes {
  donnees: readonly Donnee[];
  series: readonly Serie[];
  /** Bornes de l’axe Y ; une borne omise reste calculée. Hors bornes, une valeur est écrêtée. */
  minY?: number | undefined;
  maxY?: number | undefined;
}
export interface DonneeGantt {
  nom: string;
  debut: number;
  fin: number;
  serie: string;
  avancement?: number;
}
export interface GanttProps extends PropsCommunes {
  donnees: readonly DonneeGantt[];
  series: readonly Serie[];
  aujourdHui?: number | undefined;
}
export interface JaugeProps extends PropsCommunes {
  donnees: readonly Donnee[];
  series: readonly Serie[];
  texteCentre?: string | undefined;
}
