import type { ComponentPropsWithoutRef } from 'react';
import { classes } from './types';
export type EtiquetteProps = ComponentPropsWithoutRef<'span'> & {
  ton?: 'succes' | 'alerte' | 'danger' | 'info' | 'neutre' | 'attenue'; point?: boolean;
};
export function Etiquette({ ton = 'neutre', point = false, children, className, ...reste }: EtiquetteProps) {
  return <span {...reste} className={classes('rk-etiquette', `rk-etiquette-${ton}`, className)}>{point && <span className="rk-etiquette-point" aria-hidden="true" />}<span className="rk-etiquette-texte">{children}</span></span>;
}
