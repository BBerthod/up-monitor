import { memoriserFocus } from './clavier';
import { placerAnneauParcours, placerParcours } from './placer-parcours';

export interface EtatParcours {
  cible: HTMLElement | null;
  anneau: HTMLElement | null;
  etape: number;
  fermer: () => void;
}

/** Cycle DOM partagé : aucune lecture du document avant l'activation côté client. */
export function suivreParcours(bulle: HTMLElement, lire: () => EtatParcours) {
  let rendreFocus: (() => void) | null = memoriserFocus();
  let dernierFocus: HTMLElement | null = null;
  let etape = lire().etape;
  let ecoutePlacement = false;

  const placer = () => {
    const etat = lire();
    placerParcours(etat.cible, bulle);
    if (etat.cible && etat.anneau) placerAnneauParcours(etat.cible, etat.anneau);
  };
  const actualiser = () => {
    const etat = lire();
    placer();
    if (etape !== etat.etape && dernierFocus?.matches(':disabled')) {
      bulle.focus({ preventScroll: true });
    }
    etape = etat.etape;
    const ecouter = etat.cible !== null;
    if (ecouter === ecoutePlacement) return;
    ecoutePlacement = ecouter;
    if (ecouter) {
      window.addEventListener('resize', placer);
      window.addEventListener('scroll', placer, true);
    } else {
      window.removeEventListener('resize', placer);
      window.removeEventListener('scroll', placer, true);
    }
  };
  const surFocus = (event: FocusEvent) => {
    dernierFocus = event.target instanceof HTMLElement ? event.target : null;
  };
  const surTouche = (event: KeyboardEvent) => {
    if (event.key !== 'Escape' || event.defaultPrevented) return;
    event.preventDefault();
    lire().fermer();
  };

  actualiser();
  bulle.focus({ preventScroll: true });
  bulle.addEventListener('focusin', surFocus);
  document.addEventListener('keydown', surTouche);
  return {
    actualiser,
    arreter: () => {
      window.removeEventListener('resize', placer);
      window.removeEventListener('scroll', placer, true);
      bulle.removeEventListener('focusin', surFocus);
      document.removeEventListener('keydown', surTouche);
      rendreFocus?.();
      rendreFocus = null;
      dernierFocus = null;
    },
  };
}
