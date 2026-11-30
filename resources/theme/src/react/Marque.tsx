import { marqueSvg, type MarqueRadiank, type VarianteMarque } from '../charte/logo';

export interface MarqueProps {
  produit: MarqueRadiank;
  taille?: number | undefined;
  accent?: string | undefined;
  variante?: VarianteMarque | undefined;
}

/** Marque d'un produit (Radiank, Ecryn, Up, Tascinx) : tuile, tuile pleine ou signe seul. Décorative : le lien ou le titre qui l'entoure porte le nom. */
// Sans accent, la charte choisit : or des traits pour le point, aplat d'or pour la tuile pleine.
export function Marque({ produit, taille: tailleDemandee = 30, accent, variante = 'tuile' }: MarqueProps) {
  const taille = Number.isFinite(tailleDemandee) && tailleDemandee > 0 ? tailleDemandee : 30;
  // Le SVG vient de la charte (accent validé, aucune donnée utilisateur).
  const svg = marqueSvg(produit, { accent, taille, variante });
  return <span className="rk-marque" data-produit={produit} style={{ display: 'inline-flex', flex: 'none' }} aria-hidden="true" dangerouslySetInnerHTML={{ __html: svg }} />;
}
