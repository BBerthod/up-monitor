import { useId, type ComponentPropsWithoutRef } from 'react';
import { classes, type ChampProps } from './types';
export type InterrupteurProps = Omit<ChampProps, 'erreur' | 'facultatif' | 'libelleFacultatif'> & Omit<ComponentPropsWithoutRef<'input'>, 'type' | 'checked' | 'defaultChecked'> & { valeur?: boolean; onValeur?: (valeur: boolean) => void; libelleMasque?: boolean };
export function Interrupteur({ libelle, aide, desactive, disabled, libelleMasque, valeur = false, onValeur, id: fourni, className, onChange, ...reste }: InterrupteurProps) {
  const genere = useId();
  const id = fourni ?? `choix-${genere}`;
  const description = [reste['aria-describedby'], aide && `${id}-aide`].filter(Boolean).join(' ') || undefined;
  return <div className="rk-champ">
    <label className="rk-choix" htmlFor={id}><input {...reste} id={id} type="checkbox" role="switch" className={classes('rk-interrupteur', className)} checked={valeur} disabled={desactive || disabled} aria-describedby={description} onChange={e => { onValeur?.(e.target.checked); onChange?.(e); }} /><span className={libelleMasque ? 'rk-sr' : undefined}>{libelle}</span></label>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
  </div>;
}
