import type { ComponentPropsWithoutRef } from 'react';
import { ICONES, type NomIcone } from '../charte/icones';
import type { TailleIcone } from '../charte/jetons';
import { classes } from './types';

export type IconeProps = Omit<ComponentPropsWithoutRef<'svg'>, 'children' | 'dangerouslySetInnerHTML'> & {
  nom: NomIcone; taille?: TailleIcone;
  /** Sans libellé l'icône est décorative ; avec libellé elle devient une image nommée. */
  libelle?: string;
};

/** Icône du catalogue `ICONES` (trait de 2, `currentColor`). */
export function Icone({ nom, taille = 'md', libelle, className, ...reste }: IconeProps) {
  return (
    <svg
      viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" focusable="false"
      {...reste}
      className={classes('rk-icone', `rk-icone-${taille}`, className)}
      role={libelle ? 'img' : undefined}
      aria-label={libelle || undefined}
      aria-hidden={libelle ? undefined : true}
      dangerouslySetInnerHTML={{ __html: (ICONES as Record<string, string>)[nom] ?? '' }}
    />
  );
}
