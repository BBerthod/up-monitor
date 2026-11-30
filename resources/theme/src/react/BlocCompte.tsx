import { useEffect, useLayoutEffect, useId, useRef, useState, type KeyboardEvent as EvtClavier } from 'react';
import { createPortal } from 'react-dom';
import { LienRadiank } from './lien';
import { PhotoProfil } from './PhotoProfil';
import { IconeApp, Pictogramme, type NomPictogramme } from './Pictogramme';
import type { ChoixTheme } from './theme';
import { classes, type ActionCompte, type LibellesBlocCompte } from './types';

export interface BlocCompteProps {
  nom: string;
  secondaire?: string | undefined;
  /** @deprecated Utiliser `secondaire`. */
  role?: string | undefined;
  photo?: string | null | undefined;
  initiales?: string | undefined;
  enLigne?: boolean | undefined;
  hrefCompte: string;
  theme?: ChoixTheme | undefined;
  replie?: boolean | undefined;
  tactile?: boolean | undefined;
  actions?: readonly ActionCompte[] | undefined;
  ouvert?: boolean | undefined;
  /** Pictogramme de la ligne « Mon compte », et d'elle seule : `reglages` quand l'application la renomme « Réglages ». */
  pictogrammeCompte?: NomPictogramme | undefined;
  libelles?: Partial<LibellesBlocCompte> | undefined;
  onTheme?: ((choix: ChoixTheme) => void) | undefined;
  onOuvert?: ((ouvert: boolean) => void) | undefined;
  onAction?: ((cle: string) => void) | undefined;
  onDeconnexion?: (() => void) | undefined;
}

/** Déclencheur compact et menu du compte ; le thème et les actions restent pilotés par l'application. */
export function BlocCompte({ nom, secondaire, role, photo = null, initiales, enLigne = false, hrefCompte, theme, replie = false, tactile = false, actions = [], ouvert: controle, pictogrammeCompte = 'utilisateur', libelles, onTheme, onOuvert, onAction, onDeconnexion }: BlocCompteProps) {
  const [interne, setInterne] = useState(false);
  const ouvert = controle ?? interne;
  const declencheur = useRef<HTMLButtonElement>(null);
  const menu = useRef<HTMLDivElement>(null);
  const id = `compte-${useId().replaceAll(':', '')}`;
  const textes: LibellesBlocCompte = { compte: 'Compte', ouvrir: 'Ouvrir le menu du compte', apparence: 'Apparence', clair: 'Clair', sombre: 'Sombre', systeme: 'Système', monCompte: 'Mon compte', deconnexion: 'Déconnexion', ...libelles };
  const ligne = secondaire ?? role;
  const definir = (valeur: boolean): void => {
    if (controle === undefined) setInterne(valeur);
    onOuvert?.(valeur);
  };
  const fermer = (rendreFocus = false): void => {
    definir(false);
    if (rendreFocus) declencheur.current?.focus();
  };
  const fermerActuel = useRef(fermer);
  useLayoutEffect(() => { fermerActuel.current = fermer; });
  const entrees = (): HTMLElement[] => [...(menu.current?.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"]') ?? [])];
  useEffect(() => {
    if (!ouvert) return;
    entrees()[0]?.focus();
  }, [ouvert]);
  useEffect(() => {
    if (!ouvert) return;
    const touche = (e: KeyboardEvent): void => {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); fermerActuel.current(true); }
      if (e.key === 'Tab') fermerActuel.current(true);
    };
    const dehors = (e: MouseEvent): void => {
      if (!menu.current?.contains(e.target as Node) && !declencheur.current?.contains(e.target as Node)) fermerActuel.current();
    };
    document.addEventListener('keydown', touche);
    document.addEventListener('mousedown', dehors);
    return () => {
      document.removeEventListener('keydown', touche);
      document.removeEventListener('mousedown', dehors);
    };
  }, [ouvert]);
  const naviguer = (e: EvtClavier): void => {
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    const liste = entrees();
    const i = liste.indexOf(document.activeElement as HTMLElement);
    const suivant = e.key === 'Home' ? 0 : e.key === 'End' ? liste.length - 1 : (i + (e.key === 'ArrowDown' ? 1 : -1) + liste.length) % liste.length;
    liste[suivant]?.focus();
  };
  const panneau = ouvert && <>
    {tactile && <div className="compte-voile" aria-hidden="true" onClick={() => fermer()} />}
    <div ref={menu} id={id} role="menu" aria-label={textes.compte} className={classes('compte-menu', replie && 'compte-menu-cote', tactile && 'compte-menu-tactile')} onKeyDown={naviguer}>
      <div className="compte-identite compte-identite-complete" role="presentation"><span className="compte-nom">{nom}</span>{ligne && <span className="compte-role">{ligne}</span>}</div>
      <LienRadiank href={hrefCompte} role="menuitem" tabIndex={-1} className="compte-ligne" onClick={() => fermer(true)}><Pictogramme nom={pictogrammeCompte} />{textes.monCompte}</LienRadiank>
      {actions.map(a => {
        const contenu = <>{a.icone && <IconeApp icone={a.icone} />}{a.libelle}</>;
        const classe = classes('compte-ligne', a.danger && 'compte-ligne-erreur');
        return a.href !== undefined ? <LienRadiank key={a.cle} href={a.href} role="menuitem" tabIndex={-1} className={classe} onClick={() => fermer(true)}>{contenu}</LienRadiank> : <button key={a.cle} type="button" role="menuitem" tabIndex={-1} className={classe} onClick={() => { onAction?.(a.cle); fermer(true); }}>{contenu}</button>;
      })}
      {theme !== undefined && <div role="group" aria-label={textes.apparence} className="compte-apparence"><span aria-hidden="true">{textes.apparence}</span><div className="compte-segments">{(['clair', 'sombre', 'systeme'] as const).map(choix => <button key={choix} type="button" role="menuitemradio" aria-checked={theme === choix} tabIndex={-1} onClick={() => onTheme?.(choix)}>{textes[choix]}</button>)}</div></div>}
      <div role="separator" className="compte-filet" />
      <button type="button" role="menuitem" tabIndex={-1} className="compte-ligne compte-ligne-erreur" onClick={() => { onDeconnexion?.(); fermer(true); }}><Pictogramme nom="sortie" />{textes.deconnexion}</button>
    </div>
  </>;
  return <section className={classes('bloc-compte', replie && 'compte-replie')} aria-label={textes.compte}>
    <button ref={declencheur} type="button" className={classes('compte-declencheur', replie && 'rk-compte-replie')} title={nom} aria-label={replie ? `${nom}, ${textes.ouvrir}` : undefined} aria-haspopup="menu" aria-expanded={ouvert} aria-controls={id} onClick={() => definir(!ouvert)} onKeyDown={e => {
      if (['Enter', ' ', 'ArrowDown'].includes(e.key)) { e.preventDefault(); definir(true); if (ouvert) entrees()[0]?.focus(); }
    }}>
      <PhotoProfil src={photo} nom={nom} initiales={initiales} enLigne={enLigne} taille={28} />
      {!replie && <><span className="compte-identite"><span className="compte-nom">{nom}</span>{ligne && <span className="compte-role">{ligne}</span>}</span><svg className="rk-icone compte-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true"><path d="m8 9 4-4 4 4m-8 6 4 4 4-4" /></svg></>}
    </button>
    {tactile && panneau ? createPortal(panneau, document.body) : panneau}
  </section>;
}
