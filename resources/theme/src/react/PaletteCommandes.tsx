import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent as EvtClavier } from 'react';
import { annonceResultats, derniereActive, filtrerCommandes, grouper, optionActive, premiereActive } from '../charte/combobox';
import { creerRecherchePalette, type EtatRecherchePalette, type RecherchePalette } from '../charte/recherche-palette';
import { useDialogueNatif } from './dialogue-natif';
import { Icone } from './Icone';
import { Pictogramme } from './Pictogramme';
import type { CommandePalette } from './types';

export interface PaletteCommandesProps {
  /** Contrôlée : la palette suit cette valeur. */
  ouvert: boolean;
  /** Appelée quand la palette se ferme (Échap, clic sur le voile, commande exécutée) ; le parent met `ouvert` à `false`. */
  onFermer: () => void;
  commandes: readonly CommandePalette[];
  /** Nom accessible du dialogue et de la liste. */
  libelle?: string | undefined;
  /** Texte du champ vide, aussi son nom accessible. */
  indication?: string | undefined;
  /** Texte quand aucune commande ne correspond. */
  vide?: string | undefined;
  /** Annonce du nombre de résultats (`aria-live`), quand il y en a au moins un. */
  libelleAnnonce?: ((nombre: number) => string) | undefined;
  /**
   * Recherche asynchrone (serveur ou index local) : appelée après `delaiRecherche` ms quand le texte, sans espaces de bord, atteint `longueurMin`.
   * Ses résultats suivent les commandes filtrées, sans filtrage local, groupés par leur `groupe`. `signal` est annulé quand la requête devient périmée.
   */
  rechercher?: ((texte: string, signal: AbortSignal) => Promise<CommandePalette[]>) | undefined;
  /** Attente en millisecondes entre la dernière frappe et la recherche (200 par défaut). */
  delaiRecherche?: number | undefined;
  /** Longueur minimale du texte pour lancer la recherche (1 par défaut). */
  longueurMin?: number | undefined;
  /** Ligne d'état pendant la recherche (« Recherche… » par défaut). */
  libelleChargement?: string | undefined;
  /** Ligne d'état quand la recherche échoue (« Recherche impossible. Réessayez. » par défaut). */
  libelleErreur?: string | undefined;
  /** Texte du champ, contrôlé quand il est fourni (vidé à chaque ouverture par `onRecherche('')`) ; état interne sinon. */
  recherche?: string | undefined;
  /** Appelée à chaque changement du texte du champ. */
  onRecherche?: ((texte: string) => void) | undefined;
}

const AUCUN: CommandePalette[] = [];
const INACTIF: EtatRecherchePalette<CommandePalette> = { etat: 'inactif' };

/**
 * Palette de commandes : dialogue modal (élément natif `<dialog>`, comme `Modale`) avec un champ de recherche et la liste des commandes,
 * groupées. Même motif ARIA et mêmes touches que `Combobox` (↓ ↑ Début Fin, Entrée), la liste étant toujours ouverte : la première commande
 * libre est active à l'ouverture et après chaque frappe. Entrée exécute la commande active puis ferme (sauf `garderOuvert`) ; Échap vide la recherche, puis ferme.
 * Le focus revient à l'élément qui l'avait à l'ouverture. `useRaccourciPalette()` l'ouvre sur ⌘K ou Ctrl+K.
 * Avec `rechercher`, les résultats asynchrones suivent les commandes filtrées ; le texte du champ se contrôle par `recherche` et `onRecherche`.
 */
export function PaletteCommandes({
  ouvert, onFermer, commandes, libelle = 'Palette de commandes', indication = 'Rechercher une commande', vide = 'Aucune commande', libelleAnnonce,
  rechercher, delaiRecherche = 200, longueurMin = 1, libelleChargement = 'Recherche…', libelleErreur = 'Recherche impossible. Réessayez.', recherche, onRecherche,
}: PaletteCommandesProps) {
  const { dialogue, gestionnaires } = useDialogueNatif({ ouvert, onOuvert: (o) => { if (!o) onFermer(); }, fermable: true, avantFermeture: undefined });
  const id = `palette-${useId().replaceAll(':', '')}`;
  const idListe = `${id}-liste`;
  const idOption = (i: number): string => `${id}-option-${String(i)}`;
  const champ = useRef<HTMLInputElement>(null);
  const [texteInterne, setTexteInterne] = useState('');
  const texte = recherche ?? texteInterne;
  const setTexte = (t: string): void => {
    if (recherche === undefined) setTexteInterne(t);
    onRecherche?.(t);
  };
  const [actifChoisi, setActif] = useState(-1);
  const [etatRecherche, setEtatRecherche] = useState(INACTIF);
  const resultats = etatRecherche.etat === 'succes' ? etatRecherche.resultats : AUCUN;
  const chargement = etatRecherche.etat === 'chargement';
  const statut = chargement ? libelleChargement : etatRecherche.etat === 'erreur' ? libelleErreur : '';

  const { groupes, plat } = useMemo(() => grouper([...filtrerCommandes(commandes, texte), ...resultats]), [commandes, texte, resultats]);
  // Pendant la recherche, une seule annonce (le libellé de chargement), puis le total ; en erreur, le libellé d'erreur.
  const annonce = ouvert ? statut || annonceResultats(plat.length, vide, libelleAnnonce) : '';
  // La première commande libre est active tant que l'utilisateur n'a pas navigué ; une position devenue invalide y revient.
  const actifDans = (liste: readonly CommandePalette[], choisi: number): number =>
    choisi >= 0 && choisi < liste.length && !liste[choisi]?.desactive ? choisi : premiereActive(liste);
  // Quand seuls les résultats changent (même texte), l'option active reste la même commande (par `id`) si elle est encore là.
  const [vu, setVu] = useState({ plat, texte, resultats });
  let choisi = actifChoisi;
  if (vu.plat !== plat) {
    setVu({ plat, texte, resultats });
    if (vu.texte === texte && vu.resultats !== resultats) {
      const id = vu.plat[actifDans(vu.plat, actifChoisi)]?.id;
      choisi = id === undefined ? -1 : plat.findIndex((c) => c.id === id && !c.desactive);
      setActif(choisi);
    }
  }
  const actif = actifDans(plat, choisi);

  // Les dernières valeurs, lues par le contrôleur de recherche sans le recréer.
  const courant = useRef({ rechercher, delaiRecherche, longueurMin });
  courant.current = { rechercher, delaiRecherche, longueurMin };
  const controleur = useRef<RecherchePalette<CommandePalette> | null>(null);
  useEffect(() => {
    const c = creerRecherchePalette<CommandePalette>({
      rechercher: (t, signal) => courant.current.rechercher?.(t, signal) ?? Promise.resolve([]),
      get delai() { return courant.current.delaiRecherche; },
      get longueurMin() { return courant.current.longueurMin; },
      surEtat: setEtatRecherche,
    });
    controleur.current = c;
    return () => {
      c.arreter();
      controleur.current = null;
    };
  }, []);
  // La recherche suit le texte, palette ouverte ; la fermeture l'arrête (minuteur effacé, requête annulée), le démontage aussi (effet ci-dessus).
  const avecRecherche = rechercher !== undefined;
  useEffect(() => {
    if (ouvert && avecRecherche) controleur.current?.lancer(texte);
    else controleur.current?.arreter();
  }, [ouvert, texte, avecRecherche]);

  // À l'ouverture : recherche vide, première commande active, focus dans le champ (l'effet du dialogue, déclaré avant, l'ouvre d'abord).
  useEffect(() => {
    if (!ouvert) return;
    setTexte('');
    setActif(-1);
    champ.current?.focus();
  }, [ouvert]);
  // Une nouvelle frappe repart de la première commande.
  useEffect(() => {
    setActif(-1);
  }, [texte]);
  useEffect(() => {
    if (actif >= 0 && ouvert) document.getElementById(idOption(actif))?.scrollIntoView?.({ block: 'nearest' });
  }, [actif, ouvert]);

  const executer = (i: number): void => {
    const commande = plat[i];
    if (!commande || commande.desactive) return;
    commande.surExecution();
    if (commande.garderOuvert) {
      champ.current?.focus();
      return;
    }
    onFermer();
  };
  const surTouche = (e: EvtClavier<HTMLInputElement>): void => {
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    switch (e.key) {
      case 'ArrowDown':
        e.preventDefault();
        setActif(optionActive(plat, actif, 1));
        break;
      case 'ArrowUp':
        e.preventDefault();
        setActif(optionActive(plat, actif, -1));
        break;
      case 'Home':
        e.preventDefault();
        setActif(premiereActive(plat));
        break;
      case 'End':
        e.preventDefault();
        setActif(derniereActive(plat));
        break;
      case 'Enter':
        e.preventDefault();
        executer(actif);
        break;
      case 'Escape':
        // Une recherche en cours se vide d'abord ; sinon l'Échap est laissé au dialogue, qui ferme.
        if (texte !== '') {
          e.preventDefault();
          setTexte('');
        }
        break;
    }
  };

  return (
    <dialog ref={dialogue} className="rk-modale rk-palette" aria-label={libelle} {...gestionnaires}>
      <div className="rk-palette-entete">
        <Pictogramme nom="recherche" />
        <input
          ref={champ}
          type="text"
          role="combobox"
          className="rk-palette-saisie"
          autoComplete="off"
          aria-autocomplete="list"
          aria-expanded="true"
          aria-controls={idListe}
          aria-activedescendant={actif >= 0 ? idOption(actif) : undefined}
          aria-label={indication}
          placeholder={indication}
          value={texte}
          onChange={(e) => setTexte(e.target.value)}
          onKeyDown={surTouche}
        />
      </div>
      <div className="rk-palette-liste" onMouseDown={(e) => e.preventDefault()}>
        <div id={idListe} role="listbox" className="rk-combobox-liste" aria-label={libelle} aria-busy={chargement || undefined} hidden={plat.length === 0}>
          {groupes.map((g, gi) => (
            <div key={g.groupe ?? ''} role={g.groupe === null ? 'presentation' : 'group'} aria-labelledby={g.groupe === null ? undefined : `${id}-groupe-${String(gi)}`}>
              {g.groupe !== null && <div id={`${id}-groupe-${String(gi)}`} className="menu-rubrique rk-combobox-groupe-titre">{g.groupe}</div>}
              {g.entrees.map((e) => (
                <div
                  key={e.option.id}
                  id={idOption(e.index)}
                  role="option"
                  className="rk-combobox-option"
                  aria-selected={e.index === actif}
                  aria-disabled={e.option.desactive || undefined}
                  onClick={() => executer(e.index)}
                >
                  {e.option.icone && <Icone nom={e.option.icone} taille="sm" className="rk-palette-icone" />}
                  <span className="rk-combobox-option-texte">
                    <span className="rk-combobox-option-libelle">{e.option.libelle}</span>
                    {e.option.description && <span className="rk-combobox-option-description">{e.option.description}</span>}
                  </span>
                  {e.option.raccourci && e.option.raccourci.length > 0 && <span className="rk-palette-raccourci">{e.option.raccourci.map((touche, ti) => <kbd key={ti}>{touche}</kbd>)}</span>}
                </div>
              ))}
            </div>
          ))}
        </div>
        {plat.length === 0 && !chargement && <p className="rk-combobox-vide">{vide}</p>}
        {statut && <p className="rk-palette-statut">{statut}</p>}
      </div>
      <div className="rk-sr" aria-live="polite" aria-atomic="true">{annonce}</div>
    </dialog>
  );
}
