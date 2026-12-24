import type { CSSProperties } from 'react';
import type { FormeSquelette } from './types';

export interface SqueletteProps {
  /** `texte` (une ligne, ou `lignes` lignes dont la dernière fait 60 %), `bloc` (par défaut) ou `rond` (`largeur` seule donne un disque). */
  forme?: FormeSquelette | undefined;
  /** Une valeur numérique vaut des pixels. */
  largeur?: string | number | undefined;
  hauteur?: string | number | undefined;
  lignes?: number | undefined;
}

const taille = (v: string | number | undefined): string | undefined => (typeof v === 'number' ? `${String(v)}px` : v);
const variables = (largeur: string | undefined, hauteur: string | undefined): CSSProperties =>
  ({ '--rk-squelette-largeur': largeur, '--rk-squelette-hauteur': hauteur }) as CSSProperties;

/** Bloc de chargement, masqué aux lecteurs d'écran : l'appelant porte `aria-busy` sur la zone qui charge. */
export function Squelette({ forme = 'bloc', largeur, hauteur, lignes = 1 }: SqueletteProps) {
  if (forme === 'texte' && lignes > 1) {
    return (
      <span className="rk-squelette-lignes" aria-hidden="true" style={variables(taille(largeur), undefined)}>
        {Array.from({ length: lignes }, (_, n) => (
          <span key={n} className="rk-squelette rk-squelette-texte" style={variables(undefined, taille(hauteur))} />
        ))}
      </span>
    );
  }
  return <span className={`rk-squelette rk-squelette-${forme}`} aria-hidden="true" style={variables(taille(largeur), taille(hauteur))} />;
}
