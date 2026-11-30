import type { ReactNode } from 'react';
export interface LigneReglageProps {
  libelle: string;
  description?: string | undefined;
  /** Identifiant du contrôle ; absent, le libellé est un simple texte. */
  pour?: string | undefined;
  children?: ReactNode;
}
/** Libellé à gauche et contrôle à droite, empilés sous 640 px. */
export function LigneReglage({ libelle, description, pour, children }: LigneReglageProps) {
  return <div className="rk-ligne-reglage"><div className="rk-reglages-texte">{pour !== undefined ? <label className="rk-reglage-libelle" htmlFor={pour}>{libelle}</label> : <span className="rk-reglage-libelle">{libelle}</span>}{description && <p className="rk-reglages-description">{description}</p>}</div><div className="rk-reglage-controle">{children}</div></div>;
}
