/** Textes par défaut des pages d'erreur HTTP (`PageErreur`, Vue et React). En français ; une application en anglais fournit les siens par `titre` et `message`. */

/** Les codes pour lesquels la charte fournit un texte. Tout autre code reçoit `TEXTE_ERREUR_PAR_DEFAUT`. */
export type CodeErreur = 403 | 404 | 419 | 429 | 500 | 503;

export type TexteErreur = { titre: string; message: string };

export const TEXTES_ERREUR: Readonly<Record<CodeErreur, TexteErreur>> = {
  403: { titre: 'Accès refusé', message: 'Vous n’avez pas l’autorisation d’ouvrir cette page. Si vous pensez que c’est une erreur, contactez la personne qui administre votre espace.' },
  404: { titre: 'Page introuvable', message: 'L’adresse demandée n’existe pas ou a été déplacée. Vérifiez le lien, ou revenez à l’accueil.' },
  419: { titre: 'Session expirée', message: 'La page est restée ouverte trop longtemps. Rechargez-la, puis recommencez.' },
  429: { titre: 'Trop de requêtes', message: 'Vous avez fait trop de tentatives en peu de temps. Patientez une minute avant de réessayer.' },
  500: { titre: 'Erreur du serveur', message: 'Un problème est survenu de notre côté. Réessayez dans quelques instants ; s’il persiste, prévenez le support.' },
  503: { titre: 'Service en maintenance', message: 'Le service est momentanément indisponible. Il sera de retour dans quelques minutes.' },
};

export const TEXTE_ERREUR_PAR_DEFAUT: TexteErreur = { titre: 'Une erreur est survenue', message: 'La page n’a pas pu s’afficher. Réessayez, ou revenez à l’accueil.' };

/** Texte d'un code d'erreur : celui de la table, sinon le texte générique. */
export function textesErreur(code: number): TexteErreur {
  return Object.hasOwn(TEXTES_ERREUR, code) ? TEXTES_ERREUR[code as CodeErreur] : TEXTE_ERREUR_PAR_DEFAUT;
}
