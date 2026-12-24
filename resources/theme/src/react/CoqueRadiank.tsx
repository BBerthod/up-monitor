import type { ReactNode } from 'react';
import { BarreOnglets } from './BarreOnglets';
import { BoutonRecherche } from './BoutonRecherche';
import { EnTete } from './EnTete';
import { EnTeteMobile } from './EnTeteMobile';
import { IndicateurNotifications } from './IndicateurNotifications';
import { LienEvitement } from './LienEvitement';
import { MenuLateral } from './MenuLateral';
import { type ApplicationCoque, type EtapeFil, type ActionFlottante, rendreContenu, type ContenuMenu, type EntreeNav, type LibellesCoque, type NotificationsCoque, type PositionRecherche, type ProduitRadiank } from './types';

export interface CoqueRadiankProps {
  applications?: readonly ApplicationCoque[] | undefined;
  onApplication?: ((id: string) => void) | undefined;
  fil?: readonly EtapeFil[] | undefined;
  actionFlottante?: ActionFlottante | undefined;
  onActionFlottante?: ((declencheur: HTMLElement) => void) | undefined;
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
  /** Rubriques ouvertes tant que rien n'est mémorisé : `toutes` (défaut) ou `courante` ; voir `MenuLateral`. */
  rubriquesOuvertes?: 'toutes' | 'courante' | undefined;
  /** Position du déclencheur de recherche ⌘K sur ordinateur : en-tête, menu ou aucun. */
  recherche?: PositionRecherche | undefined;
  /** Remplace le déclencheur de recherche, dans l'en-tête comme dans le menu. */
  declencheurRecherche?: ContenuMenu | undefined;
  /** Remplace la loupe de l'en-tête mobile. */
  rechercheMobile?: ReactNode | undefined;
  /** Remplace l’indicateur de notifications dans les deux en-têtes. */
  contenuNotifications?: ReactNode | undefined;
  panneauBascule?: ReactNode | undefined;
  compte?: ReactNode | undefined;
  /** Indicateur de notifications des en-têtes, après la recherche. */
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
  /** Libellés relayés au menu latéral, aux en-têtes et à la barre d'onglets. */
  libelles?: LibellesCoque | undefined;
  onRechercher?: ((declencheur: HTMLElement) => void) | undefined;
  /** La barre d'onglets garde ses quatre premières entrées ; `onPlus` reçoit le reste, l'application ouvre son menu. */
  onPlus?: ((reste: EntreeNav[]) => void) | undefined;
  /** Sélecteur d'espace du menu latéral. */
  espace?: ContenuMenu | undefined;
  /** Pied du menu latéral : Réglages et bloc compte. */
  pied?: ContenuMenu | undefined;
  /** Actions de l'en-tête (ordinateur et mobile). */
  actions?: ReactNode | undefined;
  /** Panneau à droite de la colonne de contenu. */
  panneau?: ReactNode;
  /** Photo du compte dans l'en-tête mobile. */
  photo?: ReactNode | undefined;
  children?: ReactNode | undefined;
}

/**
 * Coque d'une page applicative (voir `docs/pages.md`) : fond uni, menu latéral (1024 px et plus), en-tête de page,
 * en-tête compact et barre d'onglets (en dessous), puis le contenu dans `<main id="contenu">`. La visibilité ordinateur ou mobile est
 * purement CSS (`composants.css`) : aucun JavaScript de détection.
 */
export function CoqueRadiank({
  applications, onApplication, fil, actionFlottante, onActionFlottante,
  produit, entrees, titre, rubrique, icone, sousTitre, rubriques, replie = false, rubriquesRepliables = true,
  rubriquesOuvertes = 'toutes',
  recherche = 'entete', declencheurRecherche, rechercheMobile, contenuNotifications, panneauBascule, compte,
  notifications, onNotifications, etiquette, hrefAccueil = '/', libellePlus, plusOuvert = false, plusActif = false,
  plusControle,
  libelleEvitement = 'Aller au contenu', libelles,
  onRechercher, onPlus, espace, pied, actions, panneau, photo, children,
}: CoqueRadiankProps) {
  const cloche = contenuNotifications !== undefined ? contenuNotifications : notifications && (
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
      <LienEvitement libelle={libelleEvitement} />
      <MenuLateral applications={applications} libelleApplications={libelles?.applications} libelleApplicationIndisponible={libelles?.applicationIndisponible} onApplication={onApplication} produit={produit} entrees={entrees} rubriques={rubriques} replie={replie} rubriquesRepliables={rubriquesRepliables} rubriquesOuvertes={rubriquesOuvertes} etiquette={etiquette} hrefAccueil={hrefAccueil} libelles={libelles?.menu} sansRecherche={recherche !== 'menu'} recherche={declencheurRecherche} espace={espace} pied={pied} onRechercher={onRechercher} />
      <div className="rk-coque-colonne">
        <EnTete
          fil={fil}
          libelleFilAriane={libelles?.filAriane}
          titre={titre}
          rubrique={rubrique}
          icone={icone}
          sousTitre={sousTitre}
          recherche={
            recherche === 'entete'
              ? declencheurRecherche !== undefined
                ? rendreContenu(declencheurRecherche, replie)
                : <BoutonRecherche
                    libelle={libelles?.menu?.rechercher ?? libelles?.rechercher ?? 'Rechercher ou lancer…'}
                    onRechercher={onRechercher}
                  />
              : undefined
          }
          actions={
            <>
              <span id="actions-page" className="rk-contents" />
              {actions}
            </>
          }
          notifications={cloche}
          panneauBascule={panneauBascule}
          compte={compte}
        />
        <EnTeteMobile
          fil={fil} libelleFilAriane={libelles?.filAriane} titre={titre} rubrique={rubrique} produit={produit}
          hrefAccueil={hrefAccueil} libelleAccueil={libelles?.accueil} libelleRechercher={libelles?.rechercher}
          onRechercher={onRechercher} actions={actions} recherche={rechercheMobile}
          notifications={cloche} panneauBascule={panneauBascule} photo={photo}
        />
        <main id="contenu" className="rk-contenu">
          {children}
        </main>
      </div>
      {panneau}
      <BarreOnglets actionFlottante={actionFlottante} onActionFlottante={onActionFlottante} entrees={entrees} libellePlus={libellePlus} libelleNavigation={libelles?.navigation} plusOuvert={plusOuvert} plusActif={plusActif} plusControle={plusControle} onPlus={(reste) => onPlus?.(reste)} />
    </div>
  );
}
