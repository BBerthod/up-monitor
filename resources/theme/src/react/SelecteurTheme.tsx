import type { KeyboardEvent } from 'react';
import { navigationItinerante } from '../charte/clavier';
import type { ChoixTheme } from './theme';
import { classes } from './types';

export interface SelecteurThemeProps {
  /** Choix courant (voir `useThemeRadiank`). */
  choix: ChoixTheme;
  onChoix: (choix: ChoixTheme) => void;
  /** Nom du groupe, « Apparence » par défaut. */
  libelle?: string | undefined;
  libelles?: { clair?: string | undefined; sombre?: string | undefined; systeme?: string | undefined } | undefined;
  tactile?: boolean | undefined;
  /** Pleine largeur du conteneur, au lieu de la largeur du contenu. Dans `FeuillePlus` et `CompteAPlat`, le cadre est déjà pleine largeur. */
  bloc?: boolean | undefined;
}

const CHOIX: ChoixTheme[] = ['clair', 'sombre', 'systeme'];
// Dans un groupe de segments, bas et haut valent droite et gauche : la grille de `navigationItinerante` sauterait d'une ligne entière.
const EQUIVALENTS: Record<string, string> = { ArrowDown: 'ArrowRight', ArrowUp: 'ArrowLeft' };

/** Choix du thème à trois états (clair, sombre, système), en groupe radio à tabindex itinérant. */
export function SelecteurTheme({ choix, onChoix, libelle = 'Apparence', libelles, tactile = false, bloc = false }: SelecteurThemeProps) {
  const textes: Record<ChoixTheme, string> = { clair: libelles?.clair ?? 'Clair', sombre: libelles?.sombre ?? 'Sombre', systeme: libelles?.systeme ?? 'Système' };
  function naviguer(e: KeyboardEvent<HTMLDivElement>): void {
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    const cible = navigationItinerante({ touche: EQUIVALENTS[e.key] ?? e.key, indice: CHOIX.indexOf(choix), nombre: CHOIX.length, orientation: 'horizontale' });
    if (cible === null) return;
    e.preventDefault();
    onChoix(CHOIX[cible] as ChoixTheme);
    e.currentTarget.querySelectorAll('button')[cible]?.focus();
  }
  return (
    <div role="radiogroup" aria-label={libelle} className={classes('compte-segments', 'rk-selecteur-theme', tactile && 'rk-tactile', bloc && 'rk-selecteur-theme-bloc')} onKeyDown={naviguer}>
      {CHOIX.map((c) => (
        <button key={c} type="button" role="radio" aria-checked={choix === c} tabIndex={choix === c ? 0 : -1} onClick={() => onChoix(c)}>{textes[c]}</button>
      ))}
    </div>
  );
}
