import { useId, type ComponentPropsWithoutRef } from 'react';
import { classes, type ChampProps, type OptionFormulaire } from './types';
export type GroupeRadioProps = ChampProps & Omit<ComponentPropsWithoutRef<'fieldset'>, 'disabled'> & { options: readonly OptionFormulaire[]; valeur?: string; onValeur?: (valeur: string) => void; name?: string };
export function GroupeRadio({ libelle, aide, erreur, facultatif, libelleFacultatif = '(facultatif)', desactive, options, valeur = '', onValeur, name, className, ...reste }: GroupeRadioProps) {
  const id = `radio-${useId()}`;
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  return <fieldset {...reste} className={classes('rk-champ', 'rk-ensemble', className)} disabled={desactive} aria-describedby={description} aria-invalid={erreur ? true : undefined}>
    <legend>{libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}</legend>
    {options.map(o => <label key={o.valeur} className="rk-choix"><input className="rk-radio" type="radio" name={name ?? id} value={o.valeur} checked={valeur === o.valeur} disabled={o.desactive} onChange={() => onValeur?.(o.valeur)} /><span>{o.libelle}</span></label>)}
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur">{erreur}</p>}
  </fieldset>;
}
