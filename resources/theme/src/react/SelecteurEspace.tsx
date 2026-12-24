import { useEffect, useId, useMemo, useRef, useState, type CSSProperties, type KeyboardEvent as EvtClavier } from 'react';
import { Pictogramme } from './Pictogramme';
import { classes, type OptionEspace } from './types';

const SEUIL_FILTRE = 8;

export interface SelecteurEspaceProps {
  options: readonly OptionEspace[];
  /** Espace choisi ; chaîne vide pour « tout ». */
  valeur: string;
  onChange: (valeur: string) => void;
  /** `segments` : quelques choix en segments, état dans `aria-pressed`, cliquer le segment actif revient à « tout ». `liste` : liste déroulante. */
  mode?: 'segments' | 'liste' | undefined;
  /** Liste : champ de filtre. */
  recherche?: boolean | undefined;
  /** Liste : champ de filtre. `auto` (défaut) l'affiche au-delà de 8 options ; `recherche` le force. */
  filtre?: boolean | 'auto' | undefined;
  /** Liste : déclencheur réduit à une icône (menu replié), la liste s'ouvre à côté. */
  compact?: boolean | undefined;
  libelle?: string | undefined;
  libelleTout?: string | undefined;
  libelleRecherche?: string | undefined;
  libelleVide?: string | undefined;
}

/** Sélecteur d'espace de travail. La mémorisation du choix reste à l'application. */
export function SelecteurEspace({
  options, valeur, onChange, mode = 'segments', recherche = false, filtre = 'auto', compact = false, libelle = 'Espace', libelleTout = 'Tout', libelleRecherche = 'Filtrer…', libelleVide = 'Aucun résultat',
}: SelecteurEspaceProps) {
  const [ouvert, setOuvert] = useState(false);
  const [saisie, setSaisie] = useState('');
  const avecFiltre = recherche || filtre === true || (filtre === 'auto' && options.length > SEUIL_FILTRE);
  const racine = useRef<HTMLDivElement>(null);
  const champ = useRef<HTMLInputElement>(null);
  const idListe = `espace-${useId().replaceAll(':', '')}`;

  const filtrees = useMemo(() => {
    const q = saisie.trim().toLowerCase();
    return q === '' ? options : options.filter((o) => o.libelle.toLowerCase().includes(q) || (o.secondaire?.toLowerCase().includes(q) ?? false));
  }, [options, saisie]);
  const libelleCourant = options.find((o) => o.valeur === valeur)?.libelle ?? libelleTout;

  const fermer = (): void => {
    setOuvert(false);
    racine.current?.querySelector<HTMLElement>('[aria-haspopup]')?.focus();
  };

  useEffect(() => {
    if (!ouvert) return;
    const surTouche = (e: KeyboardEvent): void => {
      if (e.key === 'Escape') fermer();
    };
    const surClic = (e: MouseEvent): void => {
      if (racine.current && !racine.current.contains(e.target as Node)) setOuvert(false);
    };
    document.addEventListener('keydown', surTouche);
    document.addEventListener('mousedown', surClic);
    return () => {
      document.removeEventListener('keydown', surTouche);
      document.removeEventListener('mousedown', surClic);
    };
  }, [ouvert]);

  useEffect(() => {
    if (ouvert) (champ.current ?? racine.current?.querySelector<HTMLElement>('[role="option"]'))?.focus();
  }, [ouvert]);

  if (mode === 'segments') {
    const style: CSSProperties = { gridTemplateColumns: `repeat(${String(options.length)}, minmax(0, 1fr))` };
    return (
      <div role="group" aria-label={libelle} className="selecteur-espace" style={style}>
        {options.map((o) => (
          <button key={o.valeur} type="button" aria-pressed={valeur === o.valeur} onClick={() => onChange(valeur === o.valeur ? '' : o.valeur)}>
            {o.libelle}
          </button>
        ))}
      </div>
    );
  }

  /** Flèches, Début, Fin, Entrée (depuis le filtre : première option) et première lettre d'un libellé. */
  const surClavier = (e: EvtClavier): void => {
    const elements = [...(racine.current?.querySelectorAll<HTMLElement>('input, [role="option"]') ?? [])];
    const optionsDom = elements.filter((el) => el.getAttribute('role') === 'option');
    const actif = document.activeElement as HTMLElement | null;
    const surFiltre = actif?.tagName === 'INPUT';
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      const i = actif ? elements.indexOf(actif) : -1;
      elements[Math.max(0, Math.min(elements.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))]?.focus();
    } else if ((e.key === 'Home' || e.key === 'End') && !surFiltre) {
      e.preventDefault();
      optionsDom[e.key === 'Home' ? 0 : optionsDom.length - 1]?.focus();
    } else if (e.key === 'Enter' && surFiltre) {
      e.preventDefault();
      const premiere = filtrees[0];
      if (premiere) {
        onChange(premiere.valeur);
        fermer();
      }
    } else if (e.key.length === 1 && !surFiltre && !e.ctrlKey && !e.metaKey && !e.altKey && e.key !== ' ') {
      const lettre = e.key.toLowerCase();
      const i = actif ? optionsDom.indexOf(actif) : -1;
      const suivantes = [...optionsDom.slice(i + 1), ...optionsDom.slice(0, i + 1)];
      const cible = suivantes.find((el) => (el.querySelector('.rk-espace-principal')?.textContent ?? '').trim().toLowerCase().startsWith(lettre));
      if (cible) {
        e.preventDefault();
        cible.focus();
      }
    }
  };

  return (
    <div ref={racine} className="rk-espace">
      <button
        type="button"
        className={classes('champ-recherche', 'rk-espace-declencheur', compact && 'rk-espace-compact')}
        aria-haspopup="listbox"
        aria-expanded={ouvert}
        aria-controls={ouvert ? idListe : undefined}
        aria-label={compact ? `${libelle} : ${libelleCourant}` : libelle}
        title={compact ? libelleCourant : undefined}
        onClick={() => {
          if (ouvert) fermer();
          else {
            setSaisie('');
            setOuvert(true);
          }
        }}
      >
        <Pictogramme nom="globe" />
        {!compact && (
          <>
            <span className="rk-libelle">{libelleCourant}</span>
            <Pictogramme nom="chevron" />
          </>
        )}
      </button>
      {ouvert && (
        <div id={idListe} className={classes('rk-espace-liste', compact && 'rk-espace-liste-cote')} onKeyDown={surClavier}>
          {avecFiltre && <input ref={champ} type="text" className="rk-espace-recherche" value={saisie} onChange={(e) => setSaisie(e.target.value)} placeholder={libelleRecherche} aria-label={libelleRecherche} />}
          <ul className="rk-espace-options" role="listbox" aria-label={libelle}>
            {filtrees.map((o) => (
              <li key={o.valeur} role="presentation">
                <button
                  type="button"
                  role="option"
                  className="rk-espace-option"
                  aria-selected={valeur === o.valeur}
                  onClick={() => {
                    onChange(o.valeur);
                    fermer();
                  }}
                >
                  {o.pastille ? <span className="rk-espace-pastille" style={{ background: o.pastille }} aria-hidden="true" /> : o.pictogramme ? <Pictogramme nom={o.pictogramme} /> : null}
                  <span className="rk-espace-texte">
                    <span className="rk-espace-principal">{o.libelle}</span>
                    {o.secondaire ? <span className="rk-espace-secondaire">{o.secondaire}</span> : null}
                  </span>
                </button>
              </li>
            ))}
          </ul>
          {filtrees.length === 0 && <p className="rk-espace-vide" role="status">{libelleVide}</p>}
        </div>
      )}
    </div>
  );
}
