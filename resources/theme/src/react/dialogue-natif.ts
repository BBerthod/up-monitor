import { useEffect, useRef, type KeyboardEvent as EvtClavier, type MouseEvent as EvtSouris, type RefObject, type SyntheticEvent } from 'react';
import { memoriserFocus } from '../charte/clavier';
import { poserCompensationDefilement } from '../charte/compensation-defilement';
import { inscrireModale, modaleDuDessus, retirerModale } from '../charte/modales-ouvertes';
import type { OrigineFermetureModale } from './types';

export interface OptionsDialogueNatif {
  ouvert: boolean;
  onOuvert: (ouvert: boolean) => void;
  fermable: boolean;
  avantFermeture: ((origine: OrigineFermetureModale) => boolean) | undefined;
}

/** Gestionnaires à poser sur le `<dialog>` : ils portent la fermeture (Échap, voile, geste retour, fermeture native). */
export interface GestionnairesDialogue {
  onCancel: (e: SyntheticEvent<HTMLDialogElement>) => void;
  onClose: () => void;
  onKeyDown: (e: EvtClavier<HTMLDialogElement>) => void;
  onMouseDown: (e: EvtSouris<HTMLDialogElement>) => void;
  onClick: (e: EvtSouris<HTMLDialogElement>) => void;
}

/**
 * Comportement commun de `Modale` et de `PanneauLateral`, sur l'élément natif `<dialog>` ouvert par `showModal()` : suit `ouvert`,
 * rend le focus à l'élément qui l'avait à l'ouverture, inscrit le dialogue au registre des modales ouvertes, et décide des demandes de fermeture
 * de l'utilisateur (refusées si `fermable` est faux ou si `avantFermeture` rend `false`). `demanderFermeture` sert au bouton de fermeture.
 */
export function useDialogueNatif({ ouvert, onOuvert, fermable, avantFermeture }: OptionsDialogueNatif): {
  dialogue: RefObject<HTMLDialogElement | null>;
  demanderFermeture: (origine: OrigineFermetureModale) => void;
  gestionnaires: GestionnairesDialogue;
} {
  const dialogue = useRef<HTMLDialogElement>(null);
  const retourFocus = useRef<(() => void) | null>(null);
  const debutSurVoile = useRef(false);

  const rendreFocus = (): void => {
    retourFocus.current?.();
    retourFocus.current = null;
  };

  useEffect(() => {
    const d = dialogue.current;
    if (!d) return;
    if (ouvert && !d.open) {
      retourFocus.current = memoriserFocus();
      // Premier dialogue de la charte : la largeur de la barre de défilement se mesure avant que le verrou ne la retire.
      if (modaleDuDessus() === null) poserCompensationDefilement();
      // Garde pour les environnements sans <dialog> complet.
      if (typeof d.showModal === 'function') d.showModal();
      else d.setAttribute('open', '');
    } else if (!ouvert && d.open) {
      if (typeof d.close === 'function') d.close();
      else d.removeAttribute('open');
      rendreFocus();
    }
  }, [ouvert]);

  // Demande de fermeture de l'utilisateur : refusée si le dialogue n'est pas fermable ou si `avantFermeture` rend `false`.
  const demanderFermeture = (origine: OrigineFermetureModale): void => {
    if (!fermable) return;
    if (avantFermeture && !avantFermeture(origine)) return;
    onOuvert(false);
  };

  // Inscrit au registre tant qu'il est ouvert (après le showModal de l'effet précédent), retiré à la fermeture et au démontage.
  useEffect(() => {
    const d = dialogue.current;
    if (!ouvert || !d) return;
    inscrireModale(d);
    return () => retirerModale(d);
  }, [ouvert]);

  const gestionnaires: GestionnairesDialogue = {
    onCancel: (e) => {
      // Autres demandes de fermeture (geste retour…) : Échap passe par onKeyDown.
      if (!fermable || (avantFermeture && !avantFermeture('echap'))) e.preventDefault();
    },
    onClose: () => {
      if (dialogue.current) retirerModale(dialogue.current);
      if (ouvert) onOuvert(false);
      rendreFocus();
    },
    onKeyDown: (e) => {
      // Chrome ferme au second Échap même si `cancel` est annulé : la touche est toujours retenue, la décision est prise ici.
      // Un Échap déjà consommé par un élément du corps (liste déroulante…) ne demande pas la fermeture.
      if (e.key !== 'Escape' || e.defaultPrevented) return;
      e.preventDefault();
      demanderFermeture('echap');
    },
    onMouseDown: (e) => {
      debutSurVoile.current = e.target === dialogue.current;
    },
    onClick: (e) => {
      const surVoile = e.target === dialogue.current && debutSurVoile.current;
      debutSurVoile.current = false;
      if (surVoile) demanderFermeture('voile');
    },
  };

  return { dialogue, demanderFermeture, gestionnaires };
}
