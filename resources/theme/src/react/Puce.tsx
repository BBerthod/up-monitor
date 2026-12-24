import type { ComponentPropsWithoutRef } from 'react';
import { classes } from './types';
export type PuceProps = Omit<ComponentPropsWithoutRef<'button'>, 'aria-pressed' | 'disabled' | 'type'> & {
  presse: boolean; compte?: number; desactive?: boolean;
};
export function Puce({ presse, compte, desactive, children, className, onClick, ...reste }: PuceProps) {
  return <button {...reste} type="button" className={classes('rk-puce', className)} aria-pressed={presse} disabled={desactive} onClick={e => { if (!desactive) onClick?.(e); }}>{children}{compte !== undefined && <span className="rk-puce-compte">{compte}</span>}</button>;
}
