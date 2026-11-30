import type { ReactNode } from 'react';
import { LienRadiank } from './lien';
import { IconeApp, Pictogramme, type NomPictogramme } from './Pictogramme';
import { classes, type ActionCompte, type LibellesBlocCompte } from './types';

export interface CompteAPlatProps {
  hrefCompte: string;
  actions?: readonly ActionCompte[] | undefined;
  tactile?: boolean | undefined;
  /** Pictogramme de la ligne « Mon compte », et d'elle seule : `reglages` quand l'application la renomme « Réglages ». */
  pictogrammeCompte?: NomPictogramme | undefined;
  libelles?: Partial<Pick<LibellesBlocCompte, 'compte' | 'monCompte' | 'deconnexion'>> | undefined;
  onDeconnexion: () => void;
  onAction?: ((cle: string) => void) | undefined;
  /** En tête : le choix du thème de l'application, par exemple `<SelecteurTheme tactile />`. */
  children?: ReactNode;
}

/**
 * Les lignes du compte à plat, sans déclencheur ni menu, pour une feuille déjà ouverte (`FeuillePlus` › `PanneauPlus`) : les enfants en tête (le choix du thème,
 * par exemple), « Mon compte », les actions de l'application, un filet, puis « Déconnexion ». Liens et boutons ordinaires, tous tabulables : ni `role="menuitem"`
 * ni `tabIndex={-1}`. Même rendu de ligne que `BlocCompte` (`compte-ligne`).
 */
export function CompteAPlat({ hrefCompte, actions = [], tactile = false, pictogrammeCompte = 'utilisateur', libelles, onDeconnexion, onAction, children }: CompteAPlatProps) {
  const compte = libelles?.compte ?? 'Compte';
  const monCompte = libelles?.monCompte ?? 'Mon compte';
  const deconnexion = libelles?.deconnexion ?? 'Déconnexion';
  return (
    <section className="bloc-compte rk-compte-a-plat" aria-label={compte}>
      {children}
      <LienRadiank href={hrefCompte} className={classes('compte-ligne', tactile && 'rk-tactile')}><Pictogramme nom={pictogrammeCompte} />{monCompte}</LienRadiank>
      {actions.map((a) => {
        const contenu = <>{a.icone && <IconeApp icone={a.icone} />}{a.libelle}</>;
        const classe = classes('compte-ligne', a.danger && 'compte-ligne-erreur', tactile && 'rk-tactile');
        return a.href !== undefined
          ? <LienRadiank key={a.cle} href={a.href} className={classe}>{contenu}</LienRadiank>
          : <button key={a.cle} type="button" className={classe} onClick={() => onAction?.(a.cle)}>{contenu}</button>;
      })}
      <div role="separator" className="compte-filet" />
      <button type="button" className={classes('compte-ligne', 'compte-ligne-erreur', tactile && 'rk-tactile')} onClick={onDeconnexion}><Pictogramme nom="sortie" />{deconnexion}</button>
    </section>
  );
}
