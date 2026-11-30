import type { JetonsTheme } from '../charte/index';

/** Réglages communs à toutes les fabriques. Aucun DOM ; seule la préférence de mouvement est lue si animer est absent. */
export type OptionsCommunes = {
  /** Valeur complète (infobulle, centre du donut, étiquettes de données). Format libre fourni par le projet consommateur. */
  formater: (valeur: number) => string;
  /** Valeur courte pour les axes (sans unité). Par défaut notation compacte, locale fr-CH (format masqué en mode discret). */
  formaterAxe?: (valeur: number) => string;
  /** Passe-plat des libellés (noms, catégories) : le mode discret y masque les valeurs écrites dans le texte. */
  texte?: (texte: string) => string;
  /** Mode discret : aucune valeur lisible, pourcentages compris. */
  discret?: boolean;
  /** Animations d'entrée (600 ms au plus). Faux quand l'utilisateur demande moins de mouvement. */
  animer?: boolean;
  /** Largeur du conteneur en pixels ; estimation prudente de 320 px si absente. */
  largeur?: number | undefined;
  /** Résumé accessible du graphique. */
  description?: string;
  /** Nombre approximatif de graduations de l'axe des valeurs (4 par défaut ; ECharts arrondit vers un pas lisible). */
  graduations?: number;
  /** Jetons du mode actif (clair par défaut). */
  jetons?: JetonsTheme;
};

export type SerieGraph = { nom: string; valeurs: readonly number[]; couleur?: string | undefined };
export type PartDonut = { libelle: string; valeur: number; couleur?: string | undefined };
export type ModeBarres = 'simple' | 'empile' | 'positifNegatif';
export type PointNuage = { id: string; libelle: string; x: number; y: number; taille: number; couleur?: string | undefined };
export type Fourchette = { id: string; libelle: string; min: number; max: number; couleur?: string | undefined };

export type SeuilGraph = { libelle: string; valeur: number };

/** Événement daté sur une courbe : un trait au `debut`, et une bande jusqu'à `fin` si elle est fournie. Chaînes ISO (`2026-03-05`), horodatages ou `Date`. */
export type EvenementGraph = { debut: string | number | Date; fin?: string | number | Date | undefined; libelle: string };
