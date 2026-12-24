import { createContext, type ReactNode } from 'react';
import { Marque } from './Marque';
import type { ProduitRadiank } from './types';

/** Vrai sous `CoqueHorsApplication` : le `h1` de la page est alors celui de la coque, `PageErreur` n'en rend pas un second. */
export const ContexteHorsApplication = createContext(false);

export interface CoqueHorsApplicationProps {
  /** Nom du produit affiché sous la tuile. */
  produit: string;
  /** Le `h1` de la page. */
  titre: string;
  sousTitre?: string | undefined;
  largeur?: 'normale' | 'large' | undefined;
  /** Produit dont la tuile de marque est dessinée par défaut. Sans lui ni nœud `marque`, aucune tuile. */
  tuile?: ProduitRadiank | 'radiank' | undefined;
  /** Remplace la tuile de marque. */
  marque?: ReactNode;
  /** Fond fourni par l'application, derrière le contenu. Absent par défaut : le fond est uni. */
  fond?: ReactNode;
  /** Pied sur fond plein : liens légaux, bascule de thème. Absent sans contenu. */
  pied?: ReactNode;
  children?: ReactNode;
}

/**
 * Coque d'une page hors application (voir `docs/pages.md`) : fond uni, colonne centrée, tuile de marque de 56 px et nom du produit,
 * puis une carte portant le `h1`, le sous-titre et le contenu. `largeur="large"` porte la carte de 400 à 560 px.
 */
export function CoqueHorsApplication({ produit, titre, sousTitre, largeur = 'normale', tuile, marque, fond, pied, children }: CoqueHorsApplicationProps) {
  const tuileDefaut = tuile ? <Marque produit={tuile} taille={56} /> : null;
  const aFond = fond !== undefined && fond !== null && fond !== false;
  const aPied = pied !== undefined && pied !== null && pied !== false;
  return (
    <ContexteHorsApplication.Provider value={true}>
      <div className="rk-hors-app">
        {aFond && <div className="rk-fond" aria-hidden="true">{fond}</div>}
        <main className="rk-hors-app-principal">
          <div className="rk-hors-app-marque">
            {marque === undefined ? tuileDefaut : marque}
            <p className="rk-hors-app-produit">{produit}</p>
          </div>
          <div className="carte rk-hors-app-carte" data-largeur={largeur}>
            <h1 className="rk-hors-app-titre">{titre}</h1>
            {sousTitre && <p className="rk-hors-app-sous-titre">{sousTitre}</p>}
            <div className="rk-hors-app-contenu">{children}</div>
          </div>
        </main>
        {aPied && <footer className="rk-hors-app-pied">{pied}</footer>}
      </div>
    </ContexteHorsApplication.Provider>
  );
}
