import { useEffect, useId, useState } from 'react';
import { Bouton } from './Bouton';
import { ChampTexte } from './ChampTexte';
import { Modale } from './Modale';

export interface ModaleConfirmationProps {
  /** Contrôlée : la modale suit cette valeur. */
  ouvert: boolean;
  /** Appelée avec `false` quand l'utilisateur ferme (bouton « Annuler », croix, Échap, voile) ; le parent met `ouvert` à jour. */
  onOuvert: (ouvert: boolean) => void;
  titre: string;
  message: string;
  libelleConfirmer: string;
  libelleAnnuler?: string | undefined;
  /** Action destructive : le bouton de confirmation est en variante `danger` et le focus initial va à « Annuler ». */
  danger?: boolean | undefined;
  /** Texte à saisir pour confirmer (le nom de l'élément à supprimer, par exemple) : le bouton de confirmation reste désactivé tant que la saisie diffère. */
  saisieAttendue?: string | undefined;
  /** Appelée au clic sur la confirmation. La modale ne se ferme pas d'elle-même : le parent la ferme (`ouvert` à `false`) quand l'action est faite. */
  onConfirmer: () => void;
  /**
   * Appelée quand l'utilisateur renonce : Échap, bouton de fermeture, « Annuler » ou clic sur le voile, juste avant
   * `onOuvert(false)`. Pas appelée quand le parent ferme la modale après la confirmation.
   */
  onCancel?: (() => void) | undefined;
  /** Nom accessible du bouton de fermeture de la modale (« Fermer » par défaut). */
  libelleFermer?: string | undefined;
}

/**
 * Demande de confirmation sur une `Modale` de taille `petite` : un message, une saisie de confirmation facultative, « Annuler » et la confirmation.
 */
export function ModaleConfirmation({
  ouvert, onOuvert, titre, message, libelleConfirmer, libelleAnnuler = 'Annuler', danger = false, saisieAttendue,
  onConfirmer, onCancel, libelleFermer = 'Fermer',
}: ModaleConfirmationProps) {
  const [saisie, setSaisie] = useState('');
  const idAnnuler = `modale-confirmation-annuler-${useId().replaceAll(':', '')}`;

  // La saisie repart de zéro à chaque ouverture.
  useEffect(() => {
    if (!ouvert) setSaisie('');
  }, [ouvert]);

  // Focus initial sur « Annuler » quand l'action est destructive (après le showModal de `Modale`, dont l'effet s'exécute avant celui-ci).
  useEffect(() => {
    if (ouvert && danger) document.getElementById(idAnnuler)?.focus();
  }, [ouvert, danger, idAnnuler]);

  // Toute fermeture demandée par l'utilisateur est un renoncement : `onCancel` part avant `onOuvert(false)`.
  const renoncer = (): boolean => {
    onCancel?.();
    return true;
  };

  const saisieAttenduePosee = saisieAttendue !== undefined;
  return (
    <Modale
      ouvert={ouvert}
      onOuvert={onOuvert}
      titre={titre}
      taille="petite"
      libelleFermer={libelleFermer}
      avantFermeture={renoncer}
      pied={
        <>
          <Bouton id={idAnnuler} variante="secondaire" onClick={() => { renoncer(); onOuvert(false); }}>
            {libelleAnnuler}
          </Bouton>
          <Bouton variante={danger ? 'danger' : 'primaire'} desactive={saisieAttenduePosee && saisie !== saisieAttendue} onClick={() => onConfirmer()}>{libelleConfirmer}</Bouton>
        </>
      }
    >
      <p>{message}</p>
      {saisieAttenduePosee && (
        <div className="rk-modale-confirmation-saisie">
          <ChampTexte libelle={`Saisissez « ${saisieAttendue} » pour confirmer`} valeur={saisie} onValeur={setSaisie} autoComplete="off" />
        </div>
      )}
    </Modale>
  );
}
