import { useCallback, useContext, useEffect, useId, useState } from 'react';
import { ContexteLienRadiank, LienRadiank } from './lien';
import { SelecteurAppli } from './SelecteurAppli';
import { Marque } from './Marque';
import { BoutonRecherche } from './BoutonRecherche';
import { IconeApp, Pictogramme } from './Pictogramme';
import { type ApplicationCoque, classes, rendreContenu, type ContenuMenu, type EntreeNav, type ProduitRadiank } from './types';

type LibellesMenu = { menu: string; navigation: string; rechercher: string; accueil: string; critique: string };

const NOMS: Record<ProduitRadiank, string> = { radiank: 'Radiank', ecryn: 'Ecryn', up: 'Up', tascinx: 'Tascinx' };

export interface MenuLateralProps {
  applications?: readonly ApplicationCoque[] | undefined;
  libelleApplications?: string | undefined;
  libelleApplicationIndisponible?: string | undefined;
  onApplication?: ((id: string) => void) | undefined;
  produit: ProduitRadiank;
  entrees: readonly EntreeNav[];
  /** Ordre des rubriques ; par défaut, l'ordre d'apparition. Les entrées sans rubrique (ou hors liste) ouvrent la navigation sans titre. */
  rubriques?: readonly string[] | undefined;
  /** 64 px, icônes seules : le libellé reste le nom accessible. */
  replie?: boolean | undefined;
  etiquette?: string | undefined;
  hrefAccueil?: string | undefined;
  libelles?: Partial<LibellesMenu> | undefined;
  /** Rubriques titrées repliables (défaut) ; faux, elles restent des titres fixes. Sans effet quand le menu est replié en icônes. */
  rubriquesRepliables?: boolean | undefined;
  /**
   * Rubriques ouvertes tant que la personne n'en a basculé aucune : `toutes` (défaut) ou `courante`, celle de la page
   * courante seulement. Un premier clic mémorise l'état affiché, qui prime ensuite.
   */
  rubriquesOuvertes?: 'toutes' | 'courante' | undefined;
  /** Ne rend aucun déclencheur de recherche dans le menu (ni le champ par défaut, ni `recherche`) : la coque le place ailleurs. */
  sansRecherche?: boolean | undefined;
  /** Sélecteur d'espace, sous la marque. */
  espace?: ContenuMenu | undefined;
  /** Remplace le champ de recherche par défaut. */
  recherche?: ContenuMenu | undefined;
  /** Pied du menu : Réglages et bloc compte. */
  pied?: ContenuMenu | undefined;
  onRechercher?: ((declencheur: HTMLElement) => void) | undefined;
}

function lireStockage(cle: string): string[] | null {
  try {
    const valeur: unknown = JSON.parse(localStorage.getItem(cle) ?? 'null');
    return Array.isArray(valeur) ? valeur.filter((t): t is string => typeof t === 'string') : null;
  } catch {
    return null;
  }
}

function ecrireStockage(cle: string, titres: string[]): void {
  try {
    localStorage.setItem(cle, JSON.stringify(titres));
  } catch {
    /* stockage absent ou plein : le repli vaut pour la session */
  }
}

/**
 * Menu latéral (1024 px et plus), construit par données. Chaque rubrique titrée se replie (`rubriquesRepliables`, vrai par défaut) :
 * l'état est mémorisé dans `localStorage` (`rk:menu:rubriques:<produit>`), la rubrique qui contient la page courante reste ouverte
 * et un repli porte la somme des compteurs de ses entrées sur son titre. `rubriquesOuvertes="courante"` : tant que
 * rien n'est mémorisé, seule la rubrique de la page courante est ouverte.
 */
export function MenuLateral({ applications, libelleApplications, libelleApplicationIndisponible, onApplication, produit, entrees, rubriques, replie = false, etiquette, hrefAccueil = '/', libelles, rubriquesRepliables = true, rubriquesOuvertes = 'toutes', sansRecherche = false, espace, recherche, pied, onRechercher }: MenuLateralProps) {
  const idBase = useId().replaceAll(':', '');
  const lien = useContext(ContexteLienRadiank);
  const cleStockage = `rk:menu:rubriques:${produit}`;
  const textes: LibellesMenu = { menu: 'Menu latéral', navigation: 'Navigation principale', rechercher: 'Rechercher', accueil: `${NOMS[produit]}, accueil`, critique: 'critique', ...libelles };
  // Titres des rubriques repliées ; `null` tant que rien n'est mémorisé (`rubriquesOuvertes` décide). Lus après le
  // montage : le rendu serveur et le premier rendu client restent identiques.
  const [repliees, setRepliees] = useState<string[] | null>(null);
  // Pas de `useMemo` : `lien.actif` lit l'état du routeur, qui change sans que le contexte change.
  const groupes = (() => {
    const ordre = rubriques ?? [...new Set(entrees.flatMap((e) => (e.rubrique ? [e.rubrique] : [])))];
    const sans = entrees.filter((e) => !e.rubrique || !ordre.includes(e.rubrique));
    return [
      { titre: null as string | null, id: `${idBase}-sans`, liens: sans },
      ...ordre.map((titre, i) => ({ titre, id: `${idBase}-${String(i)}`, liens: entrees.filter((e) => e.rubrique === titre) })),
    ]
      .filter((g) => g.liens.length > 0)
      .map((g) => {
        const repliable = rubriquesRepliables && !replie && g.titre !== null;
        const actif = g.liens.some((e) => lien.actif?.(e.href) ?? false);
        const ouvert = !repliable || actif
          || (repliees === null ? rubriquesOuvertes !== 'courante' : !repliees.includes(g.titre as string));
        return {
          ...g,
          repliable,
          actif,
          ouvert,
          idListe: `${g.id}-liste`,
          // Compteur reporté sur le titre d'une rubrique repliée : somme des badges, critique si l'un l'est.
          total: ouvert ? 0 : g.liens.reduce((n, e) => n + (e.badge ?? 0), 0),
          critique: g.liens.some((e) => (e.badge ?? 0) > 0 && e.critique),
        };
      });
  })();

  useEffect(() => {
    setRepliees(lireStockage(cleStockage));
  }, [cleStockage]);

  // La rubrique de la page courante ne se masque pas : si elle était repliée, elle se rouvre (et le stockage suit).
  const titresActifs = groupes.filter((g) => g.repliable && g.actif).map((g) => g.titre as string).join('\u0000');
  useEffect(() => {
    const actifs = titresActifs === '' ? [] : titresActifs.split('\u0000');
    setRepliees((courant) => {
      if (courant === null) return courant;
      const reste = courant.filter((t) => !actifs.includes(t));
      if (reste.length === courant.length) return courant;
      ecrireStockage(cleStockage, reste);
      return reste;
    });
  }, [titresActifs, cleStockage, repliees]);

  // Premier clic sans mémoire : on part de l'état affiché.
  const fermees = groupes.filter((g) => g.repliable && !g.ouvert).map((g) => g.titre as string).join('\u0000');
  const basculer = useCallback(
    (titre: string, actif: boolean) => {
      if (actif) return;
      const base = repliees ?? (fermees === '' ? [] : fermees.split('\u0000'));
      const suivant = base.includes(titre) ? base.filter((t) => t !== titre) : [...base, titre];
      setRepliees(suivant);
      ecrireStockage(cleStockage, suivant);
    },
    [repliees, fermees, cleStockage],
  );
  return (
    <aside aria-label={textes.menu} className={classes('menu-lateral', 'rk-menu', replie && 'rk-menu-replie')}>
      {applications?.length ? <SelecteurAppli applications={applications} replie={replie} libelle={libelleApplications} libelleIndisponible={libelleApplicationIndisponible} onApplication={onApplication} /> : null}
      {!applications?.length && (
        <div className="menu-marque">
          <LienRadiank href={hrefAccueil} aria-label={textes.accueil}
            style={{ display: 'flex', alignItems: 'center', gap: 10, color: 'var(--texte)', textDecoration: 'none' }}>
            <Marque produit={produit} taille={30} />
            {!replie && <span className="menu-nom">{NOMS[produit]}</span>}
          </LienRadiank>
          {etiquette && !replie && <span className="menu-etiquette">{etiquette}</span>}
        </div>
      )}

      {espace !== undefined && rendreContenu(espace, replie)}

      {!sansRecherche &&
        (recherche !== undefined ? rendreContenu(recherche, replie) : <BoutonRecherche libelle={textes.rechercher} titre={replie ? textes.rechercher : undefined} onRechercher={onRechercher} />)}

      <div className="rk-menu-defilement">
        <nav aria-label={textes.navigation}>
          {groupes.map((g) => (
            <div key={g.id} className="menu-groupe">
              {g.titre && g.repliable ? (
                <button
                  id={g.id}
                  type="button"
                  className="menu-rubrique rk-menu-groupe-titre rk-menu-rubrique-bouton"
                  aria-expanded={g.ouvert}
                  aria-controls={g.idListe}
                  aria-disabled={g.actif ? 'true' : undefined}
                  onClick={() => basculer(g.titre as string, g.actif)}
                >
                  <span className="rk-menu-rubrique-texte">{g.titre}</span>
                  {g.total > 0 && (
                    <span className={classes('menu-compteur', g.critique && 'rk-critique')}>
                      <span className="menu-compteur-texte">{g.total}</span>
                      {g.critique && <span className="rk-sr">, {textes.critique}</span>}
                    </span>
                  )}
                  <span className="rk-menu-chevron" aria-hidden="true">
                    <Pictogramme nom="chevron" />
                  </span>
                </button>
              ) : (
                g.titre && (
                  <p id={g.id} className="menu-rubrique rk-menu-groupe-titre">
                    {g.titre}
                  </p>
                )
              )}
              <ul id={g.repliable ? g.idListe : undefined} className="rk-menu-liste" aria-labelledby={g.titre ? g.id : undefined} hidden={!g.ouvert}>
                {g.liens.map((e) => (
                  <li key={e.href}>
                    <LienRadiank href={e.href} className="menu-lien rk-menu-lien" title={replie ? e.libelle : undefined}>
                      {e.icone && <IconeApp icone={e.icone} />}
                      <span className="rk-libelle">{e.libelle}</span>
                      {(e.badge ?? 0) > 0 ? (
                        <span className={classes('menu-compteur', e.critique && 'rk-critique')}>
                          {e.libelleBadge ? (
                            <>
                              <span className="menu-compteur-texte" aria-hidden="true">{e.badge}</span>
                              <span className="rk-sr">{e.libelleBadge}</span>
                            </>
                          ) : (
                            <>
                              <span className="menu-compteur-texte">{e.badge}</span>
                              {e.critique && <span className="rk-sr">, {textes.critique}</span>}
                            </>
                          )}
                        </span>
                      ) : null}
                    </LienRadiank>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>
      </div>

      <div className="menu-pied">{pied !== undefined && rendreContenu(pied, replie)}</div>
    </aside>
  );
}
