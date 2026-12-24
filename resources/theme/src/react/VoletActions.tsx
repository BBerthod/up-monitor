import { createElement, useId, type ReactNode } from 'react';
import { Infobulle } from './Infobulle';
import { classes } from './types';

export interface GroupeVoletProps {
  /** Titre du groupe, en capitales ; nom accessible du groupe. */
  titre?: string | undefined;
  children?: ReactNode;
}

/** Groupe d'éléments du volet d'une `Modale` (propriétés, actions), avec un titre facultatif. */
export function GroupeVolet({ titre, children }: GroupeVoletProps) {
  const id = `groupe-volet-${useId().replaceAll(':', '')}`;
  return (
    <div role={titre ? 'group' : undefined} aria-labelledby={titre ? id : undefined} className="rk-volet-groupe">
      {titre && <h3 id={id} className="rk-volet-titre">{titre}</h3>}
      {children}
    </div>
  );
}

export interface ProprieteVoletProps {
  libelle: string;
  /** La valeur, ou le contrôle qui la modifie. */
  children?: ReactNode;
}

/** Une propriété du volet : un libellé et sa valeur (texte, étiquette, contrôle). Le libellé nomme le groupe qui porte la valeur. */
export function ProprieteVolet({ libelle, children }: ProprieteVoletProps) {
  const id = `propriete-volet-${useId().replaceAll(':', '')}`;
  return (
    <div role="group" aria-labelledby={id} className="rk-volet-propriete">
      <span id={id} className="rk-volet-propriete-libelle">{libelle}</span>
      <div className="rk-volet-propriete-valeur">{children}</div>
    </div>
  );
}

export interface ActionVoletProps {
  libelle: string;
  /** Pictogramme devant le libellé. */
  icone?: ReactNode;
  onClick: () => void;
  /** Désactivée : l'action reste atteignable au clavier (`aria-disabled`), mais `onClick` n'est jamais appelée. */
  desactive?: boolean | undefined;
  /** Pourquoi l'action est désactivée : affichée sous le libellé et en infobulle (reliée à l'action par `aria-describedby`), seulement si `desactive` est vrai. */
  raison?: string | undefined;
  danger?: boolean | undefined;
}

/** Action du volet : bouton pleine largeur aligné à gauche. */
export function ActionVolet({ libelle, icone, onClick, desactive = false, raison, danger = false }: ActionVoletProps) {
  const raisonAffichee = desactive && raison ? raison : undefined;
  const bouton = (
    <button
      type="button"
      aria-disabled={desactive || undefined}
      className={classes('rk-bouton', 'rk-bouton-discret', 'rk-bouton-moyen', 'rk-bouton-bloc', 'rk-volet-action', danger && 'rk-volet-action-danger')}
      onClick={() => {
        if (!desactive) onClick();
      }}
    >
      {icone && <span className="rk-icone" aria-hidden="true">{icone}</span>}
      <span className="rk-volet-action-texte">
        <span className="rk-volet-action-libelle">{libelle}</span>
        {/* Visible pour le toucher, qui n'a pas d'infobulle ; l'infobulle porte la version lue par les lecteurs d'écran. */}
        {raisonAffichee && <span className="rk-volet-action-raison" aria-hidden="true">{raisonAffichee}</span>}
      </span>
    </button>
  );
  return raisonAffichee ? <Infobulle texte={raisonAffichee}>{bouton}</Infobulle> : bouton;
}

export interface ZoneDangerProps {
  titre?: string | undefined;
  /** Niveau du titre : `h3` par défaut, réglable selon la page, comme pour `Carte`. */
  niveauTitre?: 2 | 3 | 4 | 5 | 6 | undefined;
  children?: ReactNode;
}

/** Zone encadrée pour les actions destructives. S'emploie dans un volet comme dans une page de réglages. */
export function ZoneDanger({ titre = 'Zone de danger', niveauTitre = 3, children }: ZoneDangerProps) {
  const id = `zone-danger-${useId().replaceAll(':', '')}`;
  return (
    <section aria-labelledby={id} className="rk-zone-danger">
      {createElement(`h${String(niveauTitre)}`, { id, className: 'rk-zone-danger-titre' }, titre)}
      {children}
    </section>
  );
}
