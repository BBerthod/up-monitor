export interface LienEvitementProps {
  /** Ancre de la zone de contenu (`#contenu` par défaut, l'id du `<main>` de `CoqueRadiank`). */
  cible?: string;
  /** Texte du lien (« Aller au contenu » par défaut). */
  libelle?: string;
}

/**
 * Lien d'évitement : premier élément focalisable de la page, invisible tant qu'il n'a pas le focus, qui saute la navigation vers `cible`.
 * À placer au début de `<body>` ou de la page. `CoqueRadiank` le rend déjà.
 */
export function LienEvitement({ cible = '#contenu', libelle = 'Aller au contenu' }: LienEvitementProps) {
  return <a href={cible} className="rk-evitement">{libelle}</a>;
}
