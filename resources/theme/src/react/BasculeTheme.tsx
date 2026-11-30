import { Pictogramme } from './Pictogramme';
import { classes } from './types';

export interface BasculeThemeProps {
  /** Thème sombre actif (voir `useThemeRadiank`). */
  sombre: boolean;
  onBasculer: () => void;
  libelle?: string | undefined;
  tactile?: boolean | undefined;
}

/** Interrupteur « mode sombre » : toute la ligne est la cible, le rond n'est qu'un repère visuel. Sert tel quel dans le bloc compte (`.compte-ligne`). */
export function BasculeTheme({ sombre, onBasculer, libelle = 'Mode sombre', tactile = false }: BasculeThemeProps) {
  return (
    <button type="button" role="switch" className={classes('compte-ligne', 'rk-bascule', tactile && 'rk-tactile')} aria-checked={sombre} onClick={onBasculer}>
      <Pictogramme nom="lune" />
      <span>{libelle}</span>
      <span className="interrupteur" aria-checked={sombre} aria-hidden="true" />
    </button>
  );
}
