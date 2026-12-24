import { FilAriane } from './FilAriane';
import type { ReactNode } from 'react';
import { IconeApp } from './Pictogramme';
import { type EtapeFil, classes } from './types';

export interface EnTeteProps {
  fil?: readonly EtapeFil[] | undefined;
  libelleFilAriane?: string | undefined;
  titre: string;
  rubrique?: string | undefined;
  icone?: ReactNode | undefined;
  sousTitre?: string | undefined;
  /** Emplacement historique centré (420 px au plus). */
  centre?: ReactNode | undefined;
  /** Actions de niveau page, alignées à droite. */
  actions?: ReactNode | undefined;
  recherche?: ReactNode | undefined;
  notifications?: ReactNode | undefined;
  panneauBascule?: ReactNode | undefined;
  compte?: ReactNode | undefined;
}

/** En-tête de page d'ordinateur (1024 px et plus ; en dessous c'est `EnTeteMobile`). Porte l'unique `h1` de la page. */
export function EnTete({
  fil, libelleFilAriane, titre, rubrique, icone, sousTitre, centre, actions,
  recherche, notifications, panneauBascule, compte,
}: EnTeteProps) {
  const avecRecherche = recherche !== undefined && recherche !== null && recherche !== false;
  const avecCentre = centre !== undefined && centre !== null && centre !== false;
  return (
    <div className="rk-entete">
      <header className={classes(
        'entete-page', avecRecherche && 'entete-page-recherche', avecCentre && !avecRecherche && 'entete-page-centre',
      )}>
        {fil?.length ? <FilAriane fil={fil} titre={titre} libelle={libelleFilAriane} /> : <div className="entete-gauche">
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
        </div>}
        {avecRecherche && <div className="entete-recherche">{recherche}</div>}
        {avecCentre && !avecRecherche && <div className="entete-centre">{centre}</div>}
        <div className="entete-actions">
          {actions}
          {notifications}
          {panneauBascule}
          {compte}
        </div>
      </header>
    </div>
  );
}
