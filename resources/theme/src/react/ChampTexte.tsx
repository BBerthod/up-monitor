import { useId, type ComponentPropsWithoutRef } from 'react';
import { classes, type ChampProps, type TailleChamp } from './types';
export type ChampTexteProps = ChampProps & { taille?: TailleChamp | undefined } & Omit<ComponentPropsWithoutRef<'input'> & ComponentPropsWithoutRef<'textarea'>, 'value' | 'defaultValue'> & { valeur?: string; onValeur?: (valeur: string) => void; multiligne?: boolean; prefixe?: string; suffixe?: string; };
export function ChampTexte({ libelle, taille = 'm', aide, erreur, facultatif, libelleFacultatif = '(facultatif)', desactive, disabled, valeur = '', onValeur, multiligne, prefixe, suffixe, type = 'text', id: fourni, className, onChange, ...reste }: ChampTexteProps) {
  const genere = useId();
  const id = fourni ?? `champ-${genere}`;
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  const controle = { ...reste, id, value: valeur, disabled: desactive || disabled, className: classes('rk-saisie', taille === 's' && 'rk-saisie-s', className), 'aria-describedby': description, 'aria-invalid': erreur ? true : undefined };
  return <div className="rk-champ">
    <label htmlFor={id} className="rk-champ-libelle">{libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}</label>
    <div className="rk-saisie-groupe">{prefixe && <span className="rk-saisie-prefixe">{prefixe}</span>}{multiligne ? <textarea {...controle} onChange={(e) => { onValeur?.(e.target.value); onChange?.(e); }} /> : <input {...controle} type={type} onChange={(e) => { onValeur?.(e.target.value); onChange?.(e); }} />}{suffixe && <span className="rk-saisie-suffixe">{suffixe}</span>}</div>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur">{erreur}</p>}
  </div>;
}
