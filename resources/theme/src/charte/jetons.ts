/**
 * Jetons de la charte Radiank, version TypeScript. Ils doublent `charte.css` (un test garde les deux alignés) :
 * le CSS sert les pages, le TS sert ce qui ne lit pas les variables CSS (canvas, génération de fichiers).
 */

/**
 * Vert prairie, couleur historique de la marque (aucune variable CSS ne le porte). Il n'est plus l'accent depuis
 * le passage à l'or, ni le point du logo, qui lit `--accent-trait` : l'accent se lit dans `accent`, `accentTrait`
 * et `accentPlein`. Trop clair pour du texte en clair.
 */
export const VERT_MARQUE = '#65C85A';

/** Les six teintes de projet de la charte 1.0, dans l'ordre de la palette des graphiques. Variables CSS `--teinte-<nom>` et `-texte`. */
export const TEINTES_PROJET = ['or', 'ciel', 'corail', 'sauge', 'lilas', 'ardoise'] as const;
export type TeinteProjet = (typeof TEINTES_PROJET)[number];
/** Une teinte de projet dans un thème : aplat et texte (4,5:1 sur l'aplat à 10 % sur la surface, son fond pâle). */
export type Teinte = { aplat: string; texte: string };

export type JetonsTheme = {
  fond: string;
  ombreFlottante: string;
  voile: string;
  /** Voile des surcouches qui laissent la page lisible derrière elles (la feuille « Plus ») : même noir que `voile`, moins opaque. */
  voileLeger: string;
  /** Ombre des cartes. */
  ombreCarte: string;
  /** Ombre des cartes soulevées, au survol ou pendant la saisie. */
  ombreElevee: string;
  /** Fond de survol et de lien actif. */
  survol: string;
  /** Texte secondaire de rubriques et de repères, 4,5:1 sur fond et surfaces. */
  faible: string;
  /**
   * États décoratifs (points, encoches, barres, icônes) : 3:1 sur le fond, jamais pour du texte. Valeurs de la maquette 1.0 (`--ok-dot`,
   * `--sev-warn`, `--sev-crit`), sauf en clair l'avertissement (`#b7790f` au lieu de `#e0a02a`, 2,04:1) et l'erreur (`#cf3f54` au lieu de
   * `#d9455a`, pour que le blanc du compteur critique y tienne 4,5:1), assombris pour tenir les seuils.
   */
  etatOk: string;
  etatAvert: string;
  etatErreur: string;
  /** Texte de l'état info : texte de la teinte ardoise. */
  info: string;
  /** Surface des cartes, panneaux et champs. */
  surface: string;
  /** Surface teintée : survol, segments, bandeaux et pieds de panneau, contrôles désactivés. */
  surface2: string;
  /** Fond des surimpressions (menus, feuille « Plus », menu du compte) : la surface en clair, un cran plus claire qu'elle en sombre. */
  surfaceElevee: string;
  /** Piste des barres, jauges et sélecteurs (décor, jamais de texte). */
  piste: string;
  /** Filet de séparation. */
  bord: string;
  bordChamp: string;
  texte: string;
  doux: string;
  /** Or du texte et des liens (`--gold-t` de la maquette) : 4,5:1 sur fond, surfaces et fond pâle d'or. */
  accent: string;
  /** Texte posé sur `accent` employé comme fond. */
  surAccent: string;
  /**
   * Or des éléments porteurs de sens non textuels (anneau de focus, anneaux, courbes, pictogrammes, encoches, traits actifs, bordure des
   * cases cochées), `--gold-ink` de la maquette : 3:1 sur fond et surfaces. Égal à `accent` en sombre.
   */
  accentTrait: string;
  /**
   * Aplat d'or `#e3b341` (bouton principal, case cochée, pastille de compteur) : 4,5:1 avec `surAccentPlein`. En clair, il ne tient pas
   * 3:1 sur la surface : il porte toujours un texte foncé, ou sa bordure en `accentTrait` porte la limite.
   */
  accentPlein: string;
  /** Texte posé sur `accentPlein` (`--on-gold` de la maquette). */
  surAccentPlein: string;
  /** Aplat du bouton principal : l'or (`accentPlein`). 4,5:1 avec `surAction`. */
  action: string;
  /** Survol du bouton principal : l'or à 88 % sur la surface, comme l'opacité de la maquette. 4,5:1 avec `surAction`. */
  actionSurvol: string;
  /** Appui du bouton principal : l'or assombri. 4,5:1 avec `surAction`. */
  actionPresse: string;
  /** Texte posé sur `action` et ses états. */
  surAction: string;
  /** Fond pâle d'or (10 % de l'aplat sur la surface) : pastille d'accent. */
  accentFond: string;
  accentVoile: string;
  danger: string;
  dangerFond: string;
  succes: string;
  succesFond: string;
  alerte: string;
  alerteFond: string;
  /** Anneau de focus : `accentTrait`, 3:1 au moins sur fond, surface et carte. */
  focus: string;
  /** Six teintes de projet : aplat (pastilles, graphiques) et texte (4,5:1 sur le fond pâle, soit 10 % de l'aplat sur la surface). */
  teintes: Readonly<Record<TeinteProjet, Teinte>>;
};

export const JETONS_CLAIR: JetonsTheme = {
  fond: '#f4f2ef',
  ombreFlottante: 'none',
  voile: 'rgba(0, 0, 0, 0.4)',
  voileLeger: 'rgba(0, 0, 0, 0.2)',
  ombreCarte: 'none',
  ombreElevee: 'none',
  survol: 'rgba(63, 58, 54, 0.08)',
  faible: '#6f6862',
  etatOk: '#3e9956',
  etatAvert: '#b7790f',
  etatErreur: '#cf3f54',
  info: '#2f5278',
  surface: '#ffffff',
  surface2: '#f4f2ef',
  surfaceElevee: '#ffffff',
  piste: '#e8e4df',
  bord: '#e8e4df',
  bordChamp: '#8c857f',
  texte: '#3f3a36',
  doux: '#6f6862',
  accent: '#7a5d18',
  surAccent: '#ffffff',
  accentTrait: '#8a6a1f',
  accentPlein: '#e3b341',
  surAccentPlein: '#1a1712',
  action: '#e3b341',
  actionSurvol: '#e6bc58',
  actionPresse: '#d4a12e',
  surAction: '#1a1712',
  accentFond: '#fcf7ec',
  accentVoile: '#fcf7ec',
  danger: '#a61b2b',
  dangerFond: '#fde4e6',
  succes: '#2f6b3d',
  succesFond: '#e3f1e6',
  alerte: '#8a5a00',
  alerteFond: '#fbefd2',
  focus: '#8a6a1f',
  teintes: {
    or: { aplat: '#e3b341', texte: '#7a5d18' },
    sauge: { aplat: '#54a68a', texte: '#1f6650' },
    ciel: { aplat: '#4f8fd6', texte: '#245f9e' },
    lilas: { aplat: '#8f7ad6', texte: '#5c46a8' },
    corail: { aplat: '#e0765a', texte: '#a8472d' },
    ardoise: { aplat: '#5b7fa6', texte: '#2f5278' },
  },
};

export const JETONS_SOMBRE: JetonsTheme = {
  fond: '#0b0b0c',
  ombreFlottante: 'none',
  voile: 'rgba(0, 0, 0, 0.6)',
  voileLeger: 'rgba(0, 0, 0, 0.4)',
  ombreCarte: 'none',
  ombreElevee: 'none',
  survol: 'rgba(242, 240, 237, 0.08)',
  faible: '#a7a29c',
  etatOk: '#6fc882',
  etatAvert: '#f1cf8a',
  etatErreur: '#ff8b98',
  info: '#c6cfd8',
  surface: '#161617',
  surface2: '#222224',
  surfaceElevee: '#1c1c1e',
  piste: '#2e2e31',
  bord: 'rgba(255, 255, 255, 0.09)',
  bordChamp: '#77716c',
  texte: '#f2f0ed',
  doux: '#a7a29c',
  accent: '#e3b341',
  surAccent: '#1a1712',
  accentTrait: '#e3b341',
  accentPlein: '#e3b341',
  surAccentPlein: '#1a1712',
  action: '#e3b341',
  actionSurvol: '#caa03c',
  actionPresse: '#d4a12e',
  surAction: '#1a1712',
  accentFond: '#2b261b',
  accentVoile: '#2b261b',
  danger: '#ffb3bb',
  dangerFond: '#372023',
  succes: '#a6dbb2',
  succesFond: '#233127',
  alerte: '#f1cf8a',
  alerteFond: '#372e1d',
  focus: '#e3b341',
  teintes: {
    or: { aplat: '#e3b341', texte: '#e3b341' },
    sauge: { aplat: '#7ccaae', texte: '#a6e0cb' },
    ciel: { aplat: '#7fb0ea', texte: '#a9cdf5' },
    lilas: { aplat: '#b3a3ec', texte: '#cfc4f5' },
    corail: { aplat: '#ee9a82', texte: '#f6b9a8' },
    ardoise: { aplat: '#9ba6b1', texte: '#c6cfd8' },
  },
};

export const JETONS = { clair: JETONS_CLAIR, sombre: JETONS_SOMBRE } as const;

export type ModeCharte = keyof typeof JETONS;

/** Familles de polices de la charte (Inter pour le texte, IBM Plex Mono pour les chiffres, codes et dates techniques). */
export const POLICES = {
  sans: "'Inter', ui-sans-serif, system-ui, -apple-system, 'SF Pro Text', 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif",
  mono: "'IBM Plex Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace",
} as const;

/** Dimensions communes aux motifs CSS, en pixels sauf indication contraire. */
export const MOTIFS = {
  rayonCarte: 20, rayonEtiquette: 4, icone: 44, iconeOpacite: 0.22,
  miniDonut: 48, anneau: 5, jaugeRayon: 80, jaugeAnneau: 16,
  apparitionMs: 420, cascadeMs: 50, cascadeMax: 7, maconnerieMs: 420,
  courbeMaconnerie: 'cubic-bezier(.2,.8,.2,1)',
} as const;

/** Rayons de la charte 1.0, en pixels (variables CSS `--rayon-*`) : carte et panneau 20, menus et contrôles 12, pilule 999. */
export const RAYONS = { carte: 20, controle: 12, pastille: 4, plein: 999 } as const;

/**
 * Échelles communes : tailles et espacements en pixels, durées en millisecondes. `2xs` (11 px) est réservée aux métadonnées et aux
 * compteurs, jamais au corps : le plancher du texte reste `xs` (12 px).
 */
export const TAILLES = { '2xs': 11, xs: 12, s: 13, m: 15, l: 17, xl: 20, '2xl': 24, '3xl': 30, corps: 14 } as const;
/** Interligne du texte courant (`--interligne-corps`), sans unité. */
export const INTERLIGNE_CORPS = 1.5;
/** Interlignes sans unité (`--interligne-*`) ; `corps` est `INTERLIGNE_CORPS`. */
export const INTERLIGNES = { serre: 1, valeur: 1.1, titre: 1.25, etiquette: 1.3, compact: 1.4, corps: INTERLIGNE_CORPS, ample: 1.6 } as const;
/** Graisses servies par `src/fonts` (`--graisse-*`) : Inter et IBM Plex Mono en 400 et 500. La semi-grasse garde son nom et vaut 500 (titres de la charte 1.0). */
export const GRAISSES = { normale: 400, moyenne: 500, 'semi-grasse': 500 } as const;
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
export const DIMENSIONS = { largeurMenu: 248, hauteurEntete: 72, hauteurEnteteCompacte: 60, hauteurOnglets: 56, hauteurControleS: 28, hauteurControleM: 32, hauteurControle: 36, hauteurControleL: 44, focusEpaisseur: 2, focusDecalage: 2 } as const;
/** Tailles du composant `Icone` en pixels (`--icone-*`) ; `md` est la taille par défaut. */
export const TAILLES_ICONE = { xs: 12, sm: 16, md: 20, lg: 24, xl: 32 } as const;
export type TailleIcone = keyof typeof TAILLES_ICONE;
export const ENCOCHES = { carte: { largeur: 4, hauteur: '80%' }, ligne: { largeur: 3, hauteur: 20 } } as const;
