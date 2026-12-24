import { useContext } from 'react';
import { ContexteLienRadiank, LienRadiank } from './lien';
import { IconeApp, Pictogramme } from './Pictogramme';
import { type ActionFlottante, classes, type EntreeNav } from './types';

/** Quatre onglets au plus, plus « Plus » : cinq entrées de 56 px lisibles à 412 px. Le reste de la navigation s'ouvre depuis `onPlus`. */
export const NB_ONGLETS_VISIBLES = 4;

export interface BarreOngletsProps {
  actionFlottante?: ActionFlottante | undefined;
  onActionFlottante?: ((declencheur: HTMLElement) => void) | undefined;
  entrees: readonly EntreeNav[];
  libellePlus?: string | undefined;
  libelleNavigation?: string | undefined;
  plusOuvert?: boolean | undefined;
  /** Réglages ou compte sont la page courante : « Plus » porte `aria-current`. */
  plusActif?: boolean | undefined;
  /** Identifiant du menu que « Plus » ouvre (`aria-controls`). */
  plusControle?: string | undefined;
  /** Reçoit les entrées qui ne tiennent pas dans la barre ; l'application ouvre son menu. */
  onPlus: (reste: EntreeNav[]) => void;
}

/** Barre d'onglets du mobile (sous 1024 px). « Plus » porte `aria-current` quand une entrée reléguée est la page courante, ou quand `plusActif` le dit. */
export function BarreOnglets({ actionFlottante, onActionFlottante, entrees, libellePlus = 'Plus', libelleNavigation = 'Navigation mobile', plusOuvert = false, plusActif = false, plusControle, onPlus }: BarreOngletsProps) {
  const { actif } = useContext(ContexteLienRadiank);
  const visibles = entrees.slice(0, NB_ONGLETS_VISIBLES);
  const reste = entrees.slice(NB_ONGLETS_VISIBLES);
  const plusCourant = plusActif || reste.some((e) => actif?.(e.href) ?? false);
  const iconeAction = actionFlottante?.icone ? <IconeApp icone={actionFlottante.icone} /> : <Pictogramme nom="ajouter" />;
  return (
    <>
      {actionFlottante?.libelle.trim() && (actionFlottante.href !== undefined
        ? <LienRadiank className="rk-fab rk-bouton rk-bouton-sombre" href={actionFlottante.href}
            actif={false} aria-label={actionFlottante.libelle}
            onClick={(e) => onActionFlottante?.(e.currentTarget)}>{iconeAction}</LienRadiank>
        : <button className="rk-fab rk-bouton rk-bouton-sombre" type="button" aria-label={actionFlottante.libelle}
            onClick={(e) => onActionFlottante?.(e.currentTarget)}>{iconeAction}</button>)}
      <nav aria-label={libelleNavigation} className="barre-onglets rk-barre">
        {visibles.map((e) => (
          <LienRadiank key={e.href} href={e.href} className="onglet">
            <span className="rk-onglet-icone">
              {e.icone && <IconeApp icone={e.icone} />}
              {e.badge !== undefined && e.badge > 0 && (
                <span className={classes('rk-pastille', e.critique && 'rk-critique')}>
                  {e.libelleBadge ? (
                    <>
                      <span aria-hidden="true">{e.badge}</span>
                      <span className="rk-sr">{e.libelleBadge}</span>
                    </>
                  ) : (
                    e.badge
                  )}
                </span>
              )}
            </span>
            <span className="rk-libelle">{e.libelle}</span>
          </LienRadiank>
        ))}
        <button type="button" className="onglet" aria-current={plusCourant ? 'page' : undefined}
          aria-expanded={plusOuvert} aria-controls={plusControle} onClick={() => onPlus(reste)}>
          <Pictogramme nom="plus" />
          <span className="rk-libelle">{libellePlus}</span>
        </button>
      </nav>
    </>
  );
}
