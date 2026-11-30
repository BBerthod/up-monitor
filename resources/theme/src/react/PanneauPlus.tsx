import { useId, type ReactNode } from 'react';
import { LienRadiank } from './lien';
import { IconeApp } from './Pictogramme';
import { classes, type EntreeNav } from './types';

export interface PanneauPlusProps {
  /** Les entrées que `BarreOnglets` ou `CoqueRadiank` émettent (`onPlus(reste)`). */
  entrees: readonly EntreeNav[];
  /** Nom accessible de la navigation du panneau ; la barre d'onglets garde « Navigation principale ». */
  libelleNavigation?: string | undefined;
  /** Annoncé après un badge critique sans `libelleBadge`. */
  libelleCritique?: string | undefined;
  /** Sous les liens : le compte de l'application (`BlocCompte` en `tactile`, par exemple). */
  children?: ReactNode;
}

/**
 * Contenu du panneau « Plus » du mobile (sous 1024 px) : les entrées qui ne tiennent pas dans `BarreOnglets`, rubriques en titres `.menu-rubrique`
 * et badges comme dans `MenuLateral`. La page courante porte `aria-current`. Le DS ne fournit pas le conteneur (feuille, ouverture, focus) : l'application le pose.
 */
export function PanneauPlus({ entrees, libelleNavigation = 'Plus', libelleCritique = 'critique', children }: PanneauPlusProps) {
  const idBase = useId().replaceAll(':', '');
  // Entrées sans rubrique d'abord, puis les rubriques dans l'ordre où elles apparaissent.
  const titres = [...new Set(entrees.flatMap((e) => (e.rubrique ? [e.rubrique] : [])))];
  const groupes = [
    { titre: null as string | null, id: `${idBase}-sans`, liens: entrees.filter((e) => !e.rubrique) },
    ...titres.map((titre, i) => ({ titre, id: `${idBase}-${String(i)}`, liens: entrees.filter((e) => e.rubrique === titre) })),
  ].filter((g) => g.liens.length > 0);
  const pied = children !== undefined && children !== null && children !== false;
  return (
    <div className="rk-panneau-plus">
      {groupes.length > 0 && (
        <nav aria-label={libelleNavigation}>
          {groupes.map((g) => (
            <div key={g.id} className="menu-groupe">
              {g.titre && (
                <p id={g.id} className="menu-rubrique rk-menu-groupe-titre">
                  {g.titre}
                </p>
              )}
              <ul className="rk-menu-liste" aria-labelledby={g.titre ? g.id : undefined}>
                {g.liens.map((e) => (
                  <li key={e.href}>
                    <LienRadiank href={e.href} className="menu-lien rk-menu-lien">
                      {e.icone && <IconeApp icone={e.icone} />}
                      <span className="rk-libelle">{e.libelle}</span>
                      {(e.badge ?? 0) > 0 ? (
                        <span className={classes('menu-compteur', e.critique && 'rk-critique')}>
                          {e.libelleBadge ? (
                            <>
                              <span aria-hidden="true">{e.badge}</span>
                              <span className="rk-sr">{e.libelleBadge}</span>
                            </>
                          ) : (
                            <>
                              {e.badge}
                              {e.critique && <span className="rk-sr">, {libelleCritique}</span>}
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
      )}
      {pied && <div className="rk-panneau-plus-pied">{children}</div>}
    </div>
  );
}
