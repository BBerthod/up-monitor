import type { ReactNode } from 'react';
import { Pictogramme } from './Pictogramme';

export interface EtatVideProps {
  titre: string;
  texte?: string | undefined;
  /** Pictogramme discret ; une boîte vide par défaut, `null` pour n'en mettre aucun. */
  icone?: ReactNode;
  /** Zone d'action (boutons). */
  action?: ReactNode;
}

/** État vide : pictogramme discret, titre, texte facultatif et zone d'action. */
export function EtatVide({ titre, texte, icone, action }: EtatVideProps) {
  const pictogramme = icone === undefined ? <Pictogramme nom="vide" /> : icone;
  return (
    <div className="rk-etat-vide">
      {pictogramme !== null && <div className="rk-etat-vide-icone" aria-hidden="true">{pictogramme}</div>}
      <p className="rk-etat-vide-titre">{titre}</p>
      {texte && <p className="rk-etat-vide-texte">{texte}</p>}
      {action !== undefined && action !== null && action !== false && <div className="rk-etat-vide-action">{action}</div>}
    </div>
  );
}
