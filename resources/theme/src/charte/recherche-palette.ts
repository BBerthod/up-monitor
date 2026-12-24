/**
 * Recherche asynchrone de `PaletteCommandes`, sans framework, partagée par la version Vue et la version React : attente après la frappe,
 * annulation de la requête précédente (`AbortController`), état publié (vocabulaire de `etat-requete.ts`).
 */
import type { EtatRequete } from './etat-requete';

/** État publié : `inactif` (rien demandé, ou texte trop court), `chargement` (attente du délai comprise), `succes` ou `erreur`. */
export type EtatRecherchePalette<T> =
  | { etat: Extract<EtatRequete, 'inactif' | 'chargement'> }
  | { etat: Extract<EtatRequete, 'succes'>; resultats: T[] }
  | { etat: Extract<EtatRequete, 'erreur'>; erreur: unknown };

export interface OptionsRecherchePalette<T> {
  /** Lance la recherche pour `texte` ; `signal` est annulé quand une frappe plus récente ou l'arrêt la rend périmée. */
  rechercher: (texte: string, signal: AbortSignal) => Promise<T[]>;
  /** Attente en millisecondes entre la dernière frappe et la requête (200 par défaut). Lu à chaque `lancer`. */
  delai?: number | undefined;
  /** Longueur minimale du texte sans espaces de bord (1 par défaut) ; en dessous, rien n'est demandé. Lue à chaque `lancer`. */
  longueurMin?: number | undefined;
  /** Reçoit chaque nouvel état. */
  surEtat: (etat: EtatRecherchePalette<T>) => void;
}

export interface RecherchePalette<T> {
  /** Recherche pour `texte` : efface le minuteur, annule la requête en vol, puis attend `delai` avant d'appeler `rechercher`. */
  lancer: (texte: string) => void;
  /** Efface le minuteur, annule la requête en vol et revient à `inactif`. */
  arreter: () => void;
  /** Dernier état publié. */
  readonly etat: EtatRecherchePalette<T>;
}

const INACTIF = { etat: 'inactif' } as const;
const CHARGEMENT = { etat: 'chargement' } as const;

/** Un rejet dû à l'annulation n'est pas une erreur. */
const estAnnulation = (erreur: unknown, signal: AbortSignal): boolean =>
  signal.aborted || (typeof erreur === 'object' && erreur !== null && 'name' in erreur && erreur.name === 'AbortError');

/**
 * Crée le contrôleur de recherche. La réponse d'une requête annulée ou dépassée par une frappe plus récente n'est jamais publiée,
 * même si sa promesse se résout. `inactif` et `chargement` ne sont publiés qu'au changement.
 */
export function creerRecherchePalette<T>(options: OptionsRecherchePalette<T>): RecherchePalette<T> {
  let etat: EtatRecherchePalette<T> = INACTIF;
  let minuteur: ReturnType<typeof setTimeout> | null = null;
  let controleur: AbortController | null = null;

  function publier(suivant: EtatRecherchePalette<T>): void {
    if (suivant === etat) return;
    etat = suivant;
    options.surEtat(suivant);
  }
  function interrompre(): void {
    if (minuteur !== null) clearTimeout(minuteur);
    minuteur = null;
    controleur?.abort();
    controleur = null;
  }
  function envoyer(texte: string): void {
    minuteur = null;
    const courant = new AbortController();
    controleur = courant;
    const { signal } = courant;
    let promesse: Promise<T[]>;
    try {
      promesse = options.rechercher(texte, signal);
    } catch (erreur) {
      promesse = Promise.reject(erreur);
    }
    promesse.then(
      (resultats) => {
        if (controleur !== courant || signal.aborted) return;
        controleur = null;
        publier({ etat: 'succes', resultats });
      },
      (erreur: unknown) => {
        if (controleur !== courant) return;
        controleur = null;
        // Annulée de l'extérieur alors qu'elle était la plus récente : plus rien n'est attendu.
        publier(estAnnulation(erreur, signal) ? INACTIF : { etat: 'erreur', erreur });
      },
    );
  }

  return {
    lancer(texte) {
      interrompre();
      if (texte.trim().length < (options.longueurMin ?? 1)) {
        publier(INACTIF);
        return;
      }
      publier(CHARGEMENT);
      minuteur = setTimeout(() => envoyer(texte), options.delai ?? 200);
    },
    arreter() {
      interrompre();
      publier(INACTIF);
    },
    get etat() {
      return etat;
    },
  };
}
