/** État d'affichage d'une requête : `inactif` (rien demandé, rien reçu), `chargement`, `erreur`, `vide` (reçu, sans élément) ou `succes`. */
export type EtatRequete = 'inactif' | 'chargement' | 'erreur' | 'vide' | 'succes';

export interface EntreesEtatRequete<T = unknown> {
  /** Une requête est en cours (première ou suivante). */
  chargement?: boolean | undefined;
  /** Message, `Error` ou toute valeur d'erreur ; une valeur fausse (`null`, `undefined`, `false`, `''`) vaut « pas d'erreur ». */
  erreur?: unknown;
  /** Dernières données reçues ; `null` et `undefined` valent « rien reçu ». */
  donnees?: T | null | undefined;
  /** Décide si les données reçues sont vides ; par défaut, un tableau sans élément, une `Map` ou un `Set` sans entrée. */
  estVide?: ((donnees: T) => boolean) | undefined;
}

export interface ResultatEtatRequete {
  etat: EtatRequete;
  /** Une requête est en cours alors que des données sont déjà là : on garde le contenu (`succes` ou `vide`) au lieu d'un squelette. */
  rafraichissement: boolean;
}

const videParDefaut = (donnees: unknown): boolean =>
  Array.isArray(donnees) ? donnees.length === 0 : donnees instanceof Map || donnees instanceof Set ? donnees.size === 0 : false;

/**
 * Déduit l'état d'affichage d'une requête. L'erreur prime. Un chargement sans donnée est `chargement` ; avec des données déjà
 * présentes, l'état reste celui des données (`succes` ou `vide`) et `rafraichissement` vaut `true`. Sans erreur, sans chargement
 * et sans donnée, l'état est `inactif`.
 */
export function etatRequete<T>({ chargement = false, erreur, donnees, estVide = videParDefaut }: EntreesEtatRequete<T>): ResultatEtatRequete {
  if (erreur) return { etat: 'erreur', rafraichissement: false };
  const recues = donnees !== undefined && donnees !== null;
  if (!recues) return { etat: chargement ? 'chargement' : 'inactif', rafraichissement: false };
  return { etat: estVide(donnees) ? 'vide' : 'succes', rafraichissement: chargement };
}

/** Texte à montrer pour une erreur : la chaîne elle-même, le `message` d'une `Error` (ou d'un objet qui en porte un), sinon `repli`. */
export function messageErreur(erreur: unknown, repli = 'Une erreur est survenue.'): string {
  if (typeof erreur === 'string' && erreur.trim() !== '') return erreur;
  if (typeof erreur === 'object' && erreur !== null && 'message' in erreur && typeof erreur.message === 'string' && erreur.message.trim() !== '') return erreur.message;
  return repli;
}
