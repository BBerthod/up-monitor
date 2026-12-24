import type { ReactNode } from 'react';
import { Carte } from './Carte';
export interface GroupeReglagesProps {
  titre?: string | undefined;
  children?: ReactNode;
}
/** Carte de réglages ; ses lignes sont séparées par un filet. */
export function GroupeReglages({ titre, children }: GroupeReglagesProps) {
  return <Carte className="rk-groupe-reglages" titre={titre} niveauTitre={3}><div className="rk-groupe-reglages-lignes">{children}</div></Carte>;
}
