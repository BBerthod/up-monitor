import type { ReactNode } from 'react';
import { BarreOnglets } from './BarreOnglets';
import { BoutonRecherche } from './BoutonRecherche';
import { EnTete } from './EnTete';
import { EnTeteMobile } from './EnTeteMobile';
import { Halos } from './Halos';
import { IndicateurNotifications } from './IndicateurNotifications';
import { LienEvitement } from './LienEvitement';
import { MenuLateral } from './MenuLateral';
import { ReliefTopo } from './ReliefTopo';
import { rendreContenu, type ContenuMenu, type EntreeNav, type LibellesCoque, type NotificationsCoque, type PositionRecherche, type ProduitRadiank } from './types';

export interface CoqueRadiankProps {
  produit: ProduitRadiank;
  entrees: readonly EntreeNav[];
  titre: string;
  rubrique?: string | undefined;
  icone?: ReactNode | undefined;
  sousTitre?: string | undefined;
  rubriques?: readonly string[] | undefined;
  replie?: boolean | undefined;
  /** Rubriques du menu latéral repliables (défaut) ; voir `MenuLateral`. */
  rubriquesRepliables?: boolean | undefined;
  /** Position du déclencheur de recherche ⌘K : au centre de l'en-tête d'ordinateur (défaut), dans le menu latéral ou nulle part. L'en-tête mobile garde sa loupe. */
  recherche?: PositionRecherche | undefined;
  /** Remplace le déclencheur de recherche, dans l'en-tête comme dans le menu. */
  declencheurRecherche?: ContenuMenu | undefined;
  /** Indicateur de notifications des en-têtes (dernier à droite en ordinateur, après la loupe en mobile). Absent, aucun indicateur. */
  notifications?: NotificationsCoque | undefined;
  /** Clic sur l'indicateur de notifications quand `notifications.href` est absent, avec le bouton cliqué. */
  onNotifications?: ((declencheur: HTMLElement) => void) | undefined;
  etiquette?: string | undefined;
  hrefAccueil?: string | undefined;
  libellePlus?: string | undefined;
  plusOuvert?: boolean | undefined;
  plusActif?: boolean | undefined;
  plusControle?: string | undefined;
  libelleEvitement?: string | undefined;
  /** Libellés relayés au menu latéral, à l'en-tête mobile et à la barre d'onglets. */
  libelles?: LibellesCoque | undefined;
  /** Fond : nombre de particules du relief (20 Ecryn, 10 Up) et multiplicateur de sa dérive. Le relief de la coque est en mode `trace` : ces deux props y sont sans effet. */
  particules?: number | undefined;
  amplitude?: number | undefined;
  /** Rétablit les halos derrière le relief (`Halos`). Absent, le fond est uni : relief seul. */
  halos?: boolean | undefined;
  onRechercher?: ((declencheur: HTMLElement) => void) | undefined;
  /** La barre d'onglets garde ses quatre premières entrées ; `onPlus` reçoit le reste, l'application ouvre son menu. */
  onPlus?: ((reste: EntreeNav[]) => void) | undefined;
  /** Sélecteur d'espace du menu latéral. */
  espace?: ContenuMenu | undefined;
  /** Pied du menu latéral : Réglages et bloc compte. */
  pied?: ContenuMenu | undefined;
  /** Actions de l'en-tête (ordinateur et mobile). */
  actions?: ReactNode | undefined;
  /** Photo du compte dans l'en-tête mobile. */
  photo?: ReactNode | undefined;
  children?: ReactNode | undefined;
}

/**
 * Coque d'une page applicative (voir `docs/pages.md`) : relief au fond (halos en option), menu latéral (1024 px et plus), en-tête de page,
 * en-tête compact et barre d'onglets (en dessous), puis le contenu dans `<main id="contenu">`. La visibilité ordinateur ou mobile est
 * purement CSS (`composants.css`) : aucun JavaScript de détection.
 */
export function CoqueRadiank({
  produit, entrees, titre, rubrique, icone, sousTitre, rubriques, replie = false, rubriquesRepliables = true, recherche = 'entete', declencheurRecherche, notifications, onNotifications, etiquette, hrefAccueil = '/', libellePlus, plusOuvert = false, plusActif = false, plusControle,
  libelleEvitement = 'Aller au contenu', libelles, particules = 20, amplitude = 1, halos = false, onRechercher, onPlus, espace, pied, actions, photo, children,
}: CoqueRadiankProps) {
  const indicateur = notifications && (
    <IndicateurNotifications
      nombre={notifications.nombre}
      critique={notifications.critique}
      href={notifications.href}
      libelle={libelles?.notifications}
      libelleNombre={libelles?.nombreNotifications}
      onOuvrir={onNotifications}
    />
  );
  return (
    <div className="rk-coque">
      <div className="rk-fond" aria-hidden="true">
        {halos && <Halos />}
        <ReliefTopo particules={particules} amplitude={amplitude} />
      </div>
      <LienEvitement libelle={libelleEvitement} />
      <MenuLateral produit={produit} entrees={entrees} rubriques={rubriques} replie={replie} rubriquesRepliables={rubriquesRepliables} etiquette={etiquette} hrefAccueil={hrefAccueil} libelles={libelles?.menu} sansRecherche={recherche !== 'menu'} recherche={declencheurRecherche} espace={espace} pied={pied} onRechercher={onRechercher} />
      <div className="rk-coque-colonne">
        <EnTete
          titre={titre}
          rubrique={rubrique}
          icone={icone}
          sousTitre={sousTitre}
          centre={
            recherche === 'entete'
              ? declencheurRecherche !== undefined
                ? rendreContenu(declencheurRecherche, replie)
                : <BoutonRecherche libelle={libelles?.menu?.rechercher ?? libelles?.rechercher ?? 'Rechercher'} onRechercher={onRechercher} />
              : undefined
          }
          actions={
            <>
              <span id="actions-page" className="rk-contents" />
              {actions}
              {indicateur}
            </>
          }
        />
        <EnTeteMobile titre={titre} rubrique={rubrique} produit={produit} hrefAccueil={hrefAccueil} libelleAccueil={libelles?.accueil} libelleRechercher={libelles?.rechercher} onRechercher={onRechercher} actions={actions} notifications={indicateur || undefined} photo={photo} />
        <main id="contenu" className="rk-contenu">
          {children}
        </main>
      </div>
      <BarreOnglets entrees={entrees} libellePlus={libellePlus} libelleNavigation={libelles?.navigation} plusOuvert={plusOuvert} plusActif={plusActif} plusControle={plusControle} onPlus={(reste) => onPlus?.(reste)} />
    </div>
  );
}
