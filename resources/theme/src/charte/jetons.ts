/**
 * Jetons de la charte Radiank, version TypeScript. Ils doublent `charte.css` (un test garde les deux alignés) :
 * le CSS sert les pages, le TS sert ce qui ne lit pas les variables CSS (ECharts, canvas, génération de fichiers).
 */

/**
 * Vert prairie, couleur historique de la marque (`--vert`). Il n'est plus l'accent depuis le passage à l'or, ni le point du logo, qui lit
 * `--accent-trait` : l'accent se lit dans `accent`, `accentTrait` et `accentPlein`. Décor uniquement en clair : trop clair pour du texte.
 */
export const VERT_MARQUE = '#65C85A';

export type JetonsTheme = {
  fond: string;
  verre: string;
  verreFlottant: string;
  /** Verre dense du menu latéral et de la barre d'onglets. */
  verreFort: string;
  verreLumiere: string;
  reliefOpacite: string;
  particulesOpacite: string;
  verreRepli: string;
  flouVerre: string;
  flouFlottant: string;
  saturationVerre: string;
  saturationFlottant: string;
  verreReflet: string;
  ombreFlottante: string;
  voile: string;
  /** Voile des surcouches qui laissent la page lisible derrière elles (la feuille « Plus ») : même noir que `voile`, moins opaque. */
  voileLeger: string;
  /** Ombre des cartes en verre. */
  ombreCarte: string;
  /** Ombre des cartes soulevées, au survol ou pendant la saisie. */
  ombreElevee: string;
  /** Opacité des halos derrière le relief : 0,20 en sombre, 0,28 en clair. */
  halosOpacite: string;
  /** Bord clair du verre (distinct du filet `bord`). */
  bordVerre: string;
  /** Fond de survol et de lien actif. */
  survol: string;
  /** Texte secondaire de rubriques et de repères, 4,5:1 sur fond et surfaces. */
  faible: string;
  /** États décoratifs (points, encoches, barres) : 3:1 seulement, jamais pour du texte. Le vert dit le succès, l'orange l'alerte, le rouge l'erreur ; aucun ne reprend l'or de l'accent. */
  etatOk: string;
  etatAvert: string;
  etatErreur: string;
  info: string;
  violet: string;
  surface: string;
  surface2: string;
  /** Fond des surcouches posées au-dessus du contenu (feuille « Plus », menu du compte) : en sombre, un cran plus claire que `surface` ; en clair, la surface pleine des menus (`verreRepli`). */
  surfaceElevee: string;
  /** Filet de séparation. */
  bord: string;
  bordChamp: string;
  texte: string;
  doux: string;
  /** Texte doux posé sur un aplat plein de la couleur du relief (le nom date du relief vert), 4,5:1 même sous le verre éclairci. */
  douxSurVert: string;
  /** Or du texte et des liens : 4,5:1 sur fond, surfaces, verre et fond teinté d'accent. */
  accent: string;
  surAccent: string;
  /**
   * Or des éléments porteurs de sens non textuels (anneau de focus, anneaux, courbes, pictogrammes, encoches, traits actifs, bordure du
   * bouton et des cases cochées) : 3:1 sur fond et surfaces. Égal à `accent` en sombre ; plus vif que lui en clair.
   */
  accentTrait: string;
  /**
   * Aplat d'accent (case cochée, interrupteur actif, pastille de compteur) : 4,5:1 avec `surAccentPlein`. En clair, il ne tient pas 3:1
   * sur la surface : sa bordure en `accentTrait` porte la limite. Le bouton primaire n'en fait plus partie : il est en `action`.
   */
  accentPlein: string;
  /** Texte posé sur `accentPlein` et sur tout le dégradé `accentMetal`. */
  surAccentPlein: string;
  /** Arrêt clair du reflet métal (`accentMetal`). */
  accentReflet: string;
  /** Arrêt profond du reflet métal (`accentMetal`), le plus sombre du dégradé. */
  accentProfond: string;
  /**
   * Reflet métal : dégradé vertical (`180deg`) à trois arrêts, reflet en haut, plein au milieu, profond en bas. Publié, mais le bouton
   * primaire ne le lit plus (il est en `action`) ; en sombre il sert à l'encoche d'accent. Jamais sur du texte, les lignes du fond, la
   * pastille de compteur, les anneaux, les courbes ni les pictogrammes.
   */
  accentMetal: string;
  /** Ancien survol du bouton primaire (reflet éclairé). Publié pour les applications qui le lisent ; le bouton primaire survolé est en `actionSurvol`. */
  accentSurvol: string;
  /** Ancien appui du bouton primaire (aplat d'or plus sombre). Publié pour les applications qui le lisent ; le bouton primaire pressé est en `actionPresse`. */
  accentPresse: string;
  /**
   * Aplat du bouton primaire, « encre » : presque noir en clair, presque blanc en sombre. L'or ne le porte plus : il reste aux éléments
   * qui signalent (focus, onglet actif, liens, cases et interrupteur cochés). 4,5:1 avec `surAction`, 3:1 sur fond, surface et carte.
   */
  action: string;
  /** Survol du bouton primaire : l'encre éclaircie en clair, poussée au blanc en sombre. 4,5:1 avec `surAction`. */
  actionSurvol: string;
  /** Appui du bouton primaire : l'encre à son extrême, plus noire en clair, plus grise en sombre. 4,5:1 avec `surAction`. */
  actionPresse: string;
  /** Texte posé sur `action` et ses états. */
  surAction: string;
  accentFond: string;
  accentVoile: string;
  danger: string;
  dangerFond: string;
  succes: string;
  succesFond: string;
  alerte: string;
  alerteFond: string;
  /** Anneau de focus : 3:1 au moins sur fond, surface et carte. En clair, plus foncé que `accentTrait` (5,2:1 sur le fond) ; égal à lui en sombre. */
  focus: string;
  traitRelief: string;
  /**
   * Palette catégorielle de 8 couleurs, même ordre de familles dans les deux thèmes (or, bleu, orange, violet, sarcelle, rose, vert, ardoise).
   * La première est l'or de l'accent (`accentTrait`) ; les autres restent à distance de l'or, de l'alerte et de l'erreur.
   */
  graph: readonly string[];
};

export const JETONS_CLAIR: JetonsTheme = {
  fond: '#e9ece6',
  verre: 'rgba(255, 255, 255, 0.70)',
  verreFlottant: 'rgba(240, 242, 238, 0.90)',
  verreLumiere: 'linear-gradient(140deg, rgba(255, 255, 255, 0.70), rgba(255, 255, 255, 0.16) 60%)',
  reliefOpacite: '0.24',
  particulesOpacite: '0.18',
  verreRepli: '#f1f3ef',
  flouVerre: '10px',
  flouFlottant: '28px',
  saturationVerre: '160%',
  saturationFlottant: '190%',
  verreReflet: 'inset 0 1px 0 rgba(255, 255, 255, 0.95), 0 0 0 1px rgba(20, 30, 25, 0.06)',
  ombreFlottante: '0 8px 32px rgba(0, 0, 0, 0.08)',
  voile: 'rgba(0, 0, 0, 0.4)',
  voileLeger: 'rgba(0, 0, 0, 0.2)',
  ombreCarte: '0 1px 2px rgba(30, 45, 35, 0.06), 0 8px 24px rgba(30, 45, 35, 0.07)',
  ombreElevee: '0 16px 36px rgba(15, 23, 16, 0.18)',
  halosOpacite: '0.28',
  bordVerre: 'rgba(255, 255, 255, 0.80)',
  survol: 'rgba(20, 30, 25, 0.08)',
  faible: '#5f6461',
  etatOk: '#1f8a4c',
  etatAvert: '#b74d02',
  etatErreur: '#cc2244',
  verreFort: 'rgba(255, 255, 255, 0.74)',
  info: '#2459a3',
  violet: '#71388f',
  surface: '#dde1da',
  surface2: '#eef1ec',
  surfaceElevee: '#f1f3ef',
  bord: 'rgba(20, 30, 25, 0.10)',
  bordChamp: '#757575',
  texte: '#141816',
  doux: '#555c58',
  douxSurVert: '#555c58',
  accent: '#7f5a00',
  surAccent: '#efefef',
  accentTrait: '#a67700',
  accentPlein: '#cf9c00',
  surAccentPlein: '#000000',
  accentReflet: '#e8b92e',
  accentProfond: '#c08e00',
  accentMetal: 'linear-gradient(180deg, #e8b92e 0%, #cf9c00 50%, #c08e00 100%)',
  accentSurvol: 'linear-gradient(180deg, #ffc936 0%, #f8bb00 50%, #e6ad00 100%)',
  accentPresse: '#b68103',
  action: '#1b211e',
  actionSurvol: '#2c3430',
  actionPresse: '#0a0d0c',
  surAction: '#f4f6f2',
  accentFond: '#f9e1a8',
  accentVoile: '#f3ead2',
  danger: '#a8183c',
  dangerFond: '#f6c3cd',
  succes: '#186a3b',
  succesFond: '#cfe9d7',
  alerte: '#8f3000',
  alerteFond: '#ffd0a3',
  focus: '#7f5a00',
  traitRelief: '#b98a00',
  graph: ['#A67700', '#337BD0', '#AA4429', '#824B98', '#208884', '#AB3A5D', '#3D892A', '#576477'],
};

export const JETONS_SOMBRE: JetonsTheme = {
  fond: '#07090a',
  verre: 'rgba(18, 22, 20, 0.64)',
  verreFlottant: 'rgba(12, 15, 14, 0.94)',
  verreLumiere: 'linear-gradient(140deg, rgba(255, 255, 255, 0.09), rgba(255, 255, 255, 0.015) 55%)',
  reliefOpacite: '0.28',
  particulesOpacite: '0.42',
  verreRepli: '#121614',
  flouVerre: '10px',
  flouFlottant: '20px',
  saturationVerre: '160%',
  saturationFlottant: '160%',
  verreReflet: 'inset 0 1px 0 rgba(255, 255, 255, 0.14)',
  ombreFlottante: '0 24px 60px rgba(0, 0, 0, 0.6)',
  voile: 'rgba(0, 0, 0, 0.6)',
  voileLeger: 'rgba(0, 0, 0, 0.4)',
  ombreCarte: '0 1px 2px rgba(0, 0, 0, 0.30), 0 10px 28px rgba(0, 0, 0, 0.32)',
  ombreElevee: '0 20px 50px rgba(0, 0, 0, 0.45)',
  halosOpacite: '0.20',
  bordVerre: 'rgba(255, 255, 255, 0.12)',
  survol: 'rgba(255, 255, 255, 0.08)',
  faible: '#838884',
  etatOk: '#62d68f',
  etatAvert: '#ff661a',
  etatErreur: '#ff3d5e',
  verreFort: 'rgba(12, 15, 14, 0.68)',
  info: '#8bb9ff',
  violet: '#c6a2e6',
  surface: '#121614',
  surface2: '#1b201e',
  surfaceElevee: '#1b201e',
  bord: 'rgba(255, 255, 255, 0.09)',
  bordChamp: '#7a7a7a',
  texte: '#e9ebe8',
  doux: '#9aa09c',
  douxSurVert: '#c0c6c2',
  accent: '#f8c93a',
  surAccent: '#000000',
  accentTrait: '#f8c93a',
  accentPlein: '#f8c93a',
  surAccentPlein: '#000000',
  accentReflet: '#ffde75',
  accentProfond: '#dba400',
  accentMetal: 'linear-gradient(180deg, #ffde75 0%, #f8c93a 50%, #dba400 100%)',
  accentSurvol: 'linear-gradient(180deg, #ffe298 0%, #ffd870 50%, #f4ba00 100%)',
  accentPresse: '#d69c03',
  action: '#e9ebe8',
  actionSurvol: '#ffffff',
  actionPresse: '#c9cdc8',
  surAction: '#0e1110',
  accentFond: '#32280a',
  accentVoile: '#282519',
  danger: '#ff5470',
  dangerFond: '#3d1022',
  succes: '#62d68f',
  succesFond: '#16301f',
  alerte: '#ff661a',
  alerteFond: '#33190b',
  focus: '#f8c93a',
  traitRelief: '#f8c93a',
  graph: ['#F8C93A', '#3E9AFD', '#DE9463', '#D2A5F4', '#5AC6BC', '#F46D97', '#68BE32', '#91A4B7'],
};

export const JETONS = { clair: JETONS_CLAIR, sombre: JETONS_SOMBRE } as const;

export type ModeCharte = keyof typeof JETONS;

/** Familles de polices de la charte (IBM Plex Sans pour le texte, IBM Plex Mono pour les chiffres, codes et dates techniques). */
export const POLICES = {
  sans: "'IBM Plex Sans', ui-sans-serif, system-ui, -apple-system, 'SF Pro Text', 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif",
  mono: "'IBM Plex Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace",
} as const;

/** Teintes décoratives et variantes texte reprises de la charte des indicateurs. Le vert y reste une teinte parmi d'autres : ses variantes texte sont l'ancien accent, l'accent est désormais l'or. */
export const TEINTES_SOURDES = {
  vert: '#65C85A', ardoise: '#4A6B82', ocre: '#B88B4A', prune: '#7A4E6D', terreCuite: '#9E473B',
} as const;
export const COULEURS_TEXTE_TUILE = {
  vert: { sombre: '#A0EF96', clair: '#2E6827' },
  ardoise: { sombre: '#A3BDCF', clair: '#355063' },
  ocre: { sombre: '#D6B584', clair: '#755526' },
  prune: { sombre: '#C3A0B9', clair: '#624058' },
  terreCuite: { sombre: '#D79B90', clair: '#74362C' },
} as const;
/** Dimensions communes aux motifs CSS, en pixels sauf indication contraire. */
export const MOTIFS = {
  rayonCarte: 8, rayonEtiquette: 4, icone: 44, iconeOpacite: 0.22,
  miniDonut: 48, anneau: 5, jaugeRayon: 80, jaugeAnneau: 16,
  apparitionMs: 420, cascadeMs: 50, cascadeMax: 7, maconnerieMs: 420,
  courbeMaconnerie: 'cubic-bezier(.2,.8,.2,1)',
} as const;

/** Rayons faibles du langage commun Ecryn et Up, en pixels (variables CSS `--rayon-*`). Plus de pilules. */
export const RAYONS = { carte: 8, controle: 6, pastille: 4, logo: 7, plein: 999 } as const;

/** Catégories des encoches (`--categorie-1` à `--categorie-5`), identiques dans les deux modes. */
export const CATEGORIES = ['#39818A', '#B88B4A', '#4A6B82', '#8A5A7A', '#5F9E57'] as const;
/** Bleu du halo en bas à gauche (`--halo-bleu`). */
export const HALO_BLEU = '#3B6B8F';

/**
 * Échelles communes : tailles et espacements en pixels, durées en millisecondes. `2xs` (11 px) est réservée aux métadonnées et aux
 * compteurs, jamais au corps : le plancher du texte reste `xs` (12 px).
 */
export const TAILLES = { '2xs': 11, xs: 12, s: 13, m: 15, l: 17, xl: 20, '2xl': 24, '3xl': 30, corps: 14 } as const;
/** Interligne du texte courant (`--interligne-corps`), sans unité. */
export const INTERLIGNE_CORPS = 1.5;
/** Interlignes sans unité (`--interligne-*`) ; `corps` est `INTERLIGNE_CORPS`. */
export const INTERLIGNES = { serre: 1, valeur: 1.1, titre: 1.25, etiquette: 1.3, compact: 1.4, corps: INTERLIGNE_CORPS, ample: 1.6 } as const;
/** Graisses servies par `src/fonts` (`--graisse-*`) : IBM Plex Sans en 400, 500 et 600, IBM Plex Mono en 400 et 500. */
export const GRAISSES = { normale: 400, moyenne: 500, 'semi-grasse': 600 } as const;
export const ESPACES = { 1: 4, 2: 8, 3: 12, 4: 16, 5: 24, 6: 32, 7: 48 } as const;
/** `pulsation` : cycle des attentes (squelette, et chargement du bouton en mouvement réduit). */
export const DUREES = { rapide: 150, normale: 200, lente: 420, pulsation: 1600 } as const;
/**
 * Points de rupture en pixels, bornes basses : `min-width: <valeur>px` vers le haut, `max-width: <valeur - 1>px` vers le bas. Une variable
 * CSS ne se lit pas dans `@media` : le CSS écrit la valeur, Tailwind 4 la reçoit en `--breakpoint-*` (en rem, comme ses défauts).
 */
export const POINTS_RUPTURE = { '2xs': 360, xs: 480, sm: 640, md: 768, lg: 1024, xl: 1280, '2xl': 1536 } as const;
export const COURBE_SORTIE = 'cubic-bezier(0.2, 0.8, 0.2, 1)' as const;
export const PLANS = { collant: 20, menu: 30, flottant: 50, 'menu-contextuel': 55, modale: 60, toast: 70 } as const;
export const DIMENSIONS = { largeurMenu: 248, hauteurEntete: 72, hauteurEnteteCompacte: 60, hauteurOnglets: 56, hauteurControleS: 28, hauteurControle: 36, hauteurControleL: 44, focusEpaisseur: 2, focusDecalage: 2 } as const;
/** Tailles du composant `Icone` en pixels (`--icone-*`) ; `md` est la taille par défaut. */
export const TAILLES_ICONE = { xs: 12, sm: 16, md: 20, lg: 24, xl: 32 } as const;
export type TailleIcone = keyof typeof TAILLES_ICONE;
export const ENCOCHES = { carte: { largeur: 4, hauteur: '80%' }, ligne: { largeur: 3, hauteur: 20 } } as const;
