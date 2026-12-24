export interface SeparateurOuProps {
  /** Le mot entre les filets (« ou » par défaut). */
  libelle?: string;
}

/** Séparateur « ou » entre deux méthodes de connexion : un mot centré entre deux filets. Le mot est lu, le filet est décoratif. */
export function SeparateurOu({ libelle = 'ou' }: SeparateurOuProps) {
  return <div className="rk-separateur-ou"><span>{libelle}</span></div>;
}
