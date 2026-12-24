import { useId, useEffect, useRef, type ComponentPropsWithoutRef } from 'react';
import { classes, type ChampProps } from './types';
export type CaseACocherProps = Omit<ChampProps, 'erreur' | 'facultatif' | 'libelleFacultatif'> & Omit<ComponentPropsWithoutRef<'input'>, 'type' | 'checked' | 'defaultChecked' | 'disabled'> & { valeur?: boolean; onValeur?: (valeur: boolean) => void; indetermine?: boolean };
export function CaseACocher({ libelle, aide, desactive, valeur = false, onValeur, indetermine, id: fourni, className, onChange, ...reste }: CaseACocherProps) {
  const genere = useId();
  const id = fourni ?? `choix-${genere}`;
  const controle = useRef<HTMLInputElement>(null);
  useEffect(() => { if (controle.current) controle.current.indeterminate = indetermine ?? false; }, [indetermine]);
  const description = [reste['aria-describedby'], aide && `${id}-aide`].filter(Boolean).join(' ') || undefined;
  return <div className="rk-champ">
    <label className="rk-choix" htmlFor={id}><input {...reste} ref={controle} id={id} type="checkbox"  className={classes('rk-case', className)} checked={valeur} disabled={desactive} aria-describedby={description} onChange={e => { onValeur?.(e.target.checked); onChange?.(e); }} /><span>{libelle}</span></label>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
  </div>;
}
