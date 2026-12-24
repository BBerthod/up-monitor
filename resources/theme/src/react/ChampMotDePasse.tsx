import { useId, useState, type ComponentPropsWithoutRef } from 'react';
import { classes, type ChampProps } from './types';

export type ChampMotDePasseProps = ChampProps & Omit<ComponentPropsWithoutRef<'input'>, 'value' | 'defaultValue' | 'disabled' | 'type'> & {
  valeur?: string;
  onValeur?: (valeur: string) => void;
  /** Nom accessible du bouton, fixe (« Afficher le mot de passe » par défaut) : `aria-pressed` porte l'état. */
  libelleAfficher?: string;
  /** Texte visible quand le mot de passe est masqué (« Afficher » par défaut). */
  texteAfficher?: string;
  /** Texte visible quand le mot de passe est lisible (« Masquer » par défaut). */
  texteMasquer?: string;
};

/**
 * Champ de mot de passe : le balisage et les classes de `ChampTexte`, plus un bouton afficher/masquer (`aria-pressed`) dans le champ.
 * `autoComplete` va sur la saisie (`current-password` pour une connexion, `new-password` pour une création ou une réinitialisation).
 */
export function ChampMotDePasse({ libelle, aide, erreur, facultatif, libelleFacultatif = '(facultatif)', desactive, valeur = '', onValeur, libelleAfficher = 'Afficher le mot de passe', texteAfficher = 'Afficher', texteMasquer = 'Masquer', id: fourni, className, onChange, ...reste }: ChampMotDePasseProps) {
  const genere = useId();
  const id = fourni ?? `champ-${genere}`;
  const [visible, setVisible] = useState(false);
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  return <div className="rk-champ">
    <label htmlFor={id} className="rk-champ-libelle">{libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}</label>
    <div className="rk-saisie-groupe rk-mot-de-passe">
      <input autoCapitalize="off" spellCheck={false} {...reste} id={id} type={visible ? 'text' : 'password'} value={valeur} disabled={desactive} className={classes('rk-saisie', className)} aria-describedby={description} aria-invalid={erreur ? true : undefined} onChange={(e) => { onValeur?.(e.target.value); onChange?.(e); }} />
      <button type="button" className="rk-mot-de-passe-bascule" aria-label={libelleAfficher} aria-pressed={visible} aria-controls={id} disabled={desactive} onClick={() => setVisible((v) => !v)}><span aria-hidden="true">{visible ? texteMasquer : texteAfficher}</span></button>
    </div>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur" role="alert">{erreur}</p>}
  </div>;
}
