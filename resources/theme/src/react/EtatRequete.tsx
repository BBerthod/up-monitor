import type { ReactNode } from 'react';
import { etatRequete, messageErreur } from '../charte/etat-requete';
import { Alerte } from './Alerte';
import { Bouton } from './Bouton';
import { EtatVide } from './EtatVide';
import { Squelette } from './Squelette';

export interface EtatRequeteProps<T> {
  chargement?: boolean | undefined;
  /** Message, `Error` ou autre valeur d'erreur ; une valeur fausse vaut « pas d'erreur ». */
  erreur?: unknown;
  donnees?: T | null | undefined;
  /** Remplace le critère par défaut (tableau, `Map` ou `Set` sans élément). */
  estVide?: ((donnees: T) => boolean) | undefined;
  /** Titre de l'état vide (« Aucune donnée » par défaut). */
  vide?: string | undefined;
  texteVide?: string | undefined;
  /** Action de l'état vide (boutons). */
  actionVide?: ReactNode;
  libelleChargement?: string | undefined;
  /** Forme du squelette par défaut : `lignes` (texte), `carte` ou `tableau`. */
  squelette?: 'lignes' | 'carte' | 'tableau' | undefined;
  lignesSquelette?: number | undefined;
  /** Remplace le squelette par défaut. */
  contenuChargement?: ReactNode;
  titreErreur?: string | undefined;
  libelleReessayer?: string | undefined;
  /** Sans cette fonction, pas de bouton « Réessayer ». */
  surReessayer?: (() => void) | undefined;
  /** Contenu du succès : un nœud, ou une fonction qui reçoit les données. */
  children?: ReactNode | ((donnees: NonNullable<T>) => ReactNode);
}

function SqueletteParDefaut({ forme, lignes }: { forme: 'lignes' | 'carte' | 'tableau'; lignes: number }) {
  if (forme === 'lignes') return <Squelette forme="texte" lignes={lignes} />;
  if (forme === 'carte') {
    return (
      <div className="carte rk-etat-requete-carte">
        <div className="rk-etat-requete-carte-entete"><Squelette forme="rond" largeur={40} /><Squelette forme="texte" largeur="50%" /></div>
        <Squelette forme="texte" lignes={3} />
      </div>
    );
  }
  return (
    <div className="rk-etat-requete-tableau">
      {Array.from({ length: lignes }, (_, n) => (
        <div key={n} className="rk-etat-requete-tableau-ligne">{[0, 1, 2, 3].map((c) => <Squelette key={c} forme="texte" />)}</div>
      ))}
    </div>
  );
}

/**
 * Affiche les états d'une requête : squelette pendant le chargement, `Alerte` danger avec « Réessayer » en erreur, `EtatVide` sans élément,
 * `children` en succès (nœud, ou fonction qui reçoit les données). L'état se déduit de `chargement`, `erreur` et `donnees` par `etatRequete` : l'erreur prime ;
 * un chargement avec des données déjà là garde le contenu, pose `aria-busy` et un indicateur discret (pas de squelette). Sans donnée, sans erreur et
 * sans chargement, rien ne s'affiche. Le texte « Chargement… » passe par une zone `role="status"` hors de la zone `aria-busy`, annoncée à l'arrivée du
 * chargement seulement (pas à un rafraîchissement). Aucun focus n'est déplacé.
 */
export function EtatRequete<T>({
  chargement = false, erreur, donnees, estVide, vide = 'Aucune donnée', texteVide, actionVide, libelleChargement = 'Chargement…', squelette = 'lignes', lignesSquelette = 3,
  contenuChargement, titreErreur = 'Chargement impossible', libelleReessayer = 'Réessayer', surReessayer, children,
}: EtatRequeteProps<T>) {
  const { etat, rafraichissement } = etatRequete<T>({ chargement, erreur, donnees, estVide });
  const occupe = etat === 'chargement' || rafraichissement;
  let corps: ReactNode = null;
  if (etat === 'chargement') corps = contenuChargement ?? <SqueletteParDefaut forme={squelette} lignes={lignesSquelette} />;
  else if (etat === 'erreur') {
    corps = (
      <Alerte ton="danger" titre={titreErreur} actions={surReessayer ? <Bouton taille="petit" onClick={() => surReessayer()}>{libelleReessayer}</Bouton> : undefined}>
        {messageErreur(erreur)}
      </Alerte>
    );
  } else if (etat === 'vide') corps = <EtatVide titre={vide} texte={texteVide} action={actionVide} />;
  else if (etat === 'succes') corps = typeof children === 'function' ? children(donnees as NonNullable<T>) : children;
  return (
    <div className="rk-etat-requete">
      <div role="status" className="rk-sr">{etat === 'chargement' ? libelleChargement : ''}</div>
      {etat !== 'inactif' && (
        <div className="rk-etat-requete-zone" aria-busy={occupe || undefined}>
          {corps}
          {rafraichissement && <span className="rk-squelette rk-etat-requete-indicateur" aria-hidden="true" />}
        </div>
      )}
    </div>
  );
}
