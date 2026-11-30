import { useContext, type ReactNode } from 'react';
import { textesErreur } from '../charte/erreurs';
import { ContexteHorsApplication } from './CoqueHorsApplication';

export interface PageErreurProps {
  /** Code HTTP : 403, 404, 419, 429, 500, 503 ont un texte par défaut, tout autre nombre reçoit le texte générique. */
  code: number;
  /** Remplace le titre par défaut. */
  titre?: string | undefined;
  /** Remplace la phrase par défaut. */
  message?: string | undefined;
  /** Niveau du titre hors `CoqueHorsApplication` (1 par défaut ; 2 sous un `h1` déjà présent). */
  niveauTitre?: 1 | 2 | 3 | 4;
  /** Actions : retour à l'accueil, nouvel essai. */
  actions?: ReactNode;
}

/**
 * Contenu d'une page d'erreur : code en mono, titre, phrase, puis les actions.
 * Dans `CoqueHorsApplication`, le titre de la page est celui de la coque : passer `textesErreur(code).titre` (ou le sien) à la coque, ce composant n'en rend pas un second.
 */
export function PageErreur({ code, titre, message, niveauTitre = 1, actions }: PageErreurProps) {
  const texte = textesErreur(code);
  const dansCoque = useContext(ContexteHorsApplication);
  const Titre = `h${String(niveauTitre)}` as 'h1' | 'h2' | 'h3' | 'h4';
  const aActions = actions !== undefined && actions !== null && actions !== false;
  return (
    <div className="rk-page-erreur">
      <p className="rk-page-erreur-code">{code}</p>
      {!dansCoque && <Titre className="rk-page-erreur-titre">{titre ?? texte.titre}</Titre>}
      <p className="rk-page-erreur-message">{message ?? texte.message}</p>
      {aActions && <div className="rk-page-erreur-actions">{actions}</div>}
    </div>
  );
}
