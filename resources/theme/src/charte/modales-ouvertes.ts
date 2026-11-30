/**
 * Registre des modales ouvertes, partagé par `Modale` et `ZoneToasts` (Vue et React) : une pile d'éléments `<dialog>`.
 * La modale du dessus est la dernière ouverte ; `ZoneToasts` s'y loge pour rester utilisable (le reste de la page est inerte).
 */
import { retirerCompensationDefilement } from './compensation-defilement';

const pile: HTMLDialogElement[] = [];
const abonnes = new Set<() => void>();

function notifier(): void {
  for (const rappel of [...abonnes]) rappel();
}

/** Inscrit une modale qui vient de s'ouvrir, au-dessus des autres. Sans effet si elle y est déjà. */
export function inscrireModale(dialogue: HTMLDialogElement): void {
  if (pile.includes(dialogue)) return;
  pile.push(dialogue);
  notifier();
}

/** Retire une modale fermée ou démontée. Sans effet si elle n'y est pas. */
export function retirerModale(dialogue: HTMLDialogElement): void {
  const rang = pile.indexOf(dialogue);
  if (rang === -1) return;
  pile.splice(rang, 1);
  if (pile.length === 0) retirerCompensationDefilement();
  notifier();
}

/** La modale ouverte la plus récente, ou `null` s'il n'y en a aucune. */
export function modaleDuDessus(): HTMLDialogElement | null {
  return pile[pile.length - 1] ?? null;
}

/** S'abonne aux changements de la pile ; rend la fonction de désabonnement. */
export function abonnerModales(rappel: () => void): () => void {
  abonnes.add(rappel);
  return () => {
    abonnes.delete(rappel);
  };
}
