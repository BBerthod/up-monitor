import { useEffect, useId, useMemo, useRef, useState, type ComponentPropsWithoutRef, type KeyboardEvent as EvtClavier } from 'react';
import { annonceResultats, derniereActive, filtrerOptions, grouper, optionActive, premiereActive } from '../charte/combobox';
import { Pictogramme } from './Pictogramme';
import { classes, type ChampProps, type TailleChamp, type FiltreCombobox, type OptionCombobox } from './types';

export type ComboboxProps = ChampProps & { taille?: TailleChamp | undefined } & Omit<ComponentPropsWithoutRef<'input'>, 'value' | 'defaultValue' | 'onChange' | 'type' | 'role'> & {
  /** Libellé gardé pour les lecteurs d'écran, retiré de l'affichage. */
  libelleMasque?: boolean | undefined;
  options: readonly OptionCombobox[];
  /** Valeur choisie (`''` : aucune) ; le champ affiche son libellé. */
  valeur?: string;
  /** Appelée avec la valeur choisie, ou `''` quand le champ est vidé. */
  onChange?: (valeur: string) => void;
  /** Texte du champ vide (`placeholder`). */
  indication?: string | undefined;
  /** Bouton « Effacer » : visible quand le champ porte une valeur ou une saisie. */
  effacable?: boolean | undefined;
  /** Texte quand aucune option ne correspond. */
  vide?: string | undefined;
  /** Remplace le filtrage local (`() => true` le coupe, pour un filtrage serveur avec `onRecherche` et `chargement`). */
  filtrer?: FiltreCombobox<OptionCombobox> | undefined;
  /** Recherche en cours : « Recherche… » remplace le texte « vide » et est annoncé. */
  chargement?: boolean | undefined;
  /** Nom accessible du bouton « Effacer », construit depuis le libellé du champ (« Effacer {libelle} » par défaut). */
  libelleEffacer?: ((libelle: string) => string) | undefined;
  /** Texte de recherche en cours, visible et annoncé (« Recherche… » par défaut). */
  libelleRecherche?: string | undefined;
  /** Annonce du nombre de résultats (`aria-live`), quand il y en a au moins un. */
  libelleAnnonce?: ((nombre: number) => string) | undefined;
  /** Appelée à chaque saisie avec le texte tapé, et avec `''` quand le champ est vidé. */
  onRecherche?: ((texte: string) => void) | undefined;
};

/**
 * Champ de saisie avec liste de suggestions : motif ARIA 1.2 « combobox avec liste et autocomplétion manuelle ». Le focus reste dans le champ,
 * `aria-activedescendant` désigne l'option active (annoncée `aria-selected`). Clavier : ↓ et ↑ ouvrent et déplacent (les désactivées sont sautées,
 * la liste boucle), Début et Fin vont aux extrémités, Entrée choisit, Échap ferme puis, une fois fermée, vide le champ et la valeur, Tab ferme sans choisir.
 * Un clic hors du composant ferme. Filtrage local par défaut (sous-chaîne sans casse ni accents). Le nombre de résultats est annoncé dans une région `aria-live="polite"`.
 */
export function Combobox({
  libelle, taille = 'm', libelleMasque, aide, erreur, facultatif, libelleFacultatif = '(facultatif)', desactive, disabled, options, valeur = '', onChange, indication, effacable, vide = 'Aucun résultat', filtrer, chargement, onRecherche,
  libelleEffacer = (l) => `Effacer ${l}`, libelleRecherche = 'Recherche…', libelleAnnonce,
  id: fourni, className, onKeyDown, onBlur, onClick, ...reste
}: ComboboxProps) {
  const genere = useId().replaceAll(':', '');
  const id = fourni ?? `champ-${genere}`;
  const idListe = `${id}-liste`;
  const idOption = (i: number): string => `${id}-option-${String(i)}`;
  const inactif = !!(desactive || disabled);
  const racine = useRef<HTMLDivElement>(null);
  const champ = useRef<HTMLInputElement>(null);
  const [ouvert, setOuvert] = useState(false);
  // Texte tapé par l'utilisateur ; `null` : le champ montre le libellé de la valeur choisie.
  const [saisie, setSaisie] = useState<string | null>(null);
  const [actif, setActif] = useState(-1);
  // Libellé de la dernière option choisie : il survit à un filtrage serveur qui retire l'option de la liste.
  const memo = useRef<{ valeur: string; libelle: string } | null>(null);

  const libelleChoisi = valeur === '' ? '' : (options.find((o) => o.valeur === valeur)?.libelle ?? (memo.current?.valeur === valeur ? memo.current.libelle : ''));
  const texteAffiche = saisie ?? libelleChoisi;
  const { groupes, plat } = useMemo(() => grouper(filtrerOptions(options, saisie ?? '', filtrer)), [options, saisie, filtrer]);
  const effacerVisible = !!effacable && !inactif && (valeur !== '' || (saisie ?? '') !== '');
  const annonce = !ouvert ? '' : chargement ? libelleRecherche : annonceResultats(plat.length, vide, libelleAnnonce);
  const description = [reste['aria-describedby'], aide && `${id}-aide`, erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined;
  // La liste change (filtrage serveur, nouvelles options) : une option active qui n'existe plus ou qui est désactivée est lâchée.
  const actifValide = actif < plat.length && !plat[actif]?.desactive ? actif : -1;

  useEffect(() => {
    if (actifValide >= 0 && ouvert) document.getElementById(idOption(actifValide))?.scrollIntoView?.({ block: 'nearest' });
  }, [actifValide, ouvert]);

  const fermer = (): void => {
    setOuvert(false);
    setActif(-1);
  };
  /** Tab, perte du focus, clic hors du composant : ferme sans choisir et rend au champ le libellé de la valeur. */
  const abandonner = (): void => {
    fermer();
    setSaisie(null);
  };
  // Le clic hors du composant ferme, tant que la liste est ouverte.
  useEffect(() => {
    if (!ouvert) return;
    const surClic = (e: MouseEvent): void => {
      if (e.target instanceof Node && !racine.current?.contains(e.target)) {
        setOuvert(false);
        setActif(-1);
        setSaisie(null);
      }
    };
    document.addEventListener('mousedown', surClic);
    return () => document.removeEventListener('mousedown', surClic);
  }, [ouvert]);

  const choisir = (i: number): void => {
    const option = plat[i];
    if (!option || option.desactive) return;
    memo.current = { valeur: option.valeur, libelle: option.libelle };
    setSaisie(null);
    if (valeur !== option.valeur) onChange?.(option.valeur);
    fermer();
  };
  const effacer = (): void => {
    const avait = (saisie ?? '') !== '' || valeur !== '';
    memo.current = null;
    setSaisie(null);
    if (valeur !== '') onChange?.('');
    fermer();
    if (avait) onRecherche?.('');
  };

  const surTouche = (e: EvtClavier<HTMLInputElement>): void => {
    onKeyDown?.(e);
    if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
    switch (e.key) {
      case 'ArrowDown':
      case 'ArrowUp': {
        e.preventDefault();
        const sens = e.key === 'ArrowDown' ? 1 : -1;
        if (ouvert) {
          setActif(optionActive(plat, actifValide, sens));
        } else if (!inactif) {
          setOuvert(true);
          const choisie = plat.findIndex((o) => o.valeur === valeur && !o.desactive);
          setActif(choisie >= 0 ? choisie : optionActive(plat, -1, sens));
        }
        break;
      }
      case 'Home':
      case 'End':
        if (!ouvert) break;
        e.preventDefault();
        setActif(e.key === 'Home' ? premiereActive(plat) : derniereActive(plat));
        break;
      case 'Enter':
        if (!ouvert) break;
        e.preventDefault();
        if (actifValide >= 0) choisir(actifValide);
        break;
      case 'Escape':
        if (ouvert) {
          e.preventDefault();
          fermer();
        } else if ((saisie ?? '') !== '' || valeur !== '') {
          e.preventDefault();
          effacer();
        }
        break;
      case 'Tab':
        abandonner();
        break;
    }
  };

  return <div className="rk-champ">
    <label htmlFor={id} className={classes('rk-champ-libelle', libelleMasque && 'rk-sr')}>{libelle} {facultatif && <span className="rk-champ-facultatif">{libelleFacultatif}</span>}</label>
    <div ref={racine} className="rk-saisie-selection rk-combobox">
      <input
        autoComplete="off"
        {...reste}
        id={id}
        ref={champ}
        type="text"
        role="combobox"
        className={classes('rk-saisie', taille === 's' && 'rk-saisie-s', 'rk-combobox-saisie', effacerVisible && 'rk-saisie-effacable', className)}
        aria-autocomplete="list"
        aria-expanded={ouvert}
        aria-controls={idListe}
        aria-activedescendant={ouvert && actifValide >= 0 ? idOption(actifValide) : undefined}
        value={texteAffiche}
        placeholder={indication}
        disabled={inactif}
        aria-describedby={description}
        aria-invalid={erreur ? true : undefined}
        onChange={(e) => {
          setSaisie(e.target.value);
          setOuvert(true);
          setActif(-1);
          onRecherche?.(e.target.value);
        }}
        onKeyDown={surTouche}
        onClick={(e) => { onClick?.(e); if (!inactif) setOuvert(true); }}
        onBlur={(e) => {
          onBlur?.(e);
          if (!(e.relatedTarget instanceof Node && racine.current?.contains(e.relatedTarget))) abandonner();
        }}
      />
      {effacerVisible && <button type="button" className="rk-saisie-effacer" aria-label={libelleEffacer(libelle)} onMouseDown={(e) => e.preventDefault()} onClick={() => { effacer(); champ.current?.focus(); }}><Pictogramme nom="fermer" /></button>}
      <div className="rk-combobox-panneau" hidden={!ouvert} onMouseDown={(e) => e.preventDefault()}>
        <div id={idListe} role="listbox" className="rk-combobox-liste" aria-label={libelle} aria-busy={chargement || undefined} hidden={plat.length === 0}>
          {groupes.map((g, gi) => (
            <div key={g.groupe ?? ''} role={g.groupe === null ? 'presentation' : 'group'} aria-labelledby={g.groupe === null ? undefined : `${id}-groupe-${String(gi)}`}>
              {g.groupe !== null && <div id={`${id}-groupe-${String(gi)}`} className="menu-rubrique rk-combobox-groupe-titre">{g.groupe}</div>}
              {g.entrees.map((e) => (
                <div
                  key={e.option.valeur}
                  id={idOption(e.index)}
                  role="option"
                  className={classes('rk-combobox-option', e.option.valeur === valeur && 'rk-combobox-option-choisie')}
                  aria-selected={e.index === actifValide}
                  aria-disabled={e.option.desactive || undefined}
                  onClick={() => choisir(e.index)}
                >
                  <span className="rk-combobox-option-texte">
                    <span className="rk-combobox-option-libelle">{e.option.libelle}</span>
                    {e.option.description && <span className="rk-combobox-option-description">{e.option.description}</span>}
                  </span>
                </div>
              ))}
            </div>
          ))}
        </div>
        {plat.length === 0 && <p className="rk-combobox-vide">{chargement ? libelleRecherche : vide}</p>}
      </div>
      <div className="rk-sr" aria-live="polite" aria-atomic="true">{annonce}</div>
    </div>
    {aide && <p id={`${id}-aide`} className="rk-champ-aide">{aide}</p>}
    {erreur && <p id={`${id}-erreur`} className="rk-champ-erreur">{erreur}</p>}
  </div>;
}
