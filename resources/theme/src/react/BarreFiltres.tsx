import type { ReactNode } from 'react';
import { Bouton } from './Bouton';

export interface BarreFiltresProps {
  /** Titre affiché en tête, et nom accessible de la barre. */
  titre?: string | undefined;
  /** Résumé du filtre (« 12 sur 48 »), en police mono dans un `role="status"` : il est annoncé quand il change. */
  compte?: string | undefined;
  /** Vrai : le bouton « Réinitialiser » s'affiche. */
  reinitialisable?: boolean | undefined;
  onReinitialiser?: (() => void) | undefined;
  libelleReinitialiser?: string | undefined;
  /** Présent : le bouton « Fermer » s'affiche. */
  onFermer?: (() => void) | undefined;
  libelleFermer?: string | undefined;
  /** Critères de filtre : zone défilante dont la hauteur maximale vient de `--rk-barre-filtres-hauteur-max`. */
  children?: ReactNode;
}

/**
 * Conteneur de filtres posé au-dessus d'un contenu : carte, en-tête fixe (titre, compte, actions) et zone de critères qui défile
 * quand elle dépasse `--rk-barre-filtres-hauteur-max` (35dvh, 45dvh à partir de 1024 px), pour ne pas écraser le contenu dessous.
 */
export function BarreFiltres({ titre, compte, reinitialisable = false, onReinitialiser, libelleReinitialiser = 'Réinitialiser', onFermer, libelleFermer = 'Fermer', children }: BarreFiltresProps) {
  const actions = reinitialisable || onFermer !== undefined;
  return (
    <section className="carte rk-barre-filtres" aria-label={titre}>
      {(titre || compte !== undefined || actions) && (
        <div className="rk-barre-filtres-entete">
          {titre && <p className="rk-barre-filtres-titre">{titre}</p>}
          {compte !== undefined && (
            <p role="status" className="rk-barre-filtres-compte">
              {compte}
            </p>
          )}
          {actions && (
            <div className="rk-barre-filtres-actions">
              {reinitialisable && (
                <Bouton taille="petit" onClick={() => onReinitialiser?.()}>
                  {libelleReinitialiser}
                </Bouton>
              )}
              {onFermer !== undefined && (
                <Bouton taille="petit" onClick={() => onFermer()}>
                  {libelleFermer}
                </Bouton>
              )}
            </div>
          )}
        </div>
      )}
      <div className="rk-barre-filtres-corps">{children}</div>
    </section>
  );
}
