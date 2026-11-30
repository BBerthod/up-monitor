import type { ReactNode } from 'react';
import { IconeApp } from './Pictogramme';
import { classes } from './types';

export interface EnTeteProps {
  titre: string;
  rubrique?: string | undefined;
  icone?: ReactNode | undefined;
  sousTitre?: string | undefined;
  /** Entre le titre et les actions, centré dans l'en-tête (420 px au plus) : la coque y place la recherche. */
  centre?: ReactNode | undefined;
  /** Actions de niveau page, alignées à droite. */
  actions?: ReactNode | undefined;
}

/** En-tête de page d'ordinateur (1024 px et plus ; en dessous c'est `EnTeteMobile`). Porte l'unique `h1` de la page. */
export function EnTete({ titre, rubrique, icone, sousTitre, centre, actions }: EnTeteProps) {
  const avecCentre = centre !== undefined && centre !== null && centre !== false;
  return (
    <div className="rk-entete">
      <header className={classes('entete-page', avecCentre && 'entete-page-centre')}>
        <div className="entete-gauche">
          {icone && (
            <span className="entete-tuile" aria-hidden="true">
              <IconeApp icone={icone} />
            </span>
          )}
          <div className="entete-texte">
            {rubrique && (
              <p className="entete-rubrique" style={{ margin: 0 }} data-rubrique>
                {rubrique}
              </p>
            )}
            <div className="entete-ligne">
              <h1 className="rk-ellipse">{titre}</h1>
              {sousTitre && <span className="entete-sous">{sousTitre}</span>}
            </div>
          </div>
        </div>
        {avecCentre && <div className="entete-centre">{centre}</div>}
        <div className="entete-actions">{actions}</div>
      </header>
    </div>
  );
}
