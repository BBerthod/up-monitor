import { useId } from 'react';
import type { ComponentPropsWithoutRef, ReactNode, MouseEvent, HTMLAttributes } from 'react';
import { LienRadiank } from './lien';
import { classes, type VarianteBouton, type TailleBouton } from './types';
export type BoutonProps = Omit<HTMLAttributes<HTMLElement>, 'onClick'> & Pick<ComponentPropsWithoutRef<'button'>, 'type' | 'name' | 'value' | 'form' | 'formAction' | 'formMethod' | 'disabled'> & Pick<ComponentPropsWithoutRef<'a'>, 'target' | 'rel' | 'download'> & {
  variante?: VarianteBouton; taille?: TailleBouton; href?: string; charge?: boolean; desactive?: boolean; bloc?: boolean; presse?: boolean;
  iconeAvant?: ReactNode; iconeApres?: ReactNode; onClick?: (e: MouseEvent<HTMLElement>) => void;
};
export function Bouton({ variante = 'secondaire', taille = 'moyen', type = 'button', href, charge, desactive, disabled, bloc, presse, iconeAvant, iconeApres, children, className, onClick, onClickCapture, ...reste }: BoutonProps) {
  const contenuId = useId();
  const inactif = desactive || disabled;
  const bloque = charge || inactif;
  const attributs = { ...reste, 'aria-labelledby': reste['aria-labelledby'] ?? (charge && !reste['aria-label'] ? contenuId : undefined), className: classes('rk-bouton', `rk-bouton-${variante}`, `rk-bouton-${taille}`, bloc && 'rk-bouton-bloc', className), 'aria-pressed': presse, 'aria-busy': charge || undefined, 'aria-disabled': bloque || undefined,
    onClickCapture: (e: MouseEvent<HTMLElement>) => { if (bloque) { e.preventDefault(); e.stopPropagation(); } else onClickCapture?.(e); },
    onClick: (e: MouseEvent<HTMLElement>) => { if (bloque) { e.preventDefault(); e.stopPropagation(); } else onClick?.(e); } };
  const contenu = <span className="rk-bouton-contenu" id={contenuId}>{iconeAvant && <span className="rk-icone" aria-hidden="true">{iconeAvant}</span>}{children}{iconeApres && <span className="rk-icone" aria-hidden="true">{iconeApres}</span>}</span>;
  return href ? <LienRadiank {...attributs} href={href} tabIndex={bloque ? -1 : reste.tabIndex}>{contenu}</LienRadiank> : <button {...attributs} type={type} disabled={bloque}>{contenu}</button>;
}
