import type { ReactNode } from 'react';
import type { NomIcone } from '../charte/icones';
import type { MarqueRadiank } from '../charte/logo';
import type { TeinteProjet } from '../charte/jetons';

export type ApplicationCoque = {
  id: string;
  nom: string;
  href?: string | undefined;
  courante?: boolean | undefined;
  indisponible?: boolean | undefined;
  mention?: string | undefined;
  icone?: EntreeNav['icone'] | undefined;
  teinte?: TeinteProjet | undefined;
};
export type EtapeFil = { libelle: string; href?: string | undefined };
export type ActionFlottante = { libelle: string; icone?: EntreeNav['icone'] | undefined; href?: string | undefined };

/** Une entrée de navigation : menu latéral et barre d'onglets se construisent par données. */
export type EntreeNav = {
  libelle: string;
  href: string;
  /** Pictogramme de l'application. Il reçoit une boîte de 16 ou 20 px (`.rk-icone`) : le SVG doit prendre `width="100%"` et `height="100%"`. */
  icone?: ReactNode | undefined;
  badge?: number | undefined;
  /** Texte annoncé aux lecteurs d'écran à la place du nombre (par exemple « 3 questions à vérifier »). Le nombre visible est alors masqué (`aria-hidden`). */
  libelleBadge?: string | undefined;
  /** Le badge signale quelque chose d'urgent (couleur d'erreur, annoncé « critique »). */
  critique?: boolean | undefined;
  rubrique?: string | undefined;
};

/** Produit d'une coque : les marques de la charte (`MarqueRadiank`), Radiank compris. */
export type ProduitRadiank = MarqueRadiank;

/** Où la coque place le déclencheur de recherche : au centre de l'en-tête d'ordinateur, dans le menu latéral, ou nulle part. */
export type PositionRecherche = 'entete' | 'menu' | 'aucune';

export type OptionEspace = {
  valeur: string;
  libelle: string;
  /** Ligne secondaire sous le libellé (liste). */
  secondaire?: string | undefined;
  /** Pastille de couleur devant le libellé (valeur CSS, de préférence une `var(--…)`). Prime sur `pictogramme`. */
  pastille?: string | undefined;
  /** Nom d'un pictogramme interne devant le libellé. */
  pictogramme?: string | undefined;
};

/** Action propre à l'application, avec le même type d'icône que la navigation. */
export type ActionCompte = {
  cle: string;
  libelle: string;
  icone?: EntreeNav['icone'];
  href?: string | undefined;
  danger?: boolean | undefined;
};

export type LibellesBlocCompte = {
  compte: string;
  ouvrir: string;
  apparence: string;
  clair: string;
  sombre: string;
  systeme: string;
  monCompte: string;
  deconnexion: string;
};

/** Libellés de la coque, relayés à ses composants ; absents, les libellés français par défaut s'appliquent. */
export type LibellesCoque = {
  /** Noms accessibles du fil d'Ariane et du sélecteur d'applications, et mention d'indisponibilité par défaut. */
  filAriane?: string | undefined;
  applications?: string | undefined;
  applicationIndisponible?: string | undefined;
  /** Libellés du menu latéral (voir `MenuLateral`). */
  menu?: Partial<{ menu: string; navigation: string; rechercher: string; accueil: string; critique: string }> | undefined;
  /** Nom accessible du lien d'accueil de l'en-tête mobile. */
  accueil?: string | undefined;
  /** Nom accessible du bouton de recherche de l'en-tête mobile. */
  rechercher?: string | undefined;
  /** Nom accessible de la barre d'onglets. */
  navigation?: string | undefined;
  /** Nom accessible de l'indicateur de notifications sans notification (« Notifications »). */
  notifications?: string | undefined;
  /** Nom accessible de l'indicateur avec `n` notifications (« n notifications »). */
  nombreNotifications?: ((nombre: number) => string) | undefined;
};

/** Notifications de la coque : l'indicateur de l'en-tête (voir `IndicateurNotifications`). Absent, aucun indicateur. */
export type NotificationsCoque = { nombre?: number | undefined; critique?: boolean | undefined; href?: string | undefined };

export type TailleModale = 'petite' | 'moyenne' | 'large';

/** Largeur du `PanneauLateral` sur ordinateur : 360 px (`etroite`) ou 480 px (`moyenne`). */
export type LargeurPanneauLateral = 'etroite' | 'moyenne';
export type CotePanneauLateral = 'droite' | 'gauche';

/** D'où vient une demande de fermeture de l'utilisateur : touche Échap, clic sur le voile ou bouton de fermeture. */
export type OrigineFermetureModale = 'echap' | 'voile' | 'bouton';

export type EtatToast = 'info' | 'succes' | 'alerte' | 'erreur';

/** Action facultative d'une notification : un bouton (`surClic`, qui s'exécute) ou un lien (`href`, rendu par le mécanisme de liens). Dans les deux cas, le clic retire la notification. */
export type ActionToast = { libelle: string; surClic: () => void; href?: undefined } | { libelle: string; href: string; surClic?: undefined };

/** Ce que l'on passe à `ajouter` : `duree` en millisecondes, `0` pour une notification persistante (par défaut 5000, et 0 pour une erreur). */
export type NouveauToast = {
  message: string;
  /** Titre en graisse moyenne, au-dessus du message. */
  titre?: string | undefined;
  etat?: EtatToast | undefined;
  duree?: number | undefined;
  action?: ActionToast | undefined;
  /** Appelé une fois au retrait, sauf par le bouton d’action ; jamais au démontage. */
  surFermeture?: (() => void) | undefined;
};

export type Toast = { id: number; message: string; titre?: string | undefined; etat: EtatToast; duree: number; action?: ActionToast | undefined; surFermeture?: (() => void) | undefined };

export type PositionInfobulle = 'haut' | 'bas' | 'gauche' | 'droite';

export type FormeSquelette = 'texte' | 'bloc' | 'rond';

/** Contenu fourni en nœud, ou en fonction de l'état du menu (équivalent des slots à portée de la version Vue). */
export type ContenuMenu = ReactNode | ((etat: { replie: boolean }) => ReactNode);

export const rendreContenu = (contenu: ContenuMenu, replie: boolean): ReactNode => (typeof contenu === 'function' ? contenu({ replie }) : contenu);

/** Fusionne des noms de classe en ignorant les valeurs vides. */
export function classes(...noms: (string | false | null | undefined)[]): string | undefined {
  const liste = noms.filter((n): n is string => typeof n === 'string' && n !== '');
  return liste.length > 0 ? liste.join(' ') : undefined;
}

// Types communs aux boutons et aux contrôles de formulaire.
export type VarianteBouton = 'primaire' | 'sombre' | 'secondaire' | 'discret' | 'danger';
export type TailleChamp = 's' | 'm';

export type TailleBouton = 'petit' | 'moyen' | 'large';
export type OptionFormulaire = { valeur: string; libelle: string; desactive?: boolean | undefined };
export type { OptionCombobox, FiltreCombobox } from '../charte/combobox';
/** Une commande de `PaletteCommandes`. `raccourci` : une touche par entrée (`['⌘', 'K']`), affichée en `<kbd>`. */
export type CommandePalette = {
  id: string;
  libelle: string;
  groupe?: string | undefined;
  raccourci?: readonly string[] | undefined;
  description?: string | undefined;
  /** Mots cherchés en plus du libellé, jamais affichés. */
  motsCles?: readonly string[] | undefined;
  desactive?: boolean | undefined;
  /** Icône du catalogue, décorative, avant le libellé. */
  icone?: NomIcone | undefined;
  /** Après `surExecution`, la palette reste ouverte et le focus reste dans le champ (récent qui remplit la recherche, par exemple). */
  garderOuvert?: boolean | undefined;
  surExecution: () => void;
};
export type ChampProps = {
  libelle: string;
  aide?: string | undefined;
  erreur?: string | undefined;
  facultatif?: boolean | undefined;
  /** Texte du repère `facultatif` (« (facultatif) » par défaut). */
  libelleFacultatif?: string | undefined;
  desactive?: boolean | undefined;
};

/** Colonne d'un tableau natif ; les données restent ordonnées par l'application. */
export type ColonneTableau<T = Record<string, unknown>> = {
  cle: string;
  libelle: string;
  alignement?: 'gauche' | 'droite' | undefined;
  numerique?: boolean | undefined;
  triable?: boolean | undefined;
  largeur?: string | undefined;
  tronquee?: boolean | undefined;
  principale?: boolean | undefined;
  collante?: boolean | undefined;
  rendu?: ((ligne: T) => ReactNode) | undefined;
};

export type TriTableau = { cle: string; sens: 'asc' | 'desc' };
export type CleTableau = string | number;

export type TableauProps<T> = {
  colonnes: readonly ColonneTableau<T>[];
  lignes: readonly T[];
  cleLigne: ((ligne: T) => CleTableau) | Extract<keyof T, string>;
  libelle: string;
  tri?: TriTableau | null | undefined;
  legende?: string | undefined;
  legendeVisible?: boolean | undefined;
  compact?: boolean | undefined;
  collant?: boolean | undefined;
  premiereCollante?: boolean | undefined;
  hauteurMax?: string | undefined;
  largeurMin?: string | undefined;
  disposition?: 'auto' | 'fixe' | undefined;
  empilerMobile?: boolean | undefined;
  chargement?: boolean | undefined;
  lignesSquelette?: number | undefined;
  vide?: string | undefined;
  selection?: readonly CleTableau[] | undefined;
  ligneCliquable?: boolean | undefined;
  onTri?: ((tri: TriTableau | null) => void) | undefined;
  onLigne?: ((ligne: T) => void) | undefined;
  pied?: ReactNode | undefined;
  /** Lignes de totaux, rendues dans un `<tfoot>` de la table (`<tr>` et cellules fournies par l'appelant). */
  totaux?: ReactNode | undefined;
};

/** Un onglet du panneau droit (identifiant unique dans la liste). */
export type OngletPanneau = { id: string; libelle: string; compte?: number | undefined };

export type PanneauOngletsProps = {
  /** Identifiant de l’aside, cible de l’aria-controls du bouton de bascule. */
  id?: string | undefined;
  onglets?: readonly OngletPanneau[] | undefined;
  actif: string;
  ouvert: boolean;
  onActif: (id: string) => void;
  onOuvert: (ouvert: boolean) => void;
  panneaux: Record<string, ReactNode> | ((id: string) => ReactNode);
  libelle?: string | undefined;
  libelleFermer?: string | undefined;
  /** Résout le déclencheur à refocaliser après la fermeture. */
  retourFocus?: (() => HTMLElement | null | undefined) | undefined;
};

/** Un onglet de `Onglets`. */
export type OngletDonnee = { id: string; libelle: string; compte?: number | string | undefined; desactive?: boolean | undefined };

export type OngletsProps = {
  onglets: readonly OngletDonnee[];
  libelle: string;
  /** Identifiant de l'onglet sélectionné. */
  valeur?: string | undefined;
  onChange?: ((id: string) => void) | undefined;
  /** À `false`, seule la liste est rendue : le contenu est routé ailleurs. */
  panneau?: boolean | undefined;
  /** Contenu du panneau de l'onglet actif : un nœud, ou une fonction de l'identifiant actif. */
  children?: ReactNode | ((id: string) => ReactNode) | undefined;
};
