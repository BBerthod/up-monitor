import { useId, useRef, type ComponentPropsWithoutRef, type KeyboardEvent, type MouseEvent } from 'react';
import { Pictogramme } from './Pictogramme';
import { classes, type ChampProps, type TailleChamp, type OptionFormulaire } from './types';
export type ListeDeroulanteProps = ChampProps & { taille?: TailleChamp | undefined } & Omit<ComponentPropsWithoutRef<'select'>, 'value' | 'defaultValue'> & { valeur?: string; onValeur?: (valeur: string) => void; options: readonly OptionFormulaire[];
  /** Première option vide, désactivée et masquée, choisie tant que la valeur est vide. */
  indication?: string | undefined;
  /** Bouton « Effacer » : visible quand une valeur est choisie, il appelle `onValeur('')`. */
  effacable?: boolean | undefined;
  /** Nom accessible du bouton « Effacer », construit depuis le libellé du champ (« Effacer {libelle} » par défaut). */
  libelleEffacer?: ((libelle: string) => string) | undefined;
  /** Lecture seule : la valeur reste visible, focusable et envoyée avec le formulaire, mais la liste ne s'ouvre pas. */
  lectureSeule?: boolean | undefined;
  /** Libellé dans le contrôle, devant la valeur (« Statut : Tous »), pour un filtre. Il reste le nom accessible. */
  libelleIntegre?: boolean | undefined;
};
export function ListeDeroulante({
  libelle, taille = 'm', aide, erreur, facultatif, libelleFacultatif = '(facultatif)',
  libelleEffacer = (l) => `Effacer ${l}`, desactive, disabled, valeur = '', onValeur, options, indication, effacable,
  lectureSeule, libelleIntegre, id: fourni, className, onChange, onMouseDown, onKeyDown, ...reste
}: ListeDeroulanteProps) {
  const genere = useId();
  const select = useRef<HTMLSelectElement>(null);
  const id = fourni ?? `champ-${genere}`;
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  const controle = { ...reste, id, value: valeur, disabled: desactive || disabled, className: classes('rk-saisie', taille === 's' && 'rk-saisie-s', effacable && 'rk-saisie-effacable', className), 'aria-describedby': description, 'aria-invalid': erreur ? true : undefined };
  // Lecture seule : seule l'option choisie est rendue (la valeur ne peut pas changer, même si un navigateur
  // ouvre la liste), et le clic comme le clavier n'ouvrent rien. Tab, Ctrl, Cmd et les touches de fonction passent.
  const optionsVisibles = lectureSeule ? options.filter((o) => o.valeur === valeur) : options;
  const bloquerClic = (e: MouseEvent<HTMLSelectElement>): void => {
    if (lectureSeule) e.preventDefault();
    onMouseDown?.(e);
  };
  const bloquerTouche = (e: KeyboardEvent<HTMLSelectElement>): void => {
    if (lectureSeule && e.key !== 'Tab' && !e.ctrlKey && !e.metaKey && !/^F\d+$/.test(e.key)) e.preventDefault();
    onKeyDown?.(e);
  };
  // Libellé intégré : le `<label>` passe dans le contrôle, devant la valeur. Le deux-points est masqué aux lecteurs
  // d'écran : le nom accessible reste le libellé seul. `facultatif` ne s'y affiche pas, un filtre l'est toujours.
  return <div className="rk-champ">
    {!libelleIntegre && (
      <label htmlFor={id} className="rk-champ-libelle">
        {libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}
      </label>
    )}
    <div className={classes('rk-saisie-selection', libelleIntegre && 'rk-saisie-integree')}>
      {libelleIntegre && (
        <label htmlFor={id} className="rk-saisie-integree-libelle">
          {libelle}<span aria-hidden="true">{'\u00a0:'}</span>
        </label>
      )}
      <select
        {...controle} ref={select} aria-readonly={lectureSeule ? true : undefined}
        onChange={(e) => { onValeur?.(e.target.value); onChange?.(e); }}
        onMouseDown={bloquerClic} onKeyDown={bloquerTouche}
      >
        {indication && <option value="" disabled hidden>{indication}</option>}
        {optionsVisibles.map(o => <option key={o.valeur} value={o.valeur} disabled={o.desactive}>{o.libelle}</option>)}
      </select>
      {effacable && valeur !== '' && !controle.disabled && !lectureSeule && (
        <button
          type="button" className="rk-saisie-effacer" aria-label={libelleEffacer(libelle)}
          onClick={() => { onValeur?.(''); select.current?.focus(); }}
        >
          <Pictogramme nom="fermer" />
        </button>
      )}
    </div>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur">{erreur}</p>}
  </div>;
}
