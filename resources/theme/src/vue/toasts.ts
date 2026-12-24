import { ref } from 'vue';
import type { NouveauToast, Toast } from './types';

/** Nombre maximal de notifications visibles ; les plus anciennes sont retirées au-delà. */
export const MAX_TOASTS = 4;
/** Durée par défaut en millisecondes ; une erreur reste affichée tant qu'on ne la ferme pas. */
export const DUREE_TOAST = 5000;

// État partagé par toute l'application : `ajouter` s'appelle depuis n'importe quel module, `ZoneToasts` l'affiche.
const toasts = ref<Toast[]>([]);
let compteur = 0;

function ajouter({ message, titre, etat = 'info', duree, action, surFermeture }: NouveauToast): number {
  const id = ++compteur;
  const suite = [...toasts.value, { id, message, titre, etat, duree: duree ?? (etat === 'erreur' ? 0 : DUREE_TOAST), action, surFermeture }];
  const evinces = suite.slice(0, Math.max(0, suite.length - MAX_TOASTS));
  toasts.value = suite.slice(-MAX_TOASTS);
  for (const toast of evinces) toast.surFermeture?.();
  return id;
}

function retirer(id: number): void {
  const toast = toasts.value.find((t) => t.id === id);
  toasts.value = toasts.value.filter((t) => t.id !== id);
  toast?.surFermeture?.();
}

/** File de notifications partagée : `toasts`, `ajouter({ message, titre?, etat?, duree?, action? })` qui rend l'identifiant, et `retirer(id)`. */
export function useToasts() {
  return { toasts, ajouter, retirer };
}

/** Retrait interne par action (bouton ou lien) : aucun rappel de fermeture, y compris si l'action rappelle retirer(id). */
export function executerActionToast(id: number): void {
  const toast = toasts.value.find((t) => t.id === id);
  if (!toast?.action) return;
  toasts.value = toasts.value.filter((t) => t.id !== id);
  toast.action.surClic?.();
}
