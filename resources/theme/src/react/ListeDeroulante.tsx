import { useId, useRef, type ComponentPropsWithoutRef } from 'react';
import { Pictogramme } from './Pictogramme';
import { classes, type ChampProps, type TailleChamp, type OptionFormulaire } from './types';
export type ListeDeroulanteProps = ChampProps & { taille?: TailleChamp | undefined } & Omit<ComponentPropsWithoutRef<'select'>, 'value' | 'defaultValue'> & { valeur?: string; onValeur?: (valeur: string) => void; options: readonly OptionFormulaire[];
  /** Première option vide, désactivée et masquée, choisie tant que la valeur est vide. */
  indication?: string | undefined;
  /** Bouton « Effacer » : visible quand une valeur est choisie, il appelle `onValeur('')`. */
  effacable?: boolean | undefined;
  /** Nom accessible du bouton « Effacer », construit depuis le libellé du champ (« Effacer {libelle} » par défaut). */
  libelleEffacer?: ((libelle: string) => string) | undefined;
};
export function ListeDeroulante({ libelle, taille = 'm', aide, erreur, facultatif, libelleFacultatif = '(facultatif)', libelleEffacer = (l) => `Effacer ${l}`, desactive, disabled, valeur = '', onValeur, options, indication, effacable, id: fourni, className, onChange, ...reste }: ListeDeroulanteProps) {
  const genere = useId();
  const select = useRef<HTMLSelectElement>(null);
  const id = fourni ?? `champ-${genere}`;
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  const controle = { ...reste, id, value: valeur, disabled: desactive || disabled, className: classes('rk-saisie', taille === 's' && 'rk-saisie-s', effacable && 'rk-saisie-effacable', className), 'aria-describedby': description, 'aria-invalid': erreur ? true : undefined };
  return <div className="rk-champ">
    <label htmlFor={id} className="rk-champ-libelle">{libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}</label>
    <div className="rk-saisie-selection">
      <select {...controle} ref={select} onChange={(e) => { onValeur?.(e.target.value); onChange?.(e); }}>
        {indication && <option value="" disabled hidden>{indication}</option>}
        {options.map(o => <option key={o.valeur} value={o.valeur} disabled={o.desactive}>{o.libelle}</option>)}
      </select>
      {effacable && valeur !== '' && !controle.disabled && <button type="button" className="rk-saisie-effacer" aria-label={libelleEffacer(libelle)} onClick={() => { onValeur?.(''); select.current?.focus(); }}><Pictogramme nom="fermer" /></button>}
    </div>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur">{erreur}</p>}
  </div>;
}
