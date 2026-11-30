import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { Pictogramme } from './Pictogramme';
import { classes } from './types';

export type AlerteProps = Omit<ComponentPropsWithoutRef<'div'>, 'title'> & {
  ton?: 'info' | 'succes' | 'alerte' | 'danger' | undefined;
  titre?: string | undefined;
  /** `assertive` (`role="alert"`) par défaut pour `danger`, `polie` (`role="status"`) pour les autres tons, `aucune` sans rôle. */
  annonce?: 'assertive' | 'polie' | 'aucune' | undefined;
  /** Zone d'actions sous le message. */
  actions?: ReactNode | undefined;
  /** Affiche le bouton de fermeture ; l'application retire le bandeau dans `onFermer`. */
  fermable?: boolean | undefined;
  onFermer?: (() => void) | undefined;
  libelleFermer?: string | undefined;
};

/** Bandeau d'information en ligne : icône d'état décorative, titre facultatif, message (`children`), actions et fermeture facultatives. */
export function Alerte({ ton = 'info', titre, annonce, actions, fermable = false, onFermer, libelleFermer = 'Fermer', children, className, ...reste }: AlerteProps) {
  const choix = annonce ?? (ton === 'danger' ? 'assertive' : 'polie');
  const role = choix === 'assertive' ? 'alert' : choix === 'polie' ? 'status' : undefined;
  return (
    <div role={role} {...reste} className={classes('rk-alerte', `rk-alerte-${ton}`, className)}>
      <span className="rk-alerte-icone" aria-hidden="true"><Pictogramme nom={ton === 'danger' ? 'erreur' : ton} /></span>
      <div className="rk-alerte-corps">
        {titre && <p className="rk-alerte-titre">{titre}</p>}
        <div className="rk-alerte-texte">{children}</div>
        {actions && <div className="rk-alerte-actions">{actions}</div>}
      </div>
      {fermable && <button type="button" className="rk-bouton-icone rk-alerte-fermer" aria-label={libelleFermer} onClick={() => onFermer?.()}><Pictogramme nom="fermer" /></button>}
    </div>
  );
}
