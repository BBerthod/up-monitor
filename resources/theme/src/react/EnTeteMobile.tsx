import { FilAriane } from './FilAriane';
import type { ReactNode } from 'react';
import { LienRadiank } from './lien';
import { Marque } from './Marque';
import { Pictogramme } from './Pictogramme';
import type { EtapeFil, ProduitRadiank } from './types';

export interface EnTeteMobileProps {
  fil?: readonly EtapeFil[] | undefined;
  libelleFilAriane?: string | undefined;
  titre: string;
  rubrique?: string | undefined;
  produit?: ProduitRadiank | undefined;
  hrefAccueil?: string | undefined;
  libelleAccueil?: string | undefined;
  libelleRechercher?: string | undefined;
  onRechercher?: ((declencheur: HTMLElement) => void) | undefined;
  actions?: ReactNode | undefined;
  recherche?: ReactNode | undefined;
  panneauBascule?: ReactNode | undefined;
  /** Indicateur de notifications, après la loupe et avant la photo. */
  notifications?: ReactNode | undefined;
  /** Photo du compte (un bouton qui ouvre « Plus » ou le compte), après la loupe. */
  photo?: ReactNode | undefined;
}

/** En-tête compact de 60 px sous 1024 px : marque, rubrique et titre, actions, loupe, notifications, photo. Porte l'unique `h1` de la page. */
export function EnTeteMobile({
  fil, libelleFilAriane, titre, rubrique, produit = 'ecryn', hrefAccueil = '/', libelleAccueil = 'Accueil',
  libelleRechercher = 'Rechercher', onRechercher, actions, recherche, notifications, panneauBascule, photo,
}: EnTeteMobileProps) {
  return (
    <div className="rk-entete-mobile">
      <header className="entete-page entete-page-compacte">
        <LienRadiank href={hrefAccueil} className="rk-marque-lien" aria-label={libelleAccueil}>
          <Marque produit={produit} taille={28} />
        </LienRadiank>
        {fil?.length ? <FilAriane fil={fil} titre={titre} libelle={libelleFilAriane} /> : <div className="entete-texte">
          {rubrique && (
            <p className="entete-rubrique" style={{ margin: 0 }} data-rubrique>
              {rubrique}
            </p>
          )}
          <h1 className="entete-titre rk-ellipse">{titre}</h1>
        </div>}
        <div className="entete-actions">
          {actions}
          {recherche !== undefined ? recherche : (
            <button type="button" className="rk-bouton-icone" aria-label={libelleRechercher}
              aria-keyshortcuts="Meta+K Control+K" onClick={(e) => onRechercher?.(e.currentTarget)}>
              <Pictogramme nom="recherche" />
            </button>
          )}
          {notifications}
          {panneauBascule}
          {photo}
        </div>
      </header>
    </div>
  );
}
