import { useId, type ReactNode } from 'react';
export interface SectionReglagesProps {
  titre: string;
  description?: string | undefined;
  children?: ReactNode;
}
/** Section de réglages : titre de niveau 2, description courte et contenu. */
export function SectionReglages({ titre, description, children }: SectionReglagesProps) {
  const id = `section-reglages-${useId()}`;
  return <section className="rk-section-reglages" aria-labelledby={id}><h2 id={id}>{titre}</h2>{description && <p className="rk-reglages-description">{description}</p>}{children}</section>;
}
